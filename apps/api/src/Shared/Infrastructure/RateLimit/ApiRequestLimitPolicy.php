<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\RateLimit;

use App\Shared\Application\Auth\ApiKeyPrincipal;
use App\Shared\Application\UserIdentityAware;
use App\Shared\Domain\Tenant;
use Symfony\Component\HttpFoundation\Request;

final readonly class ApiRequestLimitPolicy
{
    public function __construct(private string $environment)
    {
    }

    /** @return non-empty-array<string, positive-int> */
    public function buckets(Tenant $tenant, ApiKeyPrincipal|UserIdentityAware $principal, Request $request): array
    {
        $prefix = $tenant->getId()->toRfc4122().':';
        $limits = [$prefix.'tenant' => 'prod' === $this->environment ? 60000 : 1000000];
        if ($principal instanceof ApiKeyPrincipal) {
            $limits[$prefix.'key:'.$principal->keyId()->toRfc4122()] = 1000;
        } else {
            $limits[$prefix.'user:'.$principal->getId()->toRfc4122()] = 'prod' === $this->environment ? 12000 : 500000;
            $tokenId = $request->attributes->get('_api_token_id');
            if (\is_string($tokenId)) {
                $limits[$prefix.'token:'.$tokenId] = 1000;
            }
        }
        if (!$request->isMethodSafe() && 1 === preg_match('~^/api/(?:backups|(?:products|objects)/(?:bulk[^/]*(?:/[^/]+)?|export)|import-sessions(?:/parse-preview)?|import-schedules/[^/]+/run-now|exports/(?:sessions/[^/]+/rerun|profiles/[^/]+/run)|agent/(?:runs(?:/[^/]+/messages)?|content/bulk-generate))$~D', $request->getPathInfo())) {
            $limits[$prefix.'expensive'] = 'prod' === $this->environment ? 120 : 100000;
        }

        return $limits;
    }
}
