<?php

declare(strict_types=1);

namespace App\Shared\Contracts\Event;

/** Platform registry change, consumed by optional subscription modules. */
final readonly class TenantPlanChanged
{
    public function __construct(
        public string $tenantCode,
        public string $plan,
        public bool $active,
        public string $actorId,
        public ?string $registryId = null,
    ) {
    }
}
