<?php

declare(strict_types=1);

namespace App\Tests\Integration\Agent;

use App\Agent\Application\Cost\UsageTariff;
use App\Agent\Application\Limits\AiTokenLimits;
use App\Agent\Application\Llm\AgentLlmResponse;
use App\Agent\Application\Run\UsageCostCalculator;
use App\Agent\Domain\Entity\AgentUsageEntry;
use App\Agent\Infrastructure\Anthropic\AgentModelSelector;
use App\Agent\Infrastructure\Billing\AiTokenQuotaService;
use App\Agent\Infrastructure\Billing\AiTokenReservationService;
use App\Agent\Infrastructure\Billing\CloudGlobalBudget;
use App\Agent\Infrastructure\Billing\PlatformUsagePublisher;
use App\Agent\Infrastructure\Billing\UsageLedger;
use App\Identity\Contracts\Byok\AgentModel;
use App\Shared\Domain\Tenant;
use App\Shared\Infrastructure\Tenant\TenantScopeBinder;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\ResetDatabase;

final class PlatformUsagePublisherTest extends KernelTestCase
{
    use ResetDatabase;

    #[Test]
    public function tariffAndPlanAreSnapshottedAndPlatformAggregationIsIdempotent(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $tenant = new Tenant('platform-usage', 'Cloud');
        $em->persist($tenant);
        $em->flush();
        $binder = self::getContainer()->get(TenantScopeBinder::class);
        $binder->bind($tenant);
        $dsn = $_SERVER['METRICS_REDIS_DSN'] ?? $_ENV['METRICS_REDIS_DSN'] ?? 'redis://redis:6379/0';
        self::assertIsString($dsn);
        $global = new CloudGlobalBudget($dsn, 'test:platform-usage:'.Uuid::v7()->toRfc4122().':');
        $global->configure(10000, true);
        $global->setAllocation($tenant->getCode(), 'pro', true, true, new AiTokenLimits(10000, 10000, 10000), 'operator', 'Test subscription');
        $global->setTariff(AgentModel::SONNET, 'default', new UsageTariff(2_000_000, 10_000_000, 100_000, 2_500_000, 'test-v1'), 'operator');
        $quota = new AiTokenQuotaService($em->getConnection(), $global);
        $costs = new UsageCostCalculator(new AgentModelSelector(AgentModel::SONNET, AgentModel::OPUS), 2, 10, 4, 20, $global);
        $ledger = new UsageLedger($em->getConnection(), $costs, $quota);
        $publisher = new PlatformUsagePublisher($em->getConnection(), $global, new NullLogger());
        $service = new AiTokenReservationService($em->getConnection(), $quota, $ledger, $costs, $global, new NullLogger(), publisher: $publisher);
        $id = $service->reserve($tenant, AgentModel::SONNET, 100, 10, 'cloud', null);
        $global->setTariff(AgentModel::SONNET, 'default', new UsageTariff(4_000_000, 20_000_000, 200_000, 5_000_000, 'test-v2'), 'operator');
        $global->syncTenantPlan($tenant->getCode(), 'enterprise', true, 'operator');
        self::assertSame(175_000_000, $global->snapshot()['reserved_microtokens']);
        $service->settle($tenant, $id, AgentModel::SONNET, new AgentLlmResponse('end_turn', [], 20, 5, providerMessageId: 'published'), null, 'cloud');
        $entry = $em->getRepository(AgentUsageEntry::class)->findOneBy(['providerMessageId' => 'published']);
        self::assertInstanceOf(AgentUsageEntry::class, $entry);
        self::assertSame('test-v1', $entry->tariffVersion);
        self::assertSame('pro', $entry->planSnapshot);
        self::assertSame(45_000_000, $entry->billingMicrotokens);
        self::assertSame(90_000_000, $entry->costPicoUsd);
        self::assertFalse($entry->platformSyncPending);
        self::assertSame(0, $publisher->syncTenant($tenant));
        $rows = $global->reportMonth(new DateTimeImmutable()->format('Y-m'));
        self::assertCount(1, $rows);
        self::assertSame('pro', $rows[0]['plan']);
        self::assertSame(1, $rows[0]['calls']);
        self::assertSame(90_000_000, $rows[0]['cost_pico_usd']);
        self::assertSame(45_000_000, $global->snapshot()['consumed_microtokens']);
        self::assertSame('enterprise', $quota->plan($tenant));
        self::assertNotEmpty($global->audit());
        $global->setTariff(AgentModel::SONNET, 'default', new UsageTariff(8_000_000, 10_000_000, 1_000_000, 2_500_000, 'test-v3'), 'operator');
        $next = $service->reserve($tenant, AgentModel::SONNET, 100, 10, 'cloud', null);
        self::assertSame(450_000_000, $global->snapshot()['reserved_microtokens']);
        $service->fail($tenant, $next, true);
        $binder->release();
    }
}
