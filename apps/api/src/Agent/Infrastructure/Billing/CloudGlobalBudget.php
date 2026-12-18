<?php

declare(strict_types=1);

namespace App\Agent\Infrastructure\Billing;

use App\Agent\Application\Cost\UsageTariff;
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

/** A durable shared Redis registry serializes the platform cap across databases. */
final class CloudGlobalBudget
{
    private const string RESERVE = <<<'LUA'
        local cap = tonumber(redis.call('HGET', KEYS[1], 'monthly_microtokens'))
        if not cap or redis.call('HGET', KEYS[1], 'enabled') ~= '1' then return -1 end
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

    public function configure(int $monthlyTokens, bool $enabled): void
    {
        if ($monthlyTokens < 0 || $monthlyTokens > 1_000_000_000) {
            throw new InvalidArgumentException('Platform monthly limit must be between zero and one billion tokens.');
        }
        try {
            if (!$this->connection()->hMset($this->namespace.'config', ['monthly_microtokens' => (string) ($monthlyTokens * UsageTariff::TOKEN_SCALE), 'enabled' => $enabled ? '1' : '0'])) {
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
        $keys = array_map(fn (string $suffix): string => $this->namespace.$suffix, ['config', 'holds', 'owners', 'states', 'outstanding', 'consumed']);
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
