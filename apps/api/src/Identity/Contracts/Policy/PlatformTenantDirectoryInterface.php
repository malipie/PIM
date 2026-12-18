<?php

declare(strict_types=1);

namespace App\Identity\Contracts\Policy;

use App\Shared\Domain\Tenant;
use Symfony\Component\Uid\Uuid;

/** Operator-authorized read seam into the platform tenant registry. */
interface PlatformTenantDirectoryInterface
{
    /** @return list<Tenant> */
    public function listTenants(): array;

    public function findTenant(string $code): ?Tenant;

    public function operatorId(): Uuid;
}
