<?php

declare(strict_types=1);

namespace App\Agent\Infrastructure\Billing;

use App\Agent\Domain\Exception\AgentUnavailableException;
use App\Shared\Contracts\Event\TenantPlanChanged;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener(event: TenantPlanChanged::class)]
final readonly class CloudTenantPlanListener
{
    public function __construct(private CloudGlobalBudget $global, private LoggerInterface $logger)
    {
    }

    public function __invoke(TenantPlanChanged $event): void
    {
        try {
            $this->global->syncTenantPlan($event->tenantCode, $event->plan, $event->active, $event->actorId, $event->registryId);
        } catch (AgentUnavailableException) {
            // Tenant lifecycle stays authoritative. The operator report reconciles
            // registry plan/status again before displaying allocations.
            $this->logger->warning('AI tenant allocation sync deferred.', ['tenant' => $event->tenantCode]);
        }
    }
}
