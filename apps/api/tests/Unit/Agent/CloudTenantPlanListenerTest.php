<?php

declare(strict_types=1);

namespace App\Tests\Unit\Agent;

use App\Agent\Infrastructure\Billing\CloudGlobalBudget;
use App\Agent\Infrastructure\Billing\CloudTenantPlanListener;
use App\Shared\Contracts\Event\TenantPlanChanged;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class CloudTenantPlanListenerTest extends TestCase
{
    #[Test]
    public function unavailableBillingRegistryDoesNotAbortTenantLifecycle(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('AI tenant allocation sync deferred.', ['tenant' => 'demo']);
        $listener = new CloudTenantPlanListener(new CloudGlobalBudget('redis://127.0.0.1:1'), $logger);
        $listener(new TenantPlanChanged('demo', 'starter', false, 'operator', 'registry-id'));
    }
}
