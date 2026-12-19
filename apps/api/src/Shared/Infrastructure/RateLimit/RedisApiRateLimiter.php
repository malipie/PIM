<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\RateLimit;

use Redis;
use RuntimeException;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Throwable;

/** Atomically admit a request into every applicable rolling-hour bucket. */
final class RedisApiRateLimiter
{
    private const string CONSUME = <<<'LUA'
        local clock = redis.call('TIME')
        local now = tonumber(clock[1]) * 1000 + math.floor(tonumber(clock[2]) / 1000)
        local window = 3600000
        local retry = 0
        for i, key in ipairs(KEYS) do
            redis.call('ZREMRANGEBYSCORE', key, '-inf', now - window)
            local count = redis.call('ZCARD', key)
            local limit = tonumber(ARGV[i])
            if count >= limit then
                local oldest = redis.call('ZRANGE', key, count - limit, count - limit, 'WITHSCORES')
                retry = math.max(retry, math.ceil((tonumber(oldest[2]) + window - now) / 1000))
            end
        end
        if retry > 0 then return retry end
        for _, key in ipairs(KEYS) do
            redis.call('ZADD', key, now, ARGV[#KEYS + 1])
            redis.call('PEXPIRE', key, window + 1000)
        end
        return 0
        LUA;

    private ?Redis $redis = null;

    public function __construct(private readonly string $dsn, private readonly string $namespace, private readonly string $sharedDsn = '')
    {
    }

    /** @param non-empty-array<string, positive-int> $limits */
    public function consume(array $limits): int
    {
        $keys = array_map(fn (string $key): string => $this->namespace.$key, array_keys($limits));
        try {
            $result = $this->connection()->eval(self::CONSUME, [...$keys, ...array_values($limits), bin2hex(random_bytes(16))], \count($keys));
            if (!\is_int($result) || $result < 0) {
                throw new RuntimeException('Invalid API rate-limit reply.');
            }

            return $result;
        } catch (Throwable $exception) {
            $this->redis = null;
            throw new ApiRateLimitStorageUnavailable('API rate-limit storage unavailable.', $exception);
        }
    }

    public function shared(): bool
    {
        return '' !== $this->sharedDsn;
    }

    /** @return array<string, string> */
    public function settings(string $code): array
    {
        try {
            $values = $this->connection()->hGetAll($this->namespace.'settings:'.$code);
            if (!\is_array($values)) {
                throw new RuntimeException('Invalid API rate-limit settings.');
            }

            $settings = [];
            foreach ($values as $key => $value) {
                $settings[(string) $key] = $value;
            }

            return $settings;
        } catch (Throwable $exception) {
            $this->redis = null;
            throw new ApiRateLimitStorageUnavailable('API rate-limit storage unavailable.', $exception);
        }
    }

    /** @param array<string, string|int> $settings */
    public function writeSettings(string $code, array $settings): void
    {
        try {
            if (!$this->connection()->hMset($this->namespace.'settings:'.$code, $settings)) {
                throw new RuntimeException('API rate-limit settings write failed.');
            }
        } catch (Throwable $exception) {
            $this->redis = null;
            throw new ApiRateLimitStorageUnavailable('API rate-limit storage unavailable.', $exception);
        }
    }

    private function connection(): Redis
    {
        if (!$this->redis instanceof Redis || !$this->redis->isConnected()) {
            $connection = RedisAdapter::createConnection('' !== $this->sharedDsn ? $this->sharedDsn : $this->dsn, ['class' => Redis::class, 'timeout' => 1.0, 'read_timeout' => 2.0]);
            if (!$connection instanceof Redis) {
                throw new RuntimeException('API rate limits require a standalone Redis connection.');
            }
            $this->redis = $connection;
        }

        return $this->redis;
    }
}
