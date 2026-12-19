<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\RateLimit;

use App\Shared\Application\Auth\ApiKeyPrincipal;
use App\Shared\Application\Auth\ApiProfileLimitProvider;
use App\Shared\Application\UserIdentityAware;
use App\Shared\Domain\Tenant;
use Symfony\Component\HttpFoundation\Request;

final readonly class ApiRequestLimitPolicy
{
    public function __construct(
        private string $environment,
        private ?RedisApiRateLimiter $registry = null,
        private ?ApiProfileLimitProvider $profiles = null,
    ) {
    }

    /** @return non-empty-array<string, positive-int> */
    public function buckets(Tenant $tenant, ApiKeyPrincipal|UserIdentityAware $principal, Request $request): array
    {
        $prefix = $this->prefix($tenant);
        $policy = $this->effective($tenant);
        $limits = [$prefix.'tenant' => $policy['tenant']];
        if ($principal instanceof ApiKeyPrincipal) {
            $limits[$prefix.'key:'.$principal->keyId()->toRfc4122()] = max(1, min($policy['machine'], $principal->rateLimitPerHour()));
            foreach ($this->profiles?->limits($principal, $request) ?? [] as $id => $hourlyLimit) {
                $limits[$prefix.'profile:'.$id] = max(1, min($policy['machine'], $hourlyLimit));
            }
        } else {
            $limits[$prefix.'user:'.$principal->getId()->toRfc4122()] = $policy['user'];
            $tokenId = $request->attributes->get('_api_token_id');
            if (\is_string($tokenId)) {
                $limits[$prefix.'token:'.$tokenId] = max(1, min($policy['machine'], $request->attributes->getInt('_api_token_hourly_limit', 1000)));
            }
        }
        if (!$request->isMethodSafe() && 1 === preg_match('~^/api/(?:backups|(?:products|objects)/(?:bulk[^/]*(?:/[^/]+)?|export)|import-sessions(?:/parse-preview)?|import-schedules/[^/]+/run-now|exports/(?:sessions/[^/]+/rerun|profiles/[^/]+/run)|agent/(?:runs(?:/[^/]+/messages)?|content/bulk-generate))$~D', $request->getPathInfo())) {
            $limits[$prefix.'expensive'] = $policy['expensive'];
        }

        return $limits;
    }

    public function prefix(Tenant $tenant): string
    {
        return (true === $this->registry?->shared() ? $tenant->getCode() : $tenant->getId()->toRfc4122()).':';
    }

    /** @return array{tenant: positive-int, user: positive-int, machine: positive-int, expensive: positive-int} */
    public function effective(Tenant $tenant): array
    {
        $settings = $this->registry?->settings($tenant->getCode()) ?? [];
        $plan = $settings['plan'] ?? $tenant->getPlan();
        $defaults = match ($plan) {
            Tenant::PLAN_PRO => ['tenant' => 120000, 'user' => 24000, 'machine' => 5000, 'expensive' => 240],
            Tenant::PLAN_ENTERPRISE => ['tenant' => 240000, 'user' => 48000, 'machine' => 10000, 'expensive' => 480],
            default => ['tenant' => 60000, 'user' => 12000, 'machine' => 1000, 'expensive' => 120],
        };
        if ('prod' !== $this->environment) {
            $defaults = ['tenant' => 1000000, 'user' => 500000, 'machine' => $defaults['machine'], 'expensive' => 100000];
        }

        $tenantLimit = self::limit($settings, 'tenant', $defaults['tenant']);

        return [
            'tenant' => $tenantLimit,
            'user' => min($tenantLimit, self::limit($settings, 'user', $defaults['user'])),
            'machine' => min($tenantLimit, self::limit($settings, 'machine', $defaults['machine'])),
            'expensive' => min($tenantLimit, self::limit($settings, 'expensive', $defaults['expensive'])),
        ];
    }

    /**
     * @param array<string, string> $settings
     * @param positive-int          $fallback
     *
     * @return positive-int
     */
    private static function limit(array $settings, string $key, int $fallback): int
    {
        $value = (int) ($settings[$key] ?? 0);

        return $value > 0 ? min(300000, $value) : $fallback;
    }
}
