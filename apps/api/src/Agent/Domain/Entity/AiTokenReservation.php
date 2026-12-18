<?php

declare(strict_types=1);

namespace App\Agent\Domain\Entity;

use App\Shared\Application\TenantScoped;
use App\Shared\Domain\Tenant;
use DateTimeImmutable;
use LogicException;
use Symfony\Component\Uid\Uuid;

/** An in-flight or uncertain request holds its conservative maximum expense. */
class AiTokenReservation implements TenantScoped
{
    private ?Tenant $tenant = null;

    /**
     * @param array<string, mixed>|null                 $pricingSnapshot
     * @param list<array{id: string, amount: int}>|null $packageHolds
     * @param list<array{id: string, amount: int}>|null $packageConsumed
     */
    public function __construct(
        public readonly Uuid $id,
        public readonly ?Uuid $userId,
        public readonly ?Uuid $runId,
        public readonly string $operation,
        public readonly string $funding,
        public readonly string $model,
        public readonly int $reservedMicrotokens,
        public readonly int $reservedProviderTokens,
        public readonly DateTimeImmutable $createdAt,
        public readonly DateTimeImmutable $expiresAt,
        public string $state,
        public ?string $resolution = null,
        public bool $globalSyncPending = false,
        public ?string $reconciliationReason = null,
        public readonly ?array $pricingSnapshot = null,
        public readonly ?array $packageHolds = null,
        public ?array $packageConsumed = null,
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
