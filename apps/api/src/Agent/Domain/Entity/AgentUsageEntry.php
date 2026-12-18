<?php

declare(strict_types=1);

namespace App\Agent\Domain\Entity;

use App\Shared\Application\TenantScoped;
use App\Shared\Domain\Tenant;
use DateTimeImmutable;
use LogicException;
use Symfony\Component\Uid\Uuid;

/** Immutable ledger row, written idempotently by the usage ledger. */
class AgentUsageEntry implements TenantScoped
{
    private ?Tenant $tenant = null;

    /** @param array<string, int> $rates */
    public function __construct(
        public readonly Uuid $id,
        public readonly string $providerMessageId,
        public readonly ?Uuid $userId,
        public readonly ?Uuid $runId,
        public readonly string $operation,
        public readonly string $funding,
        public readonly string $model,
        public readonly string $tariffVersion,
        public readonly array $rates,
        public readonly int $inputTokens,
        public readonly int $outputTokens,
        public readonly int $cacheReadTokens,
        public readonly int $cacheCreationTokens,
        public readonly int $billingMicrotokens,
        public readonly int $costPicoUsd,
        public readonly DateTimeImmutable $recordedAt,
        public readonly string $planSnapshot = 'starter',
        public bool $platformSyncPending = true,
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
