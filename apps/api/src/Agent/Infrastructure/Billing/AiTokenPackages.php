<?php

declare(strict_types=1);

namespace App\Agent\Infrastructure\Billing;

use App\Agent\Application\Cost\UsageTariff;
use App\Agent\Domain\Exception\AgentUnavailableException;
use App\Shared\Domain\Tenant;
use App\Shared\Infrastructure\Doctrine\RlsTenantGuard;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use LogicException;

use const JSON_THROW_ON_ERROR;

/** Central immutable grants, with actual consumption and holds in the tenant reservation ledger. */
final readonly class AiTokenPackages
{
    public function __construct(private Connection $connection, private CloudGlobalBudget $global)
    {
    }

    /** @return array<string, array{source: string, tokens: int, expires_at: string, remaining: int, consumed: int, reserved: int}> */
    public function balances(Tenant $tenant, DateTimeImmutable $now): array
    {
        try {
            $grants = $this->global->packageGrants($tenant->getCode());
        } catch (AgentUnavailableException) {
            return [];
        }
        if ([] === $grants) {
            return [];
        }
        new RlsTenantGuard($this->connection)->reassert($tenant);
        // tenant-safe: all package allocations belong to this explicit tenant and its RLS scope.
        $rows = $this->connection->fetchAllAssociative(<<<'SQL'
            SELECT package_id, SUM(consumed) AS consumed, SUM(reserved) AS reserved FROM (
                SELECT allocation.value->>'id' AS package_id, (allocation.value->>'amount')::bigint AS consumed, 0 AS reserved
                  FROM agent_token_reservations r CROSS JOIN LATERAL jsonb_array_elements(r.package_consumed) allocation
                 WHERE r.tenant_id = :tenant AND r.state = 'settled' AND r.package_consumed IS NOT NULL
                UNION ALL
                SELECT allocation.value->>'id' AS package_id, 0 AS consumed, (allocation.value->>'amount')::bigint AS reserved
                  FROM agent_token_reservations r CROSS JOIN LATERAL jsonb_array_elements(r.package_holds) allocation
                 WHERE r.tenant_id = :tenant AND r.state IN ('active', 'uncertain') AND r.package_holds IS NOT NULL
            ) allocations GROUP BY package_id
            SQL, ['tenant' => $tenant->getId()->toRfc4122()]);
        $used = [];
        foreach ($rows as $row) {
            if (\is_string($row['package_id'])) {
                $used[$row['package_id']] = ['consumed' => self::integer($row['consumed']), 'reserved' => self::integer($row['reserved'])];
            }
        }
        $result = [];
        foreach ($grants as $id => $grant) {
            if (!\is_int($grant['tokens'] ?? null) || !\is_string($grant['expires_at'] ?? null) || !\is_string($grant['source'] ?? null)) {
                throw AgentUnavailableException::cloudBudgetUnavailable();
            }
            $consumed = $used[$id]['consumed'] ?? 0;
            $reserved = $used[$id]['reserved'] ?? 0;
            $result[$id] = ['source' => $grant['source'], 'tokens' => $grant['tokens'], 'expires_at' => $grant['expires_at'], 'consumed' => $consumed, 'reserved' => $reserved, 'remaining' => new DateTimeImmutable($grant['expires_at']) > $now ? max(0, $grant['tokens'] * UsageTariff::TOKEN_SCALE - $consumed - $reserved) : 0];
        }
        ksort($result);
        uasort($result, static fn (array $a, array $b): int => $a['expires_at'] <=> $b['expires_at']);

        return $result;
    }

    /** @return list<array{id: string, amount: int}> */
    public function hold(Tenant $tenant, DateTimeImmutable $now, int $needed): array
    {
        $holds = [];
        if ($needed <= 0) {
            return $holds;
        }
        foreach ($this->balances($tenant, $now) as $id => $balance) {
            $take = min($needed, $balance['remaining']);
            if ($take > 0) {
                $holds[] = ['id' => $id, 'amount' => $take];
                $needed -= $take;
            }
            if (0 === $needed) {
                return $holds;
            }
        }
        throw new LogicException('Package reservation does not match available allowance.');
    }

    /** @return list<array{id: string, amount: int}> */
    public static function settle(mixed $raw, int $reserved, int $actual): array
    {
        /** @var list<array{id: string, amount: int}>|null $holds */
        $holds = \is_string($raw) ? json_decode($raw, true, flags: JSON_THROW_ON_ERROR) : [];
        if (!\is_array($holds)) {
            throw new LogicException('Invalid package reservation ledger.');
        }
        $needed = max(0, $actual - max(0, $reserved - array_sum(array_column($holds, 'amount'))));
        $consumed = [];
        foreach ($holds as $hold) {
            $take = min($needed, $hold['amount']);
            if ($take > 0) {
                $consumed[] = ['id' => $hold['id'], 'amount' => $take];
                $needed -= $take;
            }
        }

        return $consumed;
    }

    /** @return array{consumed: int, reserved: int} */
    public function monthAllocation(Tenant $tenant, DateTimeImmutable $month, DateTimeImmutable $now): array
    {
        new RlsTenantGuard($this->connection)->reassert($tenant);
        // tenant-safe: only this tenant's allocations, matching the quota windows and receipt timestamps.
        $row = $this->connection->fetchAssociative(<<<'SQL'
            SELECT COALESCE(SUM(amount) FILTER (WHERE state = 'settled'), 0) AS consumed,
                   COALESCE(SUM(amount) FILTER (WHERE state IN ('active', 'uncertain')), 0) AS reserved FROM (
                SELECT r.state, (allocation.value->>'amount')::bigint AS amount FROM agent_token_reservations r
                  JOIN agent_usage_entries u ON u.tenant_id = r.tenant_id AND u.provider_message_id = r.resolution
                  CROSS JOIN LATERAL jsonb_array_elements(r.package_consumed) allocation
                 WHERE r.tenant_id = :tenant AND r.state = 'settled' AND r.package_consumed IS NOT NULL AND u.recorded_at >= :month AND u.recorded_at <= :now
                UNION ALL
                SELECT r.state, (allocation.value->>'amount')::bigint AS amount FROM agent_token_reservations r
                  CROSS JOIN LATERAL jsonb_array_elements(r.package_holds) allocation
                 WHERE r.tenant_id = :tenant AND r.state IN ('active', 'uncertain') AND r.package_holds IS NOT NULL AND r.created_at <= :now
                   AND (r.created_at >= :month OR (r.state = 'active' AND r.expires_at > :now))
            ) allocations
            SQL, ['tenant' => $tenant->getId()->toRfc4122(), 'month' => $month->format('Y-m-d H:i:s'), 'now' => $now->format('Y-m-d H:i:s')]);

        return ['consumed' => self::integer($row['consumed'] ?? null), 'reserved' => self::integer($row['reserved'] ?? null)];
    }

    private static function integer(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
