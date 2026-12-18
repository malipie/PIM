<?php

declare(strict_types=1);

namespace App\Agent\Infrastructure\Billing;

use App\Agent\Application\Limits\AiTokenBudget;
use App\Agent\Application\Limits\AiTokenLimits;
use App\Agent\Application\Limits\AiTokenWindow;
use App\Agent\Domain\Exception\AgentUnavailableException;
use App\Shared\Domain\Tenant;
use App\Shared\Infrastructure\Doctrine\RlsTenantGuard;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use Symfony\Component\Uid\Uuid;

/** The same fixed-point usage windows for reporting and request admission. */
final readonly class AiTokenQuotaService
{
    public function __construct(private Connection $connection, private ?CloudGlobalBudget $global = null, private ?AiTokenPackages $packages = null)
    {
    }

    public function plan(Tenant $tenant): string
    {
        $allocation = $this->allocation($tenant);
        if (null !== $allocation) {
            return $allocation['plan'];
        }
        new RlsTenantGuard($this->connection)->reassert($tenant);
        // tenant-safe: read current local subscription by explicit tenant id.
        $plan = $this->connection->fetchOne('SELECT plan FROM tenants WHERE id = :tenant', ['tenant' => $tenant->getId()->toRfc4122()]);

        return \is_string($plan) ? $plan : $tenant->getPlan();
    }

    /** @return array{plan: string, enabled: bool, active: bool, monthly: ?int, daily: ?int, weekly: ?int, registry_id: ?string}|null */
    private function allocation(Tenant $tenant): ?array
    {
        try {
            return $this->global?->allocation($tenant->getCode());
        } catch (AgentUnavailableException) {
            // Cloud admission separately requires the central service to be available.
            return null;
        }
    }

    public function limits(Tenant $tenant): AiTokenLimits
    {
        $allocation = $this->allocation($tenant);
        if (null !== $allocation) {
            if (null !== $allocation['monthly'] && null !== $allocation['daily'] && null !== $allocation['weekly']) {
                return new AiTokenLimits($allocation['monthly'], $allocation['daily'], $allocation['weekly']);
            }

            return AiTokenLimits::forPlan($allocation['plan']);
        }
        new RlsTenantGuard($this->connection)->reassert($tenant);
        // tenant-safe: explicit tenant_id and connection-bound RLS.
        $row = $this->connection->fetchAssociative(
            'SELECT monthly, daily, weekly FROM agent_token_quota_changes WHERE tenant_id = :tenant ORDER BY created_at DESC, id DESC LIMIT 1',
            ['tenant' => $tenant->getId()->toRfc4122()],
        );
        if (false === $row || null === $row['monthly']) {
            return AiTokenLimits::forPlan($this->plan($tenant));
        }

        return new AiTokenLimits(self::integer($row['monthly']), self::integer($row['daily']), self::integer($row['weekly']));
    }

    public function changeLimits(Tenant $tenant, ?AiTokenLimits $limits, string $reason): void
    {
        if ('' === trim($reason)) {
            throw new InvalidArgumentException('A reason is required for changing the AI quota.');
        }
        $allocation = $this->allocation($tenant);
        if (null !== $allocation) {
            $this->global?->setAllocation($tenant->getCode(), $allocation['plan'], $allocation['active'], $allocation['enabled'], $limits, 'tenant-console', $reason);
        }
        $this->connection->transactional(function () use ($tenant, $limits, $reason): void {
            new RlsTenantGuard($this->connection)->reassert($tenant);
            // tenant-safe: quota writes serialize with reservations for the same tenant.
            $this->connection->executeStatement('SELECT pg_advisory_xact_lock(hashtextextended(:tenant, 0))', ['tenant' => $tenant->getId()->toRfc4122()]);
            // tenant-safe: explicit tenant_id and RLS. Retain all corrections for audit.
            $this->connection->insert('agent_token_quota_changes', [
                'id' => Uuid::v7()->toRfc4122(),
                'tenant_id' => $tenant->getId()->toRfc4122(),
                'monthly' => $limits?->monthly,
                'daily' => $limits?->daily,
                'weekly' => $limits?->weekly,
                'reason' => $reason,
                'created_at' => new DateTimeImmutable('now', new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            ]);
        });
    }

    public function snapshot(Tenant $tenant, ?DateTimeImmutable $now = null): AiTokenBudget
    {
        $limits = $this->limits($tenant);
        $now = ($now ?? new DateTimeImmutable())->setTimezone(new DateTimeZone('UTC'));
        $month = $now->modify('first day of this month')->setTime(0, 0);
        $day = $now->modify('-24 hours');
        $week = $now->modify('-7 days');
        // tenant-safe: explicit tenant id, cloud funding only, RLS.
        $row = $this->connection->fetchAssociative(<<<'SQL'
            SELECT COALESCE(SUM(billing_microtokens) FILTER (WHERE recorded_at >= :month), 0) AS month_used,
                   COALESCE(SUM(billing_microtokens) FILTER (WHERE recorded_at > :day), 0) AS day_used,
                   COALESCE(SUM(billing_microtokens) FILTER (WHERE recorded_at > :week), 0) AS week_used,
                   MIN(recorded_at) FILTER (WHERE recorded_at > :day AND billing_microtokens > 0) AS day_first,
                   MIN(recorded_at) FILTER (WHERE recorded_at > :week AND billing_microtokens > 0) AS week_first
              FROM agent_usage_entries
             WHERE tenant_id = :tenant AND funding = 'cloud' AND recorded_at >= :start AND recorded_at <= :now
            SQL, [
            'tenant' => $tenant->getId()->toRfc4122(),
            'month' => $month->format('Y-m-d H:i:s'),
            'day' => $day->format('Y-m-d H:i:s'),
            'week' => $week->format('Y-m-d H:i:s'),
            'start' => min($week, $month)->format('Y-m-d H:i:s'),
            'now' => $now->format('Y-m-d H:i:s'),
        ]);

        // tenant-safe: explicit tenant_id and connection-bound RLS. In-flight
        // reservations cross window boundaries; uncertain ones retain their original time.
        $reserved = $this->connection->fetchAssociative(<<<'SQL'
            SELECT COALESCE(SUM(reserved_microtokens) FILTER (WHERE created_at >= :month OR (state = 'active' AND expires_at > :now)), 0) AS month_reserved,
                   COALESCE(SUM(reserved_microtokens) FILTER (WHERE created_at > :day OR (state = 'active' AND expires_at > :now)), 0) AS day_reserved,
                   COALESCE(SUM(reserved_microtokens) FILTER (WHERE created_at > :week OR (state = 'active' AND expires_at > :now)), 0) AS week_reserved,
                   MIN(created_at) FILTER (WHERE created_at > :day) AS day_first,
                   MIN(created_at) FILTER (WHERE created_at > :week) AS week_first
              FROM agent_token_reservations
             WHERE tenant_id = :tenant AND funding = 'cloud' AND state IN ('active', 'uncertain') AND created_at <= :now
            SQL, [
            'tenant' => $tenant->getId()->toRfc4122(),
            'month' => $month->format('Y-m-d H:i:s'),
            'day' => $day->format('Y-m-d H:i:s'),
            'week' => $week->format('Y-m-d H:i:s'),
            'now' => $now->format('Y-m-d H:i:s'),
        ]);

        $allocation = $this->packages?->monthAllocation($tenant, $month, $now) ?? ['consumed' => 0, 'reserved' => 0];
        $extra = array_sum(array_column($this->packages?->balances($tenant, $now) ?? [], 'remaining'));

        return new AiTokenBudget(
            new AiTokenWindow($limits->monthly, max(0, self::integer($row['month_used'] ?? null) - $allocation['consumed']), $month->modify('+1 month'), max(0, self::integer($reserved['month_reserved'] ?? null) - $allocation['reserved'])),
            new AiTokenWindow($limits->daily, self::integer($row['day_used'] ?? null), self::earliest(self::renewal($row['day_first'] ?? null, '+24 hours'), self::renewal($reserved['day_first'] ?? null, '+24 hours')), self::integer($reserved['day_reserved'] ?? null)),
            new AiTokenWindow($limits->weekly, self::integer($row['week_used'] ?? null), self::earliest(self::renewal($row['week_first'] ?? null, '+7 days'), self::renewal($reserved['week_first'] ?? null, '+7 days')), self::integer($reserved['week_reserved'] ?? null)),
            $extra,
        );
    }

    private static function earliest(?DateTimeImmutable ...$dates): ?DateTimeImmutable
    {
        $valid = array_filter($dates, static fn (?DateTimeImmutable $date): bool => null !== $date);

        return [] === $valid ? null : min($valid);
    }

    private static function renewal(mixed $first, string $duration): ?DateTimeImmutable
    {
        return \is_string($first) ? new DateTimeImmutable($first, new DateTimeZone('UTC'))->modify($duration) : null;
    }

    private static function integer(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
