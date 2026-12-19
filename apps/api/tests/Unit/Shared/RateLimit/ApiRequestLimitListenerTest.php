<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\RateLimit;

use App\Shared\Application\TenantContext;
use App\Shared\Application\UserIdentityAware;
use App\Shared\Domain\Tenant;
use App\Shared\Infrastructure\RateLimit\ApiRequestLimitListener;
use App\Shared\Infrastructure\RateLimit\ApiRequestLimitPolicy;
use App\Shared\Infrastructure\RateLimit\RedisApiRateLimiter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Uid\Uuid;

final class ApiRequestLimitListenerTest extends TestCase
{
    public function testAnonymousAndSubrequestsAreIgnoredAndUnavailableStorageFailsClosed(): void
    {
        $tokens = new TokenStorage();
        $tenants = new TenantContext();
        $tenants->set(new Tenant('test', 'Test'));
        $listener = new ApiRequestLimitListener($tokens, $tenants, new ApiRequestLimitPolicy('prod'), new RedisApiRateLimiter('invalid://localhost', 'test:'));
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('/api/products');
        $anonymous = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
        $listener($anonymous);
        self::assertNull($anonymous->getResponse());
        $user = $this->createStub(UserIdentityAware::class);
        $user->method('getId')->willReturn(Uuid::v7());
        $token = $this->createStub(TokenInterface::class);
        $token->method('getUser')->willReturn($user);
        $tokens->setToken($token);
        $subrequest = new RequestEvent($kernel, $request, HttpKernelInterface::SUB_REQUEST);
        $listener($subrequest);
        self::assertNull($subrequest->getResponse());
        $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
        $listener($event);
        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(503, $response->getStatusCode());
        self::assertSame('5', $response->headers->get('Retry-After'));
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
    }
}
