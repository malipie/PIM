<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\RateLimit;

use App\Shared\Contracts\Event\TenantPlanChanged;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener(event: TenantPlanChanged::class)]
final readonly class ApiLimitPlanListener
{
    public function __construct(private RedisApiRateLimiter $registry, private LoggerInterface $logger)
    {
    }

    public function __invoke(TenantPlanChanged $event): void
    {
        try {
            $this->registry->writeSettings($event->tenantCode, ['plan' => $event->plan]);
        } catch (RuntimeException) {
            $this->logger->warning('API tenant plan synchronization deferred.', ['tenant' => $event->tenantCode]);
        }
    }
}
