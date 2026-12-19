<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\RateLimit;

use App\Shared\Application\Auth\ApiKeyPrincipal;
use App\Shared\Application\TenantContext;
use App\Shared\Application\UserIdentityAware;
use RuntimeException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/** After authentication and tenant binding, before invoking API controllers. */
#[AsEventListener(event: RequestEvent::class, priority: -8)]
final readonly class ApiRequestLimitListener
{
    public function __construct(
        private TokenStorageInterface $tokens,
        private TenantContext $tenants,
        private ApiRequestLimitPolicy $policy,
        private RedisApiRateLimiter $limiter,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !str_starts_with($request->getPathInfo(), '/api/')) {
            return;
        }
        $principal = $this->tokens->getToken()?->getUser();
        $tenant = $this->tenants->get();
        if (null === $tenant || (!$principal instanceof ApiKeyPrincipal && !$principal instanceof UserIdentityAware)) {
            return;
        }
        try {
            $retry = $this->limiter->consume($this->policy->buckets($tenant, $principal, $request));
        } catch (RuntimeException) {
            $this->reject($event, Response::HTTP_SERVICE_UNAVAILABLE, 'API rate-limit storage temporarily unavailable.', 5);

            return;
        }
        if ($retry > 0) {
            $this->reject($event, Response::HTTP_TOO_MANY_REQUESTS, 'API request limit exceeded. Try again later.', $retry);
        }
    }

    private function reject(RequestEvent $event, int $status, string $detail, int $retry): void
    {
        $event->setResponse(new JsonResponse([
            'type' => '/errors/'.$status,
            'title' => Response::$statusTexts[$status],
            'status' => $status,
            'detail' => $detail,
        ], $status, ['Content-Type' => 'application/problem+json', 'Retry-After' => (string) $retry]));
    }
}
