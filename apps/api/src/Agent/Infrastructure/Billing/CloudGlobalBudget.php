<?php

declare(strict_types=1);

namespace App\Agent\Infrastructure\Billing;

use App\Agent\Application\Cost\UsageTariff;
use App\Agent\Application\Limits\AiTokenLimits;
use App\Agent\Domain\Exception\AgentLimitExceededException;
use App\Agent\Domain\Exception\AgentUnavailableException;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Redis;
use SensitiveParameter;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Uid\Uuid;
use Throwable;

use const DATE_ATOM;
use const JSON_THROW_ON_ERROR;

/** A durable shared Redis registry serializes the platform cap across databases. */
final class CloudGlobalBudget
{
    private const string RESERVE = <<<'LUA'
        local cap = tonumber(redis.call('HGET', KEYS[1], 'monthly_microtokens'))
        if not cap or redis.call('HGET', KEYS[1], 'enabled') ~= '1' then return -1 end
        if cap <= 0 then return 0 end
        local entitlement = redis.call('HGET', KEYS[9], ARGV[2])
        if not entitlement then return -1 end
        entitlement = cjson.decode(entitlement)
        if not entitlement.enabled or not entitlement.active then return -1 end
        local state = redis.call('HGET', KEYS[4], ARGV[1])
        if state then
            if state == 'active' and redis.call('HGET', KEYS[3], ARGV[1]) == ARGV[2] and redis.call('HGET', KEYS[2], ARGV[1]) == ARGV[3] then return 1 end
            return -1
        end
        local outstanding = tonumber(redis.call('GET', KEYS[5]) or '0')
        local consumed = tonumber(redis.call('HGET', KEYS[6], ARGV[4]) or '0')
        if consumed + outstanding + tonumber(ARGV[3]) > cap then return 0 end
        redis.call('HSET', KEYS[2], ARGV[1], ARGV[3])
        redis.call('HSET', KEYS[3], ARGV[1], ARGV[2])
        redis.call('HSET', KEYS[4], ARGV[1], 'active')
        redis.call('INCRBY', KEYS[5], ARGV[3])
        local percent = (consumed + outstanding + tonumber(ARGV[3])) * 100 / cap
        local level = 0
        if percent >= 95 then level = 95 elseif percent >= 80 then level = 80 elseif percent >= 50 then level = 50 end
        local previous = tonumber(redis.call('HGET', KEYS[7], ARGV[4]) or '0')
        if level > previous then
            redis.call('HSET', KEYS[7], ARGV[4], level)
            redis.call('XADD', KEYS[8], '*', 'action', 'platform_threshold', 'actor', 'system', 'details', cjson.encode({month=ARGV[4], threshold=level}))
        end
        return 1
        LUA;

    private const string FINISH = <<<'LUA'
        local state = redis.call('HGET', KEYS[4], ARGV[1])
        if not state then if ARGV[3] == 'released' then return 1 end return -1 end
        if redis.call('HGET', KEYS[3], ARGV[1]) ~= ARGV[2] then return -1 end
        if state == ARGV[3] then return 1 end
        if state ~= 'active' then return -1 end
        local amount = redis.call('HGET', KEYS[2], ARGV[1])
        if not amount then return -1 end
        redis.call('DECRBY', KEYS[5], amount)
        redis.call('HDEL', KEYS[2], ARGV[1])
        redis.call('HSET', KEYS[4], ARGV[1], ARGV[3])
        if ARGV[3] == 'settled' then redis.call('HINCRBY', KEYS[6], ARGV[4], ARGV[5]) end
        return 1
        LUA;

    private ?Redis $redis = null;

    public function __construct(
        #[SensitiveParameter]
        private readonly string $dsn,
        private readonly string $namespace = 'harmon:ai:billing:v1:',
    ) {
    }

    public function reserve(string $tenantCode, Uuid $id, int $microtokens): void
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $result = $this->evaluate(self::RESERVE, [$id->toRfc4122(), $tenantCode, (string) $microtokens, $now->format('Y-m')]);
        if (0 === $result) {
            throw AgentLimitExceededException::budget($now->modify('first day of next month')->setTime(0, 0));
        }
        if (1 !== $result) {
            throw AgentUnavailableException::cloudBudgetUnavailable();
        }
    }

    public function settle(string $tenantCode, Uuid $id, int $actualMicrotokens, DateTimeImmutable $recordedAt): void
    {
        $this->finish($tenantCode, $id, 'settled', $actualMicrotokens, $recordedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m'));
    }

    public function release(string $tenantCode, Uuid $id): void
    {
        $this->finish($tenantCode, $id, 'released', 0, '');
    }

    public function configure(int $monthlyTokens, bool $enabled, string $actor = 'system'): void
    {
        if ($monthlyTokens < 0 || $monthlyTokens > 1_000_000_000) {
            throw new InvalidArgumentException('Platform monthly limit must be between zero and one billion tokens.');
        }
        $this->registryWrite(<<<'LUA'
            redis.call('HSET', KEYS[1], 'monthly_microtokens', ARGV[1], 'enabled', ARGV[2])
            redis.call('XADD', KEYS[2], '*', 'action', 'global_config', 'actor', ARGV[3], 'details', ARGV[4])
            return 1
            LUA, ['config', 'audit'], [(string) ($monthlyTokens * UsageTariff::TOKEN_SCALE), $enabled ? '1' : '0', $actor, json_encode(['monthly_tokens' => $monthlyTokens, 'enabled' => $enabled], JSON_THROW_ON_ERROR)]);
    }

    public function configured(): bool
    {
        return '' !== trim($this->dsn);
    }

    /** @return array{plan: string, enabled: bool, active: bool, monthly: ?int, daily: ?int, weekly: ?int, registry_id: ?string}|null */
    public function allocation(string $tenant): ?array
    {
        if (!$this->configured()) {
            return null;
        }
        try {
            $raw = $this->connection()->hGet($this->namespace.'allocations', $tenant);
        } catch (Throwable) {
            throw AgentUnavailableException::cloudBudgetUnavailable();
        }
        if (!\is_string($raw)) {
            return null;
        }
        $row = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        if (!\is_array($row) || !\is_string($row['plan'] ?? null) || !\is_bool($row['enabled'] ?? null) || !\is_bool($row['active'] ?? null)) {
            throw AgentUnavailableException::cloudBudgetUnavailable();
        }

        return [
            'plan' => $row['plan'], 'enabled' => $row['enabled'], 'active' => $row['active'],
            'monthly' => \is_int($row['monthly'] ?? null) ? $row['monthly'] : null,
            'daily' => \is_int($row['daily'] ?? null) ? $row['daily'] : null,
            'weekly' => \is_int($row['weekly'] ?? null) ? $row['weekly'] : null,
            'registry_id' => \is_string($row['registry_id'] ?? null) ? $row['registry_id'] : null,
        ];
    }

    public function setAllocation(string $tenant, string $plan, bool $active, bool $enabled, ?AiTokenLimits $limits, string $actor, string $reason, ?string $registryId = null): void
    {
        $payload = json_encode(['plan' => $plan, 'active' => $active, 'enabled' => $enabled, 'monthly' => $limits?->monthly, 'daily' => $limits?->daily, 'weekly' => $limits?->weekly, 'registry_id' => $registryId], JSON_THROW_ON_ERROR);
        $this->registryWrite(<<<'LUA'
            local allocation = cjson.decode(ARGV[2])
            local existing = redis.call('HGET', KEYS[1], ARGV[1])
            if existing and allocation.registry_id == cjson.null then allocation.registry_id = cjson.decode(existing).registry_id end
            local payload = cjson.encode(allocation)
            redis.call('HSET', KEYS[1], ARGV[1], payload)
            redis.call('XADD', KEYS[2], '*', 'action', 'tenant_allocation', 'actor', ARGV[3], 'tenant', ARGV[1], 'details', payload, 'reason', ARGV[4])
            return 1
            LUA, ['allocations', 'audit'], [$tenant, $payload, $actor, $reason]);
    }

    public function syncTenantPlan(string $tenant, string $plan, bool $active, string $actor, ?string $registryId = null): void
    {
        if (!$this->configured()) {
            return;
        }
        $this->registryWrite(<<<'LUA'
            local existing = redis.call('HGET', KEYS[1], ARGV[1])
            if not existing and ARGV[5] == '' then return 1 end
            local allocation = existing and cjson.decode(existing) or {enabled=false, monthly=cjson.null, daily=cjson.null, weekly=cjson.null}
            if ARGV[5] ~= '' and allocation.registry_id ~= ARGV[5] then
                if allocation.registry_id and allocation.registry_id ~= cjson.null then
                    allocation = {enabled=false, monthly=cjson.null, daily=cjson.null, weekly=cjson.null}
                end
                allocation.registry_id = ARGV[5]
            elseif allocation.plan == ARGV[2] and allocation.active == (ARGV[3] == '1') then return 1 end
            allocation.plan = ARGV[2]
            allocation.active = ARGV[3] == '1'
            local payload = cjson.encode(allocation)
            redis.call('HSET', KEYS[1], ARGV[1], payload)
            redis.call('XADD', KEYS[2], '*', 'action', 'tenant_plan_sync', 'actor', ARGV[4], 'tenant', ARGV[1], 'details', payload)
            return 1
            LUA, ['allocations', 'audit'], [$tenant, $plan, $active ? '1' : '0', $actor, $registryId ?? '']);
    }

    public function setTariff(string $model, string $tier, UsageTariff $tariff, string $actor): void
    {
        $key = $model.'|'.$tier;
        $payload = json_encode($tariff->snapshot(), JSON_THROW_ON_ERROR);
        $this->registryWrite(<<<'LUA'
            local history = redis.call('HGET', KEYS[2], ARGV[2])
            if history and history ~= ARGV[3] then return 0 end
            redis.call('HSET', KEYS[2], ARGV[2], ARGV[3])
            redis.call('HSET', KEYS[1], ARGV[1], ARGV[3])
            redis.call('XADD', KEYS[3], '*', 'action', 'tariff_change', 'actor', ARGV[4], 'model', ARGV[1], 'details', ARGV[3])
            return 1
            LUA, ['tariffs', 'tariff_history', 'audit'], [$key, $key.'|'.$tariff->version, $payload, $actor]);
    }

    public function tariff(string $model, string $tier): ?UsageTariff
    {
        if (!$this->configured()) {
            return null;
        }
        try {
            $raw = $this->connection()->hGet($this->namespace.'tariffs', $model.'|'.$tier);
            if (!\is_string($raw)) {
                return null;
            }
            /** @var array<string, mixed>|null $snapshot */
            $snapshot = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            if (!\is_array($snapshot)) {
                throw AgentUnavailableException::cloudBudgetUnavailable();
            }

            return UsageTariff::fromSnapshot($snapshot);
        } catch (Throwable) {
            throw AgentUnavailableException::cloudBudgetUnavailable();
        }
    }

    /** @return array<string, string> */
    public function tariffs(): array
    {
        return $this->readHash('tariffs');
    }

    /**
     * @param array{tenant: string, plan: string, funding: string, model: string} $labels
     * @param array<string, int>                                                  $metrics
     */
    public function publishUsage(string $id, string $month, array $labels, array $metrics): void
    {
        $label = json_encode($labels, JSON_THROW_ON_ERROR);
        $arguments = [$label];
        foreach ($metrics as $name => $count) {
            $arguments[] = $name;
            $arguments[] = (string) $count;
        }
        $this->registryWrite(<<<'LUA'
            if redis.call('EXISTS', KEYS[2]) == 1 then return 1 end
            for i = 2, #ARGV, 2 do redis.call('HINCRBY', KEYS[1], ARGV[1] .. '|' .. ARGV[i], ARGV[i+1]) end
            redis.call('SET', KEYS[2], '1', 'EX', 34560000)
            return 1
            LUA, ['report:'.$month, 'usage_seen:'.$id], $arguments);
    }

    /** @return list<array<string, mixed>> */
    public function reportMonth(string $month): array
    {
        $rows = [];
        foreach ($this->readHash('report:'.$month) as $key => $value) {
            $separator = strrpos($key, '|');
            if (false === $separator) {
                continue;
            }
            $label = substr($key, 0, $separator);
            $metric = substr($key, $separator + 1);
            /** @var array<string, mixed>|null $decoded */
            $decoded = json_decode($label, true);
            if (!\is_array($decoded)) {
                continue;
            }
            $rows[$label] ??= $decoded;
            $rows[$label][$metric] = self::integer($value);
        }

        return array_values($rows);
    }

    /** @return array<string, int> */
    public function reservedByTenant(): array
    {
        $reserved = [];
        $owners = $this->readHash('owners');
        foreach ($this->readHash('holds') as $id => $amount) {
            if (isset($owners[$id])) {
                $tenant = $owners[$id];
                $reserved[$tenant] = ($reserved[$tenant] ?? 0) + self::integer($amount);
            }
        }

        return $reserved;
    }

    /** @return array<string, array<string, mixed>> */
    public function packageRequests(string $tenant): array
    {
        return $this->packageRows('package_requests:'.$this->packageScope($tenant));
    }

    /** @return array<string, array<string, mixed>> */
    public function packageGrants(string $tenant): array
    {
        return $this->packageRows('package_grants:'.$this->packageScope($tenant));
    }

    public function requestPackage(string $tenant, string $id, int $tokens, string $actor): void
    {
        if (!\in_array($tokens, [1_000_000, 5_000_000, 10_000_000], true)) {
            throw new InvalidArgumentException('Choose an available token package.');
        }
        $this->packageWrite(<<<'LUA'
            local old = redis.call('HGET', KEYS[1], ARGV[1])
            if old then
                local request = cjson.decode(old)
                if request.tokens == tonumber(ARGV[2]) and request.actor == ARGV[3] then return 1 end
                return 0
            end
            redis.call('HSET', KEYS[1], ARGV[1], cjson.encode({id=ARGV[1], tokens=tonumber(ARGV[2]), actor=ARGV[3], status='requested', created_at=ARGV[4]}))
            redis.call('XADD', KEYS[2], '*', 'action', 'package_requested', 'actor', ARGV[3], 'tenant', ARGV[5], 'details', ARGV[1])
            return 1
            LUA, ['package_requests:'.$this->packageScope($tenant), 'audit'], [$id, (string) $tokens, $actor, self::nowIso(), $tenant]);
    }

    public function cancelPackage(string $tenant, string $id, string $actor): void
    {
        $this->packageWrite(<<<'LUA'
            local old = redis.call('HGET', KEYS[1], ARGV[1])
            if not old then return 0 end
            local request = cjson.decode(old)
            if request.status == 'cancelled' then return 1 end
            if request.status ~= 'requested' then return 0 end
            request.status = 'cancelled'
            redis.call('HSET', KEYS[1], ARGV[1], cjson.encode(request))
            redis.call('XADD', KEYS[2], '*', 'action', 'package_cancelled', 'actor', ARGV[2], 'tenant', ARGV[3], 'details', ARGV[1])
            return 1
            LUA, ['package_requests:'.$this->packageScope($tenant), 'audit'], [$id, $actor, $tenant]);
    }

    public function grantPackage(string $tenant, string $source, string $reference, int $tokens, DateTimeImmutable $expires, string $actor, string $reason, ?string $requestId): void
    {
        if (!\in_array($source, ['paid', 'promotion', 'correction'], true) || '' === trim($reference) || '' === trim($reason) || $tokens <= 0 || $tokens > 1_000_000_000 || ('paid' === $source && null === $requestId) || ('paid' !== $source && null !== $requestId)) {
            throw new InvalidArgumentException('A valid package, operation reference and reason are required.');
        }
        $scope = $this->packageScope($tenant);
        $id = hash('sha256', 'paid' === $source ? 'paid:'.$reference : $scope.':'.$source.':'.$reference);
        $payload = json_encode(['id' => $id, 'tenant' => $tenant, 'registry_scope' => $scope, 'source' => $source, 'reference' => $reference, 'tokens' => $tokens, 'expires_at' => $expires->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM), 'actor' => $actor, 'reason' => $reason, 'request_id' => $requestId], JSON_THROW_ON_ERROR);
        $this->packageWrite(<<<'LUA'
            local existing = redis.call('HGET', KEYS[1], ARGV[1])
            if existing then if existing == ARGV[2] then return 1 end return 0 end
            if ARGV[6] ~= '1' then return 0 end
            local grant = cjson.decode(ARGV[2])
            if grant.source == 'paid' then
                local raw = redis.call('HGET', KEYS[3], grant.request_id)
                if not raw then return 0 end
                local request = cjson.decode(raw)
                if request.status ~= 'requested' or request.tokens ~= grant.tokens then return 0 end
                request.status = 'confirmed'
                request.grant_id = grant.id
                redis.call('HSET', KEYS[3], grant.request_id, cjson.encode(request))
            end
            redis.call('HSET', KEYS[1], ARGV[1], ARGV[2])
            grant.created_at = ARGV[3]
            redis.call('HSET', KEYS[2], ARGV[1], cjson.encode(grant))
            redis.call('XADD', KEYS[4], '*', 'action', 'package_granted', 'actor', ARGV[4], 'tenant', ARGV[5], 'details', ARGV[2])
            return 1
            LUA, ['package_references', 'package_grants:'.$scope, 'package_requests:'.$scope, 'audit'], [$id, $payload, self::nowIso(), $actor, $tenant, $expires > new DateTimeImmutable() ? '1' : '0']);
    }

    private function packageScope(string $tenant): string
    {
        $registryId = $this->allocation($tenant)['registry_id'] ?? null;

        return null === $registryId ? $tenant : $tenant.':'.$registryId;
    }

    /** @return array<string, array<string, mixed>> */
    private function packageRows(string $key): array
    {
        if (!$this->configured()) {
            return [];
        }
        $rows = [];
        foreach ($this->readHash($key) as $id => $raw) {
            /** @var array<string, mixed>|null $row */
            $row = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            if (!\is_array($row)) {
                throw AgentUnavailableException::cloudBudgetUnavailable();
            }
            $rows[$id] = $row;
        }

        return $rows;
    }

    /**
     * @param list<string> $keys
     * @param list<string> $arguments
     */
    private function packageWrite(string $script, array $keys, array $arguments): void
    {
        $keys = array_map(fn (string $suffix): string => $this->namespace.$suffix, $keys);
        try {
            $result = $this->connection()->eval($script, [...$keys, ...$arguments], \count($keys));
        } catch (Throwable) {
            throw AgentUnavailableException::cloudBudgetUnavailable();
        }
        if (0 === $result) {
            throw new InvalidArgumentException('Package operation conflicts with an existing operation or request.');
        }
        if (1 !== $result) {
            throw AgentUnavailableException::cloudBudgetUnavailable();
        }
    }

    private static function nowIso(): string
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'))->format(DATE_ATOM);
    }

    public function setRevenue(string $tenant, string $month, int $picoUsd, string $actor, string $reason): void
    {
        $this->registryWrite(<<<'LUA'
            redis.call('HSET', KEYS[1], ARGV[1], ARGV[2])
            redis.call('XADD', KEYS[2], '*', 'action', 'revenue_config', 'actor', ARGV[3], 'tenant', ARGV[1], 'details', ARGV[4], 'reason', ARGV[5])
            return 1
            LUA, ['revenue:'.$month, 'audit'], [$tenant, (string) $picoUsd, $actor, json_encode(['month' => $month, 'revenue_pico_usd' => $picoUsd], JSON_THROW_ON_ERROR), $reason]);
    }

    /** @return array<string, string> */
    public function revenue(string $month): array
    {
        return $this->readHash('revenue:'.$month);
    }

    /** @return array<string, mixed> */
    public function audit(): array
    {
        try {
            $rows = $this->connection()->xrevrange($this->namespace.'audit', '+', '-', 100);
            /** @var array<string, mixed> $result */
            $result = \is_array($rows) ? $rows : [];

            return $result;
        } catch (Throwable) {
            throw AgentUnavailableException::cloudBudgetUnavailable();
        }
    }

    /** @return array<string, string> */
    private function readHash(string $suffix): array
    {
        try {
            $data = $this->connection()->hGetAll($this->namespace.$suffix);
            $result = [];
            foreach (is_array($data) ? $data : [] as $key => $value) {
                $result[(string) $key] = $value;
            }

            return $result;
        } catch (Throwable) {
            throw AgentUnavailableException::cloudBudgetUnavailable();
        }
    }

    /**
     * @param list<string> $keys
     * @param list<string> $args
     */
    private function registryWrite(string $script, array $keys, array $args): void
    {
        $keys = array_map(fn (string $suffix): string => $this->namespace.$suffix, $keys);
        try {
            if (1 !== $this->connection()->eval($script, [...$keys, ...$args], \count($keys))) {
                throw AgentUnavailableException::cloudBudgetUnavailable();
            }
        } catch (Throwable) {
            throw AgentUnavailableException::cloudBudgetUnavailable();
        }
    }

    /** @return array{enabled: bool, limit_microtokens: int, consumed_microtokens: int, reserved_microtokens: int} */
    public function snapshot(): array
    {
        $month = new DateTimeImmutable('now', new DateTimeZone('UTC'))->format('Y-m');
        try {
            $redis = $this->connection();
            $config = $redis->hGetAll($this->namespace.'config');
            $consumed = $redis->hGet($this->namespace.'consumed', $month);
            $reserved = $redis->get($this->namespace.'outstanding');

            return [
                'enabled' => '1' === ($config['enabled'] ?? null),
                'limit_microtokens' => self::integer($config['monthly_microtokens'] ?? null),
                'consumed_microtokens' => self::integer($consumed),
                'reserved_microtokens' => self::integer($reserved),
            ];
        } catch (Throwable) {
            throw AgentUnavailableException::cloudBudgetUnavailable();
        }
    }

    private static function integer(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private function finish(string $tenantCode, Uuid $id, string $state, int $actual, string $month): void
    {
        if (1 !== $this->evaluate(self::FINISH, [$id->toRfc4122(), $tenantCode, $state, $month, (string) $actual])) {
            throw AgentUnavailableException::cloudBudgetUnavailable();
        }
    }

    /** @param list<string> $arguments */
    private function evaluate(string $script, array $arguments): int
    {
        $keys = array_map(fn (string $suffix): string => $this->namespace.$suffix, ['config', 'holds', 'owners', 'states', 'outstanding', 'consumed', 'alert_levels', 'audit', 'allocations']);
        try {
            $result = $this->connection()->eval($script, [...$keys, ...$arguments], \count($keys));
            if (!\is_int($result)) {
                throw AgentUnavailableException::cloudBudgetUnavailable();
            }

            return $result;
        } catch (Throwable) {
            $this->redis = null;
            throw AgentUnavailableException::cloudBudgetUnavailable();
        }
    }

    private function connection(): Redis
    {
        if ($this->redis instanceof Redis && $this->redis->isConnected()) {
            return $this->redis;
        }
        if ('' === $this->dsn) {
            throw AgentUnavailableException::cloudBudgetUnavailable();
        }
        $connection = RedisAdapter::createConnection($this->dsn, ['class' => Redis::class, 'timeout' => 1.0, 'read_timeout' => 2.0]);
        if (!$connection instanceof Redis) {
            throw AgentUnavailableException::cloudBudgetUnavailable();
        }
        $this->redis = $connection;

        return $connection;
    }
}
