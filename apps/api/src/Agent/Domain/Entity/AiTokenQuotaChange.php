<?php

declare(strict_types=1);

namespace App\Agent\Domain\Entity;

use App\Shared\Application\TenantScoped;
use App\Shared\Domain\Tenant;
use DateTimeImmutable;
use LogicException;
use Symfony\Component\Uid\Uuid;

/** Append-only operator quota changes; null limits reset to the current plan. */
class AiTokenQuotaChange implements TenantScoped
{
    private ?Tenant $tenant = null;

    public function __construct(
        public readonly Uuid $id,
        public readonly ?int $monthly,
        public readonly ?int $daily,
        public readonly ?int $weekly,
        public readonly string $reason,
        public readonly DateTimeImmutable $createdAt,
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
