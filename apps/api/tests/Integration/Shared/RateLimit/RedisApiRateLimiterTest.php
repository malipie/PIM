<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\RateLimit;

use App\Shared\Contracts\Event\TenantPlanChanged;
use App\Shared\Domain\Tenant;
use App\Shared\Infrastructure\RateLimit\ApiLimitPlanListener;
use App\Shared\Infrastructure\RateLimit\ApiRequestLimitPolicy;
use App\Shared\Infrastructure\RateLimit\RedisApiRateLimiter;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Redis;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Throwable;

final class RedisApiRateLimiterTest extends TestCase
{
    public function testSharedRollingWindowAndAllOrNothingAdmission(): void
    {
        $dsn = $_ENV['METRICS_REDIS_DSN'] ?? $_SERVER['METRICS_REDIS_DSN'] ?? 'redis://redis:6379/0';
        self::assertIsString($dsn);
        $namespace = 'pim:api-rate:test:'.bin2hex(random_bytes(12)).':';
        $a = new RedisApiRateLimiter($dsn, $namespace);
        $b = new RedisApiRateLimiter($dsn, $namespace);
        $redis = RedisAdapter::createConnection($dsn, ['class' => Redis::class]);
        self::assertInstanceOf(Redis::class, $redis);
        try {
            self::assertSame(0, $a->consume(['tenant' => 2, 'key-a' => 1]));
            $retry = $b->consume(['tenant' => 2, 'key-a' => 1]);
            self::assertGreaterThan(0, $retry);
            self::assertLessThanOrEqual(3600, $retry);
            self::assertSame(1, $redis->zCard($namespace.'tenant'));
            self::assertSame(0, $b->consume(['tenant' => 2, 'key-b' => 1]));
            self::assertGreaterThan(0, $a->consume(['tenant' => 2, 'key-c' => 1]));
            self::assertSame(0, $redis->zCard($namespace.'key-c'));
            self::assertSame(0, $a->consume(['other-tenant' => 1]));
            $redis->zAdd($namespace.'tenant', (int) (microtime(true) * 1000) - 3601000, 'old');
            self::assertSame(0, $b->consume(['tenant' => 3]));
            self::assertSame(3, $redis->zCard($namespace.'tenant'));
        } finally {
            $redis->del([$namespace.'tenant', $namespace.'key-a', $namespace.'key-b', $namespace.'key-c', $namespace.'other-tenant']);
        }
    }

    public function testSharedPolicyUsesStableTenantCodeAcrossSeparateDatabases(): void
    {
        $dsn = $_ENV['METRICS_REDIS_DSN'] ?? $_SERVER['METRICS_REDIS_DSN'] ?? 'redis://redis:6379/0';
        self::assertIsString($dsn);
        $namespace = 'pim:api-rate:test:'.bin2hex(random_bytes(12)).':';
        $registry = new RedisApiRateLimiter($dsn, $namespace, $dsn);
        $policy = new ApiRequestLimitPolicy('prod', $registry);
        $platform = new Tenant('client', 'Client', plan: Tenant::PLAN_PRO);
        $local = new Tenant('client', 'Client');
        $redis = RedisAdapter::createConnection($dsn, ['class' => Redis::class]);
        self::assertInstanceOf(Redis::class, $redis);
        try {
            self::assertSame('client:', $policy->prefix($local));
            self::assertSame(60000, $policy->effective($local)['tenant']);
            new ApiLimitPlanListener($registry, new NullLogger())(new TenantPlanChanged($platform->getCode(), Tenant::PLAN_PRO, true, 'operator'));
            $registry->writeSettings($platform->getCode(), ['tenant' => 3, 'machine' => 10]);
            self::assertSame(3, $policy->effective($local)['machine']);
            self::assertSame(3, $policy->effective($local)['tenant']);
            self::assertSame(0, $registry->consume(['client:tenant' => 3]));
            $registry->writeSettings('client', ['tenant' => 1]);
            self::assertGreaterThan(0, $registry->consume(['client:tenant' => $policy->effective($local)['tenant']]));
            $registry->writeSettings('client', ['tenant' => 0, 'machine' => 0]);
            self::assertSame(120000, $policy->effective($local)['tenant']);
            self::assertSame(5000, $policy->effective($local)['machine']);
        } finally {
            $redis->del([$namespace.'settings:client', $namespace.'client:tenant']);
        }
    }

    public function testConcurrentWorkersCannotOvershootTenantBudget(): void
    {
        $dsn = $_ENV['METRICS_REDIS_DSN'] ?? $_SERVER['METRICS_REDIS_DSN'] ?? 'redis://redis:6379/0';
        self::assertIsString($dsn);
        $namespace = 'pim:api-rate:test:'.bin2hex(random_bytes(12)).':';
        $children = [];
        for ($i = 0; $i < 3; ++$i) {
            $pid = pcntl_fork();
            self::assertGreaterThanOrEqual(0, $pid);
            if (0 === $pid) {
                try {
                    $limiter = new RedisApiRateLimiter($dsn, $namespace);
                    for ($request = 0; $request < 30; ++$request) {
                        $limiter->consume(['tenant' => 25]);
                    }
                    exit(0);
                } catch (Throwable) {
                    exit(1);
                }
            }
            $children[] = $pid;
        }
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
            self::assertIsInt($status);
            self::assertSame(0, pcntl_wexitstatus($status));
        }
        $redis = RedisAdapter::createConnection($dsn, ['class' => Redis::class]);
        self::assertInstanceOf(Redis::class, $redis);
        try {
            self::assertSame(25, $redis->zCard($namespace.'tenant'));
        } finally {
            $redis->del($namespace.'tenant');
        }
    }
}
