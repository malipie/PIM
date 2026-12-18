<?php

declare(strict_types=1);

namespace App\Identity\Application\SuperAdmin;

use App\Identity\Contracts\Policy\PlatformTenantDirectoryInterface;
use App\Identity\Domain\Rbac\RbacMatrix;
use App\Shared\Domain\Repository\TenantRepositoryInterface;
use App\Shared\Domain\Tenant;
use Symfony\Component\Uid\Uuid;

final readonly class PlatformTenantDirectory implements PlatformTenantDirectoryInterface
{
    public function __construct(
        private PlatformOperatorGuard $guard,
        private SuperAdminContext $context,
        private TenantRepositoryInterface $tenants,
    ) {
    }

    public function listTenants(): array
    {
        /** @var list<Tenant> $result */
        $result = $this->context->runCrossTenant($this->operatorId(), fn (): array => $this->tenants->findAllOrderedByCode());

        return $result;
    }

    public function findTenant(string $code): ?Tenant
    {
        /** @var Tenant|null $result */
        $result = $this->context->runCrossTenant($this->operatorId(), fn (): ?Tenant => $this->tenants->findByCode($code));

        return $result;
    }

    public function operatorId(): Uuid
    {
        return $this->guard->require(RbacMatrix::PERMISSION_PLATFORM_TENANTS_MANAGE)->getId();
    }
}
