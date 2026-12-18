<?php

declare(strict_types=1);

namespace App\Agent\Application\Cost;

use App\Agent\Application\Limits\AiTokenWindow;
use App\Agent\Infrastructure\Billing\AiTokenPackages;
use App\Agent\Infrastructure\Billing\AiTokenQuotaService;
use App\Agent\Infrastructure\Billing\CloudGlobalBudget;
use App\Shared\Domain\Tenant;
use App\Shared\Infrastructure\Doctrine\RlsTenantGuard;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Throwable;

use const DATE_ATOM;

/** Customer-facing billing-token projections. Provider price data is never selected. */
final readonly class AiUsageReportService
{
    public function __construct(
        private Connection $connection,
        private AiTokenQuotaService $quotas,
        private CloudAiFunding $cloud,
        private AiQuotaAlertService $alerts,
        private LoggerInterface $logger,
        private AiTokenPackages $packages,
        private CloudGlobalBudget $global,
    ) {
    }

    /** @return array{funding: string, funding_available: ?bool, plan: string, windows: array<string, array<string, mixed>>, per_user: list<array<string, mixed>>, per_operation: list<array<string, mixed>>, history: list<array<string, mixed>>, packages: list<array<string, mixed>>, package_requests: list<array<string, mixed>>} */
    public function report(Tenant $tenant): array
    {
        new RlsTenantGuard($this->connection)->reassert($tenant);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $month = $now->modify('first day of this month')->setTime(0, 0);
        $funding = $this->cloud->selected($tenant) ? 'cloud' : 'byok';
        if ('cloud' === $funding) {
            try {
                $this->alerts->evaluate($tenant);
            } catch (Throwable) {
                $this->logger->warning('AI allowance alert evaluation deferred.');
            }
            $budget = $this->quotas->snapshot($tenant, $now);
            $windows = [
                'month' => $this->window($budget->month),
                'day' => $this->window($budget->day),
                'week' => $this->window($budget->week),
            ];
        } else {
            $windows = $this->byokWindows($tenant, $now, $month);
        }
        $parameters = ['tenant' => $tenant->getId()->toRfc4122(), 'month' => $month->format('Y-m-d H:i:s')];
        // tenant-safe: all reads explicitly predicate the tenant; RLS backs this up.
        $users = $this->connection->fetchAllAssociative(<<<'SQL'
            SELECT e.user_id::text AS user_id, u.email AS user_email, e.funding, COUNT(*) AS calls, SUM(e.billing_microtokens) AS microtokens
              FROM agent_usage_entries e LEFT JOIN users u ON u.id = e.user_id AND u.tenant_id = e.tenant_id
             WHERE e.tenant_id = :tenant AND e.recorded_at >= :month
             GROUP BY e.user_id, u.email, e.funding ORDER BY SUM(e.billing_microtokens) DESC LIMIT 50
            SQL, $parameters);
        $operations = $this->connection->fetchAllAssociative(<<<'SQL'
            SELECT operation, funding, COUNT(*) AS calls, SUM(billing_microtokens) AS microtokens
              FROM agent_usage_entries WHERE tenant_id = :tenant AND recorded_at >= :month
             GROUP BY operation, funding ORDER BY SUM(billing_microtokens) DESC LIMIT 50
            SQL, $parameters);
        $history = $this->connection->fetchAllAssociative(<<<'SQL'
            SELECT e.id::text, e.user_id::text, u.email AS user_email, e.operation, e.funding, e.model, e.recorded_at, e.billing_microtokens AS microtokens
              FROM agent_usage_entries e LEFT JOIN users u ON u.id = e.user_id AND u.tenant_id = e.tenant_id
             WHERE e.tenant_id = :tenant ORDER BY e.recorded_at DESC, e.id DESC LIMIT 50
            SQL, ['tenant' => $parameters['tenant']]);

        $packages = [];
        $requests = [];
        if ('cloud' === $funding) {
            foreach ($this->packages->balances($tenant, $now) as $id => $package) {
                $packages[] = ['id' => $id, 'source' => $package['source'], 'tokens' => $package['tokens'], 'expires_at' => $package['expires_at'], 'expired' => new DateTimeImmutable($package['expires_at']) <= $now, 'consumed_tokens' => UsageTariff::wholeTokens($package['consumed']), 'reserved_tokens' => UsageTariff::wholeTokens($package['reserved']), 'remaining_tokens' => intdiv($package['remaining'], UsageTariff::TOKEN_SCALE)];
            }
            try {
                foreach ($this->global->packageRequests($tenant->getCode()) as $id => $row) {
                    $requests[] = ['id' => $id, 'tokens' => $row['tokens'] ?? 0, 'status' => $row['status'] ?? '', 'created_at' => $row['created_at'] ?? null];
                }
            } catch (Throwable) {
                $this->logger->warning('AI package requests temporarily unavailable.');
            }
        }

        return [
            'packages' => $packages,
            'package_requests' => $requests,
            'funding' => $funding,
            'funding_available' => 'cloud' === $funding ? $this->cloud->available($tenant) : null,
            'plan' => $this->quotas->plan($tenant),
            'windows' => $windows,
            'per_user' => array_map(self::publicRow(...), $users),
            'per_operation' => array_map(self::publicRow(...), $operations),
            'history' => array_map(self::publicRow(...), $history),
        ];
    }

    /**
     * @param list<string> $runIds
     *
     * @return array<string, int>
     */
    public function runTokens(Tenant $tenant, array $runIds): array
    {
        if ([] === $runIds) {
            return [];
        }
        new RlsTenantGuard($this->connection)->reassert($tenant);
        // tenant-safe: explicit tenant_id and run identifiers.
        $rows = $this->connection->fetchAllAssociative('SELECT run_id::text AS run_id, SUM(billing_microtokens) AS microtokens FROM agent_usage_entries WHERE tenant_id = :tenant AND run_id IN (:runs) GROUP BY run_id', ['tenant' => $tenant->getId()->toRfc4122(), 'runs' => $runIds], ['runs' => ArrayParameterType::STRING]);
        $totals = [];
        foreach ($rows as $row) {
            if (\is_string($row['run_id'])) {
                $totals[$row['run_id']] = UsageTariff::wholeTokens(self::integer($row['microtokens']));
            }
        }

        return $totals;
    }

    /** @return array<string, mixed> */
    private function window(AiTokenWindow $window): array
    {
        return [
            'limit_tokens' => $window->limit,
            'consumed_tokens' => UsageTariff::wholeTokens($window->consumedMicrotokens),
            'reserved_tokens' => UsageTariff::wholeTokens($window->reservedMicrotokens),
            'remaining_tokens' => intdiv($window->availableMicrotokens(), UsageTariff::TOKEN_SCALE),
            'renews_at' => $window->renewsAt?->format(DATE_ATOM),
            'alert_threshold' => AiQuotaAlertService::threshold($window),
            'percent' => $window->limit > 0 ? round(min(100, ($window->consumedMicrotokens + $window->reservedMicrotokens) / ($window->limit * UsageTariff::TOKEN_SCALE) * 100), 1) : 0,
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private function byokWindows(Tenant $tenant, DateTimeImmutable $now, DateTimeImmutable $month): array
    {
        // tenant-safe: explicit tenant_id, BYOK ledger only.
        $row = $this->connection->fetchAssociative(<<<'SQL'
            SELECT COALESCE(SUM(billing_microtokens) FILTER (WHERE recorded_at >= :month), 0) AS month,
                   COALESCE(SUM(billing_microtokens) FILTER (WHERE recorded_at > :day), 0) AS day,
                   COALESCE(SUM(billing_microtokens) FILTER (WHERE recorded_at > :week), 0) AS week
              FROM agent_usage_entries WHERE tenant_id = :tenant AND funding = 'byok'
            SQL, ['tenant' => $tenant->getId()->toRfc4122(), 'month' => $month->format('Y-m-d H:i:s'), 'day' => $now->modify('-24 hours')->format('Y-m-d H:i:s'), 'week' => $now->modify('-7 days')->format('Y-m-d H:i:s')]);
        $windows = [];
        foreach (['month', 'day', 'week'] as $name) {
            $windows[$name] = [
                'limit_tokens' => null,
                'consumed_tokens' => UsageTariff::wholeTokens(self::integer($row[$name] ?? null)),
                'reserved_tokens' => 0,
                'remaining_tokens' => null,
                'renews_at' => null,
                'alert_threshold' => 0,
                'percent' => null,
            ];
        }

        return $windows;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function publicRow(array $row): array
    {
        $row['billing_tokens'] = UsageTariff::wholeTokens(self::integer($row['microtokens'] ?? null));
        unset($row['microtokens']);
        if (isset($row['calls'])) {
            $row['calls'] = self::integer($row['calls']);
        }
        if (\is_string($row['recorded_at'] ?? null)) {
            $row['recorded_at'] = new DateTimeImmutable($row['recorded_at'], new DateTimeZone('UTC'))->format(DATE_ATOM);
        }

        return $row;
    }

    private static function integer(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
