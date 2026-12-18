<?php

declare(strict_types=1);

namespace App\Tests\Integration\Agent;

use App\Agent\Application\Cost\UsageAttribution;
use App\Agent\Application\Cost\UsageTariff;
use App\Agent\Application\Limits\AiTokenLimits;
use App\Agent\Application\Llm\AgentLlmResponse;
use App\Agent\Domain\Exception\AgentLimitExceededException;
use App\Agent\Infrastructure\Billing\AiTokenQuotaService;
use App\Agent\Infrastructure\Billing\AiTokenReservationService;
use App\Identity\Contracts\Byok\AgentModel;
use App\Shared\Domain\Tenant;
use App\Shared\Infrastructure\Tenant\TenantScopeBinder;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\ResetDatabase;

final class AiTokenReservationTest extends KernelTestCase
{
    use ResetDatabase;

    #[Test]
    public function reservesSharedAllowanceSettlesExactlyOnceAndRetainsUncertainUsage(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $tenant = new Tenant('reservation', 'Reservation');
        $em->persist($tenant);
        $em->flush();
        $binder = self::getContainer()->get(TenantScopeBinder::class);
        $binder->bind($tenant);
        $quota = self::getContainer()->get(AiTokenQuotaService::class);
        $quota->changeLimits($tenant, new AiTokenLimits(5000, 1000, 2500), 'Test allowance');
        $service = self::getContainer()->get(AiTokenReservationService::class);
        $actor = new UsageAttribution(Uuid::v7(), 'agent.chat');
        $first = $service->reserve($tenant, AgentModel::SONNET, 400, 100, 'cloud', $actor);
        self::assertSame(1000 * UsageTariff::TOKEN_SCALE, $quota->snapshot($tenant)->day->reservedMicrotokens);
        self::assertSame(0, $quota->snapshot($tenant)->availableMicrotokens());
        try {
            $service->reserve($tenant, AgentModel::SONNET, 4, 1, 'cloud', new UsageAttribution(Uuid::v7(), 'bulk.seo'));
            self::fail('A different user cannot spend the reserved allowance.');
        } catch (AgentLimitExceededException $exception) {
            self::assertSame(429, $exception->getStatusCode());
        }
        $response = new AgentLlmResponse('end_turn', [], 100, 10, providerMessageId: 'first-response');
        $service->settle($tenant, $first, AgentModel::SONNET, $response, $actor, 'cloud');
        $service->settle($tenant, $first, AgentModel::SONNET, $response, $actor, 'cloud');
        self::assertSame(150 * UsageTariff::TOKEN_SCALE, $quota->snapshot($tenant)->day->consumedMicrotokens);
        self::assertSame(850 * UsageTariff::TOKEN_SCALE, $quota->snapshot($tenant)->availableMicrotokens());
        $second = $service->reserve($tenant, AgentModel::SONNET, 200, 50, 'cloud', $actor);
        $service->fail($tenant, $second, false);
        self::assertSame(500 * UsageTariff::TOKEN_SCALE, $quota->snapshot($tenant)->day->reservedMicrotokens);
        self::assertSame(350 * UsageTariff::TOKEN_SCALE, $quota->snapshot($tenant)->availableMicrotokens());
        self::assertTrue($service->releaseConfirmedUncharged($tenant, $second, 'Confirmed by provider usage report'));
        self::assertFalse($service->releaseConfirmedUncharged($tenant, $second, 'Duplicate reconciliation'));
        self::assertSame(850 * UsageTariff::TOKEN_SCALE, $quota->snapshot($tenant)->availableMicrotokens());
        $uncertain = $service->reserve($tenant, AgentModel::SONNET, 200, 50, 'cloud', $actor);
        $service->fail($tenant, $uncertain, false);
        $receipt = new AgentLlmResponse('end_turn', [], 20, 2, providerMessageId: 'reconciled-response');
        self::assertTrue($service->reconcileCharged($tenant, $uncertain, $receipt, 'Verified provider response'));
        self::assertSame(180 * UsageTariff::TOKEN_SCALE, $quota->snapshot($tenant)->day->consumedMicrotokens);
        self::assertSame(0, $quota->snapshot($tenant)->day->reservedMicrotokens);
        $binder->release();
    }

    #[Test]
    public function byokDoesNotConsumeCloudQuotaButSharesConcurrencyAndCrashRecovery(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $tenant = new Tenant('reservation-byok', 'BYOK');
        $em->persist($tenant);
        $em->flush();
        $binder = self::getContainer()->get(TenantScopeBinder::class);
        $binder->bind($tenant);
        $quota = self::getContainer()->get(AiTokenQuotaService::class);
        $quota->changeLimits($tenant, new AiTokenLimits(0, 0, 0), 'Cloud not funded');
        $service = self::getContainer()->get(AiTokenReservationService::class);
        $actor = new UsageAttribution(Uuid::v7(), 'bulk.description');
        $first = $service->reserve($tenant, AgentModel::SONNET, 100, 25, 'byok', $actor);
        $second = $service->reserve($tenant, AgentModel::SONNET, 100, 25, 'byok', $actor);
        try {
            $service->reserve($tenant, AgentModel::SONNET, 100, 25, 'byok', $actor);
            self::fail('Per-user concurrency limit was bypassed.');
        } catch (AgentLimitExceededException $exception) {
            self::assertSame(429, $exception->getStatusCode());
        }
        // tenant-safe: test fixture simulates a worker that lost the lease.
        $em->getConnection()->executeStatement("UPDATE agent_token_reservations SET expires_at = NOW() AT TIME ZONE 'UTC' - INTERVAL '1 second' WHERE tenant_id = :tenant AND id = :id", ['tenant' => $tenant->getId()->toRfc4122(), 'id' => $first->toRfc4122()]);
        $third = $service->reserve($tenant, AgentModel::SONNET, 100, 25, 'byok', $actor);
        self::assertTrue($service->releaseConfirmedUncharged($tenant, $first, 'Lease expired, charge ruled out'));
        $service->fail($tenant, $second, true);
        $service->settle($tenant, $third, AgentModel::SONNET, new AgentLlmResponse('end_turn', [], 3, 5, providerMessageId: 'byok-response'), $actor, 'byok');
        self::assertSame(0, $quota->snapshot($tenant)->day->consumedMicrotokens);
        self::assertSame(0, $quota->snapshot($tenant)->day->reservedMicrotokens);
        $binder->release();
    }
}
