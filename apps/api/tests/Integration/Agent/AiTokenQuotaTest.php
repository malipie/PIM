<?php

declare(strict_types=1);

namespace App\Tests\Integration\Agent;

use App\Agent\Application\Cost\UsageAttribution;
use App\Agent\Application\Cost\UsageTariff;
use App\Agent\Application\Limits\AiTokenLimits;
use App\Agent\Application\Llm\AgentLlmResponse;
use App\Agent\Infrastructure\Billing\AiTokenQuotaService;
use App\Agent\Infrastructure\Billing\UsageLedger;
use App\Identity\Contracts\Byok\AgentModel;
use App\Shared\Domain\Tenant;
use App\Shared\Infrastructure\Tenant\TenantScopeBinder;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\ResetDatabase;

use const DATE_ATOM;

final class AiTokenQuotaTest extends KernelTestCase
{
    use ResetDatabase;

    #[Test]
    public function rollingWindowsSpanMidnightAndMonthsAndExcludeByok(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $tenant = new Tenant('quota', 'Quota');
        $other = new Tenant('quota-other', 'Other quota', plan: Tenant::PLAN_PRO);
        $em->persist($tenant);
        $em->persist($other);
        $em->flush();
        $binder = self::getContainer()->get(TenantScopeBinder::class);
        $binder->bind($tenant);
        $quota = self::getContainer()->get(AiTokenQuotaService::class);
        $ledger = self::getContainer()->get(UsageLedger::class);
        $now = new DateTimeImmutable('2026-03-01T10:00:00Z');
        foreach ([
            ['current', '2026-03-01 09:00:00', 100, 'cloud'],
            ['prior-day', '2026-02-28 23:59:59', 200, 'cloud'],
            ['day-boundary', '2026-02-28 10:00:00', 300, 'cloud'],
            ['week-boundary', '2026-02-22 10:00:00', 400, 'cloud'],
            ['customer-key', '2026-03-01 09:00:00', 500, 'byok'],
        ] as [$id, $date, $tokens, $funding]) {
            $ledger->record($tenant, AgentModel::SONNET, new AgentLlmResponse('end_turn', [], $tokens, 0, providerMessageId: $id), new UsageAttribution(Uuid::v7(), 'chat'), $funding);
            // tenant-safe: test fixture sets dates to exercise exact boundaries.
            $em->getConnection()->executeStatement('UPDATE agent_usage_entries SET recorded_at = :date WHERE tenant_id = :tenant AND provider_message_id = :id', ['date' => $date, 'tenant' => $tenant->getId()->toRfc4122(), 'id' => $id]);
        }
        $budget = $quota->snapshot($tenant, $now);
        self::assertSame(9_000_000, $budget->month->limit);
        self::assertSame(900_000, $budget->day->limit);
        self::assertSame(2_250_000, $budget->week->limit);
        self::assertSame(100 * UsageTariff::TOKEN_SCALE, $budget->month->consumedMicrotokens);
        self::assertSame(300 * UsageTariff::TOKEN_SCALE, $budget->day->consumedMicrotokens);
        self::assertSame(600 * UsageTariff::TOKEN_SCALE, $budget->week->consumedMicrotokens);
        self::assertSame('2026-04-01T00:00:00+00:00', $budget->month->renewsAt?->format(DATE_ATOM));
        self::assertSame('2026-03-01T23:59:59+00:00', $budget->day->renewsAt?->format(DATE_ATOM));
        self::assertSame('2026-03-07T10:00:00+00:00', $budget->week->renewsAt?->format(DATE_ATOM));
        self::assertSame(899_700 * UsageTariff::TOKEN_SCALE, $budget->availableMicrotokens());

        $binder->bind($other);
        $budget = $quota->snapshot($other, $now);
        self::assertSame(27_000_000, $budget->month->limit);
        self::assertSame(2_700_000, $budget->day->limit);
        self::assertSame(6_750_000, $budget->week->limit);
        self::assertSame(0, $budget->day->consumedMicrotokens);
        self::assertNull($budget->day->renewsAt);
        $binder->release();
    }

    #[Test]
    public function planChangeAndEnterpriseOverridesDoNotResetConsumption(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $tenant = new Tenant('enterprise-quota', 'Enterprise', plan: Tenant::PLAN_ENTERPRISE);
        $em->persist($tenant);
        $em->flush();
        $binder = self::getContainer()->get(TenantScopeBinder::class);
        $binder->bind($tenant);
        $quota = self::getContainer()->get(AiTokenQuotaService::class);
        $ledger = self::getContainer()->get(UsageLedger::class);
        $ledger->record($tenant, AgentModel::SONNET, new AgentLlmResponse('end_turn', [], 250, 0, providerMessageId: 'enterprise-message'), null, 'cloud');
        self::assertSame(0, $quota->snapshot($tenant)->availableMicrotokens());
        $quota->changeLimits($tenant, new AiTokenLimits(1000, 100, 500), 'Signed contract');
        $budget = $quota->snapshot($tenant);
        self::assertSame(0, $budget->availableMicrotokens());
        self::assertSame(250 * UsageTariff::TOKEN_SCALE, $budget->day->consumedMicrotokens);
        $quota->changeLimits($tenant, new AiTokenLimits(2000, 600, 1000), 'Corrected contract');
        self::assertSame(350 * UsageTariff::TOKEN_SCALE, $quota->snapshot($tenant)->availableMicrotokens());
        $tenant->changePlan(Tenant::PLAN_PRO);
        $em->flush();
        $quota->changeLimits($tenant, null, 'Use subscription plan');
        self::assertSame(27_000_000, $quota->snapshot($tenant)->month->limit);
        self::assertSame(250 * UsageTariff::TOKEN_SCALE, $quota->snapshot($tenant)->month->consumedMicrotokens);
        $binder->release();
    }
}
