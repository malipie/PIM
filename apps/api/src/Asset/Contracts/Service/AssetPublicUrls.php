<?php

declare(strict_types=1);

namespace App\Asset\Contracts\Service;

use App\Shared\Domain\Tenant;

interface AssetPublicUrls
{
    /**
     * Resolves published original-file URLs for asset or catalog object ids.
     *
     * @param list<string> $ids
     *
     * @return array<string, string>
     */
    public function resolve(array $ids, Tenant $tenant): array;
}
