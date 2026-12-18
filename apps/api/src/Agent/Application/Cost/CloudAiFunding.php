<?php

declare(strict_types=1);

namespace App\Agent\Application\Cost;

use App\Agent\Domain\Exception\AgentUnavailableException;
use App\Agent\Infrastructure\Billing\AiTokenQuotaService;
use App\Shared\Domain\Tenant;
use SensitiveParameter;

/** A deployment explicitly assigns Harmon funding to one tenant code. */
final readonly class CloudAiFunding
{
    public function __construct(
        private AiTokenQuotaService $quotas,
        private string $tenantCode,
        private bool $enabled,
        #[SensitiveParameter]
        private string $apiKey,
    ) {
    }

    public function selected(Tenant $tenant): bool
    {
        return '' !== $this->tenantCode && $tenant->getCode() === $this->tenantCode;
    }

    public function available(Tenant $tenant): bool
    {
        return $this->selected($tenant)
            && $this->enabled
            && $tenant->isActive()
            && str_starts_with($this->apiKey, 'sk-ant-')
            && $this->quotas->limits($tenant)->monthly > 0;
    }

    public function key(Tenant $tenant): string
    {
        if (!$this->available($tenant)) {
            throw AgentUnavailableException::cloudUnavailable();
        }

        return $this->apiKey;
    }
}
