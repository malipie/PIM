<?php

declare(strict_types=1);

namespace App\Agent\Infrastructure\Billing;

use App\Shared\Domain\Tenant;
use App\Shared\Infrastructure\Tenant\TenantScopeBinder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/** Reconcile the outbox even when the tenant makes no more AI calls. */
final readonly class AiBillingSyncTask
{
    public function __construct(
        private EntityManagerInterface $em,
        private TenantScopeBinder $binder,
        private CloudGlobalBudget $global,
        private PlatformUsagePublisher $publisher,
        private AiTokenReservationService $reservations,
    ) {
    }

    #[AsPeriodicTask(300, schedule: 'ai_billing')]
    public function sync(): void
    {
        if (!$this->global->configured()) {
            return;
        }
        foreach ($this->em->getRepository(Tenant::class)->findAll() as $tenant) {
            $this->binder->bind($tenant);
            try {
                $this->reservations->syncPending($tenant);
                $this->publisher->syncTenant($tenant);
            } finally {
                $this->binder->release();
            }
        }
    }
}
