<?php

declare(strict_types=1);

namespace App\Agent\Domain\Entity;

use App\Shared\Application\TenantScoped;
use App\Shared\Domain\Tenant;
use DateTimeImmutable;
use LogicException;
use Symfony\Component\Uid\Uuid;

class AiQuotaAlertState implements TenantScoped
{
    private ?Tenant $tenant = null;

    public function __construct(
        public readonly Uuid $id,
        public readonly string $windowName,
        public string $periodKey,
        public int $level,
        public DateTimeImmutable $updatedAt,
    ) {
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getTenant(): ?Tenant
    {
        return $this->tenant;
    }

    public function assignTenant(Tenant $tenant): void
    {
        if (null !== $this->tenant) {
            throw new LogicException('Tenant already assigned.');
        }
        $this->tenant = $tenant;
    }
}
