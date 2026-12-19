<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\RateLimit;

use App\Shared\Application\Auth\ApiKeyPrincipal;
use App\Shared\Application\UserIdentityAware;
use App\Shared\Domain\Tenant;
use App\Shared\Infrastructure\RateLimit\ApiRequestLimitPolicy;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

final class ApiRequestLimitPolicyTest extends TestCase
{
    public function testAllAuthMethodsShareTenantBudgetAndUserTokensShareUserBudget(): void
    {
        $tenant = new Tenant('test', 'Test');
        $prefix = $tenant->getId()->toRfc4122().':';
        $policy = new ApiRequestLimitPolicy('prod');
        $user = $this->createStub(UserIdentityAware::class);
        $userId = Uuid::v7();
        $user->method('getId')->willReturn($userId);
        $key = $this->createStub(ApiKeyPrincipal::class);
        $keyId = Uuid::v7();
        $key->method('keyId')->willReturn($keyId);
        $key->method('rateLimitPerHour')->willReturn(1000);
        $request = Request::create('/api/products');
        $jwt = $policy->buckets($tenant, $user, $request);
        self::assertSame([$prefix.'tenant' => 60000, $prefix.'user:'.$userId->toRfc4122() => 12000], $jwt);
        $tokenId = Uuid::v7()->toRfc4122();
        $request->attributes->set('_api_token_id', $tokenId);
        self::assertSame($jwt + [$prefix.'token:'.$tokenId => 1000], $policy->buckets($tenant, $user, $request));
        self::assertSame([$prefix.'tenant' => 60000, $prefix.'key:'.$keyId->toRfc4122() => 1000], $policy->buckets($tenant, $key, $request));
        self::assertArrayNotHasKey($prefix.'tenant', $policy->buckets(new Tenant('other', 'Other'), $user, $request));
        $expensive = $policy->buckets($tenant, $user, Request::create('/api/import-sessions', 'POST'));
        self::assertSame(120, $expensive[$prefix.'expensive']);
        self::assertArrayNotHasKey($prefix.'expensive', $policy->buckets($tenant, $user, Request::create('/api/import-sessions')));
        self::assertSame(1000000, new ApiRequestLimitPolicy('dev')->buckets($tenant, $user, $request)[$prefix.'tenant']);
    }
}
