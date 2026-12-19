<?php

declare(strict_types=1);

namespace App\ApiConfigurator\Application;

use App\ApiConfigurator\Domain\Repository\ApiProfileRepositoryInterface;
use App\Shared\Application\Auth\ApiKeyPrincipal;
use App\Shared\Application\Auth\ApiProfileLimitProvider as LimitProvider;
use Symfony\Component\HttpFoundation\Request;

final readonly class ApiProfileLimitProvider implements LimitProvider
{
    public function __construct(private ApiProfileResolver $resolver, private ApiProfileRepositoryInterface $profiles)
    {
    }

    public function limits(ApiKeyPrincipal $key, Request $request): array
    {
        $selected = $this->resolver->resolveFromRequest($request);
        if (null !== $selected) {
            return [$selected->getId()->toRfc4122() => $selected->getRateLimitPerHour()];
        }
        // Unqualified calls from a multi-profile key count against all its
        // allowed profiles, so omitting the selector cannot evade a limit.
        $limits = [];
        foreach ($key->scopes() as $code) {
            $profile = $this->profiles->findByCode($code);
            if (null !== $profile) {
                $limits[$profile->getId()->toRfc4122()] = $profile->getRateLimitPerHour();
            }
        }

        return $limits;
    }
}
