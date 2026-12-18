<?php

declare(strict_types=1);

namespace App\Agent\Application\Cost;

use App\Agent\Application\Limits\AiTokenWindow;
use App\Agent\Infrastructure\Billing\AiTokenQuotaService;
use App\Identity\Contracts\Policy\PermissionGranteesInterface;
use App\Notification\Contracts\NotifierPort;
use App\Shared\Application\TenantContext;
use App\Shared\Domain\Tenant;
use App\Shared\Infrastructure\Doctrine\RlsTenantGuard;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/** Alerts for actual consumption, once per threshold crossing. */
final readonly class AiQuotaAlertService
{
    public function __construct(
        private Connection $connection,
        private AiTokenQuotaService $quotas,
        private TenantContext $tenantContext,
        private PermissionGranteesInterface $grantees,
        private NotifierPort $notifier,
    ) {
    }

    public function evaluate(Tenant $tenant): void
    {
        if (true !== $this->tenantContext->get()?->getId()->equals($tenant->getId())) {
            return;
        }
        $this->connection->transactional(function () use ($tenant): void {
            new RlsTenantGuard($this->connection)->reassert($tenant);
            // tenant-safe: serialize threshold transitions for this tenant.
            $this->connection->executeStatement('SELECT pg_advisory_xact_lock(hashtextextended(:tenant, 1))', ['tenant' => $tenant->getId()->toRfc4122()]);
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $budget = $this->quotas->snapshot($tenant, $now);
            foreach (['month' => $budget->month, 'day' => $budget->day, 'week' => $budget->week] as $name => $window) {
                $this->evaluateWindow($tenant, $name, 'month' === $name ? $now->format('Y-m') : 'rolling', $window, $now);
            }
        });
    }

    private function evaluateWindow(Tenant $tenant, string $name, string $period, AiTokenWindow $window, DateTimeImmutable $now): void
    {
        $threshold = self::threshold($window);
        $parameters = ['tenant' => $tenant->getId()->toRfc4122(), 'window' => $name];
        // tenant-safe: explicit tenant_id and connection-bound RLS; lock held.
        $existing = $this->connection->fetchAssociative('SELECT period_key, level FROM agent_quota_alert_states WHERE tenant_id = :tenant AND window_name = :window', $parameters);
        $previous = false !== $existing && $existing['period_key'] === $period && is_numeric($existing['level']) ? (int) $existing['level'] : 0;
        // Monthly alerts stay armed until the month ends; rolling alerts re-arm once usage drops.
        $level = 'month' === $name ? max($previous, $threshold) : $threshold;
        if (false === $existing || $existing['period_key'] !== $period || $level !== $previous) {
            $this->connection->executeStatement(<<<'SQL'
                INSERT INTO agent_quota_alert_states (id, tenant_id, window_name, period_key, level, updated_at)
                VALUES (:id, :tenant, :window, :period, :level, :now)
                ON CONFLICT (tenant_id, window_name) DO UPDATE SET period_key = EXCLUDED.period_key, level = EXCLUDED.level, updated_at = EXCLUDED.updated_at
                SQL, $parameters + ['id' => Uuid::v7()->toRfc4122(), 'period' => $period, 'level' => $level, 'now' => $now->format('Y-m-d H:i:s')]);
        }
        if ($threshold > $previous) {
            $this->notifier->notifyUsers($this->grantees->userIdsWithPermission($tenant, 'settings.tenant.manage'), 'ai.quota_threshold', [
                'window' => $name,
                'threshold' => $threshold,
                'used_tokens' => UsageTariff::wholeTokens($window->consumedMicrotokens),
                'limit_tokens' => $window->limit,
            ]);
        }
    }

    public static function threshold(AiTokenWindow $window): int
    {
        if ($window->limit <= 0) {
            return 0;
        }
        foreach ([95, 80, 50] as $threshold) {
            if ($window->consumedMicrotokens >= intdiv($window->limit * UsageTariff::TOKEN_SCALE * $threshold, 100)) {
                return $threshold;
            }
        }

        return 0;
    }
}
