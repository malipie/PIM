<?php

declare(strict_types=1);

namespace App\Agent\Infrastructure\Billing;

use App\Shared\Contracts\Event\TenantPlanChanged;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener(event: TenantPlanChanged::class)]
final readonly class CloudTenantPlanListener
{
    public function __construct(private CloudGlobalBudget $global)
    {
    }

    public function __invoke(TenantPlanChanged $event): void
    {
        $this->global->syncTenantPlan($event->tenantCode, $event->plan, $event->active, $event->actorId);
    }
}
