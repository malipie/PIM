<?php

declare(strict_types=1);

namespace App\Tests\Integration\Agent;

use App\Agent\Application\Cost\UsageTariff;
use App\Agent\Application\Limits\AiTokenLimits;
use App\Agent\Application\Llm\AgentLlmResponse;
use App\Agent\Application\Run\UsageCostCalculator;
use App\Agent\Domain\Exception\AgentLimitExceededException;
use App\Agent\Infrastructure\Anthropic\AgentModelSelector;
use App\Agent\Infrastructure\Billing\AiTokenPackages;
use App\Agent\Infrastructure\Billing\AiTokenQuotaService;
use App\Agent\Infrastructure\Billing\AiTokenReservationService;
use App\Agent\Infrastructure\Billing\CloudGlobalBudget;
use App\Agent\Infrastructure\Billing\UsageLedger;
use App\Identity\Contracts\Byok\AgentModel;
use App\Shared\Domain\Tenant;
use App\Shared\Infrastructure\Tenant\TenantScopeBinder;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\ResetDatabase;

final class AiTokenPackageTest extends KernelTestCase
{
    use ResetDatabase;

    #[Test]
    public function paidPackageRequiresAnOpenMatchingRequestAndUniqueConfirmedPayment(): void
    {
        $registry = $this->registry();
        $expires = new DateTimeImmutable('+30 days');
        $id = Uuid::v7()->toRfc4122();
        $registry->requestPackage('first', $id, 1_000_000, 'customer');
        $registry->requestPackage('first', $id, 1_000_000, 'customer');
        self::assertCount(1, $registry->packageRequests('first'));
        self::assertSame([], $registry->packageGrants('first'));
        $registry->grantPackage('first', 'paid', 'payment-1', 1_000_000, $expires, 'operator', 'Payment received', $id);
        $registry->grantPackage('first', 'paid', 'payment-1', 1_000_000, $expires, 'operator', 'Payment received', $id);
        self::assertCount(1, $registry->packageGrants('first'));
        self::assertSame('confirmed', $registry->packageRequests('first')[$id]['status']);
        $second = Uuid::v7()->toRfc4122();
        $registry->requestPackage('second', $second, 1_000_000, 'customer');
        try {
            $registry->grantPackage('second', 'paid', 'payment-1', 1_000_000, $expires, 'operator', 'Payment received', $second);
            self::fail('Payment was reused across tenants.');
        } catch (InvalidArgumentException) {
            self::assertSame([], $registry->packageGrants('second'));
        }
        $registry->cancelPackage('second', $second, 'customer');
        $registry->cancelPackage('second', $second, 'customer');
        self::assertSame('cancelled', $registry->packageRequests('second')[$second]['status']);
        $this->expectException(InvalidArgumentException::class);
        $registry->grantPackage('second', 'paid', 'payment-2', 1_000_000, $expires, 'operator', 'Payment received', $second);
    }

    #[Test]
    public function reusingADeletedTenantCodeDoesNotExposeThePreviousAllocationOrPackages(): void
    {
        $registry = $this->registry();
        $old = Uuid::v7()->toRfc4122();
        $new = Uuid::v7()->toRfc4122();
        $registry->setAllocation('reused', 'pro', true, true, null, 'operator', 'Initial account', $old);
        $registry->grantPackage('reused', 'promotion', 'promo', 1000, new DateTimeImmutable('+30 days'), 'operator', 'Initial grant', null);
        self::assertCount(1, $registry->packageGrants('reused'));
        $registry->syncTenantPlan('reused', 'starter', true, 'operator', $new);
        self::assertSame([], $registry->packageGrants('reused'));
        self::assertFalse($registry->allocation('reused')['enabled'] ?? true);
        self::assertSame($new, $registry->allocation('reused')['registry_id'] ?? null);
        $registry->setAllocation('reused', 'starter', true, true, null, 'operator', 'New account', $new);
        $registry->grantPackage('reused', 'promotion', 'promo', 1000, new DateTimeImmutable('+30 days'), 'operator', 'New grant', null);
        self::assertCount(1, $registry->packageGrants('reused'));
    }

    #[Test]
    public function packageHoldsAndSettlementAreAtomicAndExpiryDoesNotRestoreConsumedTokens(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $tenant = new Tenant('package-test', 'Package test');
        $other = new Tenant('package-other', 'Other');
        $em->persist($tenant);
        $em->persist($other);
        $em->flush();
        $binder = self::getContainer()->get(TenantScopeBinder::class);
        $binder->bind($tenant);
        $connection = $em->getConnection();
        $global = $this->registry();
        $global->configure(10000, true);
        $global->setAllocation($tenant->getCode(), 'starter', true, true, new AiTokenLimits(100, 100, 100), 'operator', 'Test allowance');
        $now = new DateTimeImmutable('first day of next month', new DateTimeZone('UTC'))->modify('+17 days')->setTime(12, 0);
        $expires = $now->modify('+3 days');
        $global->grantPackage($tenant->getCode(), 'promotion', 'promo-1', 40, $expires, 'operator', 'Promo', null);
        $global->grantPackage($tenant->getCode(), 'correction', 'correction-1', 60, $now->modify('+5 days'), 'operator', 'Adjustment', null);
        $packages = new AiTokenPackages($connection, $global);
        $quota = new AiTokenQuotaService($connection, $global, $packages);
        $costs = new UsageCostCalculator(new AgentModelSelector(AgentModel::SONNET, AgentModel::OPUS), 2, 10, 4, 20, $global);
        $ledger = new UsageLedger($connection, $costs, $quota);
        $service = new AiTokenReservationService($connection, $quota, $ledger, $costs, $global, packages: $packages, clock: new MockClock($now));
        $ledger->record($tenant, AgentModel::SONNET, new AgentLlmResponse('end_turn', [], 90, 0, providerMessageId: 'earlier'), null, 'cloud', $now->modify('-9 days'));
        $scale = UsageTariff::TOKEN_SCALE;
        self::assertSame(100 * $scale, $quota->snapshot($tenant, $now)->availableMicrotokens());
        // 80 input-bound tokens reserve 100 billing tokens. 10 subscription, 90 packages.
        $first = $service->reserve($tenant, AgentModel::SONNET, 80, 0, 'cloud', null);
        $balances = array_values($packages->balances($tenant, $now));
        self::assertSame(40 * $scale, $balances[0]['reserved']);
        self::assertSame(50 * $scale, $balances[1]['reserved']);
        self::assertSame(0, $quota->snapshot($tenant, $now)->availableMicrotokens());
        try {
            $service->reserve($tenant, AgentModel::SONNET, 4, 0, 'cloud', null);
            self::fail('Rolling limit and existing holds must block another call.');
        } catch (AgentLimitExceededException $exception) {
            self::assertSame(429, $exception->getStatusCode());
        }
        $receipt = new AgentLlmResponse('end_turn', [], 60, 0, providerMessageId: 'package-receipt');
        $service->settle($tenant, $first, AgentModel::SONNET, $receipt, null, 'cloud', $now);
        $service->settle($tenant, $first, AgentModel::SONNET, $receipt, null, 'cloud', $now);
        $balances = array_values($packages->balances($tenant, $now));
        self::assertSame(40 * $scale, $balances[0]['consumed']);
        self::assertSame(10 * $scale, $balances[1]['consumed']);
        self::assertSame(0, $balances[1]['reserved']);
        self::assertSame(100 * $scale, $quota->snapshot($tenant, $now)->month->consumedMicrotokens);
        self::assertSame(60 * $scale, $quota->snapshot($tenant, $now)->day->consumedMicrotokens);
        self::assertSame(40 * $scale, $quota->snapshot($tenant, $now)->availableMicrotokens());
        $second = $service->reserve($tenant, AgentModel::SONNET, 32, 0, 'cloud', null);
        $service->fail($tenant, $second, false);
        self::assertSame(0, $quota->snapshot($tenant, $now)->availableMicrotokens());
        self::assertTrue($service->releaseConfirmedUncharged($tenant, $second, 'Verified not charged'));
        self::assertSame(40 * $scale, $quota->snapshot($tenant, $now)->availableMicrotokens());
        $afterExpiry = $packages->balances($tenant, $now->modify('+6 days'));
        self::assertSame(0, array_sum(array_column($afterExpiry, 'remaining')));
        self::assertSame(50 * $scale, array_sum(array_column($afterExpiry, 'consumed')));
        $byok = $service->reserve($tenant, AgentModel::SONNET, 32, 0, 'byok', null);
        $service->settle($tenant, $byok, AgentModel::SONNET, new AgentLlmResponse('end_turn', [], 30, 0, providerMessageId: 'byok-package'), null, 'byok', $now);
        self::assertSame(50 * $scale, array_sum(array_column($packages->balances($tenant, $now), 'consumed')));
        $binder->bind($other);
        self::assertSame([], $packages->balances($other, $now));
        $binder->release();
    }

    private function registry(): CloudGlobalBudget
    {
        $dsn = $_SERVER['METRICS_REDIS_DSN'] ?? $_ENV['METRICS_REDIS_DSN'] ?? 'redis://redis:6379/0';
        self::assertIsString($dsn);

        return new CloudGlobalBudget($dsn, 'test:packages:'.Uuid::v7()->toRfc4122().':');
    }
}
