<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\RateLimit;

use App\Identity\Contracts\Policy\PlatformTenantDirectoryInterface;
use App\Identity\Presentation\Controller\PlatformApiLimitsController;
use App\Shared\Domain\Tenant;
use App\Shared\Infrastructure\RateLimit\ApiRequestLimitPolicy;
use App\Shared\Infrastructure\RateLimit\RedisApiRateLimiter;
use PHPUnit\Framework\TestCase;
use Redis;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

use const JSON_THROW_ON_ERROR;

final class PlatformApiLimitsControllerTest extends TestCase
{
    public function testOperatorSetsAndRestoresPolicyAndValidatesTargets(): void
    {
        $dsn = $_ENV['METRICS_REDIS_DSN'] ?? $_SERVER['METRICS_REDIS_DSN'] ?? 'redis://redis:6379/0';
        self::assertIsString($dsn);
        $namespace = 'pim:api-rate:test:'.bin2hex(random_bytes(12)).':';
        $registry = new RedisApiRateLimiter($dsn, $namespace, $dsn);
        $tenant = new Tenant('client', 'Client');
        $directory = $this->createStub(PlatformTenantDirectoryInterface::class);
        $directory->method('listTenants')->willReturn([$tenant]);
        $directory->method('findTenant')->willReturnMap([['client', $tenant], ['unknown', null]]);
        $controller = new PlatformApiLimitsController($directory, new ApiRequestLimitPolicy('prod', $registry), $registry, 'prod');
        $redis = RedisAdapter::createConnection($dsn, ['class' => Redis::class]);
        self::assertInstanceOf(Redis::class, $redis);
        try {
            self::assertStringContainsString('60000', (string) $controller->list()->getContent());
            /** @param array<string, mixed> $body */
            $update = static fn (array $body): Request => Request::create('/', 'POST', content: json_encode($body, JSON_THROW_ON_ERROR));
            self::assertSame(200, $controller->update($update(['tenant_code' => 'client', 'machine' => 17]))->getStatusCode());
            self::assertStringContainsString('"machine":17', (string) $controller->list()->getContent());
            self::assertSame(200, $controller->update($update(['tenant_code' => 'client']))->getStatusCode());
            self::assertStringContainsString('"machine":1000', (string) $controller->list()->getContent());
            try {
                $controller->update($update(['tenant_code' => 'client', 'machine' => -5]));
                self::fail('Invalid limit accepted');
            } catch (BadRequestHttpException $exception) {
                self::assertSame(400, $exception->getStatusCode());
            }
            $this->expectException(NotFoundHttpException::class);
            $controller->update($update(['tenant_code' => 'unknown']));
        } finally {
            $redis->del($namespace.'settings:client');
        }
    }

    public function testProductionOperatorRequiresSharedRegistry(): void
    {
        $registry = new RedisApiRateLimiter('redis://redis:6379', 'test:');
        $controller = new PlatformApiLimitsController($this->createStub(PlatformTenantDirectoryInterface::class), new ApiRequestLimitPolicy('prod', $registry), $registry, 'prod');
        $this->expectException(ServiceUnavailableHttpException::class);
        $controller->list();
    }
}
