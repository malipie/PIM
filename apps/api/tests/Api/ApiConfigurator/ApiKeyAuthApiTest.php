<?php

declare(strict_types=1);

namespace App\Tests\Api\ApiConfigurator;

use App\ApiConfigurator\Application\ApiKeyGenerator;
use App\ApiConfigurator\Domain\Entity\ApiKey;
use App\ApiConfigurator\Domain\Entity\ApiProfile;
use App\ApiConfigurator\Domain\Enum\OutputFormat;
use App\ApiConfigurator\Domain\Repository\ApiKeyRepositoryInterface;
use App\ApiConfigurator\Domain\Repository\ApiProfileRepositoryInterface;
use App\Shared\Application\TenantContext;
use App\Shared\Domain\Tenant;
use App\Shared\Infrastructure\RateLimit\RedisApiRateLimiter;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;

use const JSON_THROW_ON_ERROR;

/**
 * End-to-end coverage for X-API-Key authentication (#94 / 0.10.5).
 *
 * Mints a real key + profile through the application services so the
 * Argon2id verify + tenant resolution happens through the same path
 * production uses. Each test boots a fresh kernel.
 */
final class ApiKeyAuthApiTest extends ApiConfiguratorApiTestCase
{
    #[Test]
    public function getCollectionAuthenticatesWithApiKey(): void
    {
        $rawKey = $this->seedKeyWithScope('storefront');

        $client = static::createClient();
        $response = $client->request('GET', '/api/api_profiles', [
            'headers' => ['X-API-Key' => $rawKey],
        ]);
        self::assertResponseIsSuccessful();
        $body = $response->toArray();
        self::assertGreaterThanOrEqual(1, $body['totalItems'] ?? 0);
    }

    #[Test]
    public function exhaustedKeyReturnsProblemWithRetryAfter(): void
    {
        $rawKey = $this->seedKeyWithScope('storefront');
        $key = self::getContainer()->get(ApiKeyRepositoryInterface::class)->findByKeyPrefix(substr($rawKey, 0, 12));
        self::assertNotNull($key);
        $tenant = $key->getTenant();
        self::assertNotNull($tenant);
        $limiter = self::getContainer()->get(RedisApiRateLimiter::class);
        $bucket = $tenant->getId()->toRfc4122().':key:'.$key->getId()->toRfc4122();
        for ($i = 0; $i < 999; ++$i) {
            self::assertSame(0, $limiter->consume([$bucket => 1000]));
        }
        $client = static::createClient();
        $headers = ['X-API-Key' => $rawKey];
        $client->request('GET', '/api/api_profiles', ['headers' => $headers]);
        self::assertResponseIsSuccessful();
        $response = $client->request('GET', '/api/api_profiles', ['headers' => $headers]);
        self::assertResponseStatusCodeSame(429);
        self::assertResponseHeaderSame('content-type', 'application/problem+json');
        self::assertGreaterThan(0, (int) $response->getHeaders(false)['retry-after'][0]);
        self::assertSame(429, $response->toArray(false)['status']);
    }

    #[Test]
    public function profileAndKeyAllowancesAreActuallyEnforced(): void
    {
        $rawKey = $this->seedKeyWithScope('low-profile', profileLimit: 2, keyLimit: 5);
        $client = static::createClient();
        $headers = ['X-API-Key' => $rawKey];
        $client->request('GET', '/api/api_profiles', ['headers' => $headers]);
        self::assertResponseIsSuccessful();
        $client->request('GET', '/api/api_profiles', ['headers' => $headers]);
        self::assertResponseIsSuccessful();
        $client->request('GET', '/api/api_profiles', ['headers' => $headers]);
        self::assertResponseStatusCodeSame(429);
    }

    #[Test]
    public function userTokenCanChooseLowerHourlyAllowance(): void
    {
        $client = $this->authenticatedClient();
        $response = $client->request('POST', '/api/api-tokens', ['json' => ['name' => 'low-limit', 'scopes' => ['read-only'], 'rate_limit_per_hour' => 2]]);
        self::assertResponseStatusCodeSame(201);
        $token = $response->toArray();
        self::assertSame(2, $token['rate_limit_per_hour']);
        $list = $client->request('GET', '/api/api-tokens')->toArray();
        self::assertIsArray($list['member']);
        self::assertIsArray($list['member'][0]);
        self::assertSame(2, $list['member'][0]['rate_limit_per_hour']);
        $client->request('POST', '/api/api-tokens', ['json' => ['name' => 'invalid-limit', 'rate_limit_per_hour' => 0]]);
        self::assertResponseStatusCodeSame(400);
        self::assertIsString($token['plaintext']);
        $headers = ['Authorization' => 'Token '.$token['plaintext']];
        $client->request('GET', '/api/auth/me', ['headers' => $headers]);
        self::assertResponseIsSuccessful();
        $client->request('GET', '/api/auth/me', ['headers' => $headers]);
        self::assertResponseIsSuccessful();
        $client->request('GET', '/api/auth/me', ['headers' => $headers]);
        self::assertResponseStatusCodeSame(429);
    }

    #[Test]
    public function unknownKeyIsRejected(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/api_profiles', [
            'headers' => ['X-API-Key' => 'pim_live_DEADBEEFDEADBEEFDEADBEEFDEADBEEF12'],
        ]);
        self::assertResponseStatusCodeSame(401);
    }

    #[Test]
    public function revokedKeyIsRejected(): void
    {
        $rawKey = $this->seedKeyWithScope('storefront', revoked: true);

        $client = static::createClient();
        $client->request('GET', '/api/api_profiles', [
            'headers' => ['X-API-Key' => $rawKey],
        ]);
        self::assertResponseStatusCodeSame(401);
    }

    #[Test]
    public function apiKeyCannotPerformWriteOperations(): void
    {
        $rawKey = $this->seedKeyWithScope('storefront');

        $client = static::createClient();
        $client->request('POST', '/api/api_profiles', [
            'headers' => [
                'X-API-Key' => $rawKey,
                'content-type' => 'application/ld+json',
            ],
            'body' => json_encode([
                'code' => 'newprofile',
                'name' => 'Should Not Create',
                'outputFormat' => 'json_ld',
            ], JSON_THROW_ON_ERROR),
        ]);
        self::assertResponseStatusCodeSame(403);
    }

    private function seedKeyWithScope(string $profileCode, bool $revoked = false, int $profileLimit = 1000, int $keyLimit = 1000): string
    {
        $em = $this->em();
        $tenant = $em->getRepository(Tenant::class)->findOneBy(['code' => self::TENANT_CODE]);
        \assert($tenant instanceof Tenant);
        self::getContainer()->get(TenantContext::class)->set($tenant);

        $profile = new ApiProfile($profileCode, ucfirst($profileCode), OutputFormat::JSON_LD);
        $profile->setRateLimitPerHour($profileLimit);
        self::getContainer()->get(ApiProfileRepositoryInterface::class)->save($profile);

        $generator = self::getContainer()->get(ApiKeyGenerator::class);
        $generated = $generator->generate();
        $apiKey = new ApiKey(
            keyHash: $generated->keyHash,
            keyPrefix: $generated->keyPrefix,
            name: 'demo-key',
            scopes: [$profileCode],
            rateLimitPerHour: $keyLimit,
        );
        if ($revoked) {
            $apiKey->revoke(new DateTimeImmutable());
        }
        self::getContainer()->get(ApiKeyRepositoryInterface::class)->save($apiKey);

        return $generated->rawKey;
    }
}
