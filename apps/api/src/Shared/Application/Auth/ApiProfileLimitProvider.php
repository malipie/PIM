<?php

declare(strict_types=1);

namespace App\Shared\Application\Auth;

use Symfony\Component\HttpFoundation\Request;

interface ApiProfileLimitProvider
{
    /** @return array<string, int> Profile UUID to configured hourly allowance. */
    public function limits(ApiKeyPrincipal $key, Request $request): array;
}
