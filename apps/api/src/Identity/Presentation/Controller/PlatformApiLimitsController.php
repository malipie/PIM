<?php

declare(strict_types=1);

namespace App\Identity\Presentation\Controller;

use App\Identity\Contracts\Attribute\RequiresPermission;
use App\Identity\Contracts\Policy\PlatformTenantDirectoryInterface;
use App\Shared\Infrastructure\RateLimit\ApiRequestLimitPolicy;
use App\Shared\Infrastructure\RateLimit\RedisApiRateLimiter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/admin/tenants/api-limits')]
final readonly class PlatformApiLimitsController
{
    public function __construct(
        private PlatformTenantDirectoryInterface $tenants,
        private ApiRequestLimitPolicy $policy,
        private RedisApiRateLimiter $registry,
        private string $environment,
    ) {
    }

    #[Route('', name: 'pim_platform_api_limits', methods: ['GET'])]
    #[RequiresPermission(module: 'platform.tenants', action: 'manage')]
    public function list(): JsonResponse
    {
        $this->requireRegistry();
        $rows = [];
        foreach ($this->tenants->listTenants() as $tenant) {
            $settings = $this->registry->settings($tenant->getCode());
            $overrides = [];
            foreach (['tenant', 'user', 'machine', 'expensive'] as $field) {
                $value = (int) ($settings[$field] ?? 0);
                $overrides[$field] = $value > 0 ? $value : null;
            }
            $rows[] = ['code' => $tenant->getCode(), 'name' => $tenant->getName(), 'plan' => $tenant->getPlan(), 'limits' => $this->policy->effective($tenant), 'overrides' => $overrides];
        }

        return new JsonResponse(['tenants' => $rows]);
    }

    #[Route('/policy', name: 'pim_platform_api_limits_policy', methods: ['POST'])]
    #[RequiresPermission(module: 'platform.tenants', action: 'manage')]
    public function update(Request $request): JsonResponse
    {
        $this->requireRegistry();
        $body = $request->toArray();
        $code = $body['tenant_code'] ?? null;
        $tenant = \is_string($code) ? $this->tenants->findTenant($code) : null;
        if (null === $tenant) {
            throw new NotFoundHttpException('Tenant not found.');
        }
        $settings = ['plan' => $tenant->getPlan()];
        foreach (['tenant', 'user', 'machine', 'expensive'] as $field) {
            $value = $body[$field] ?? null;
            if (null !== $value && (!\is_int($value) || $value < 1 || $value > 300000)) {
                throw new BadRequestHttpException('Hourly allowances must be integers between 1 and 300000, or null to inherit.');
            }
            $settings[$field] = $value ?? 0;
        }
        $this->registry->writeSettings($tenant->getCode(), $settings);

        return new JsonResponse(['limits' => $this->policy->effective($tenant)]);
    }

    private function requireRegistry(): void
    {
        if ('prod' === $this->environment && !$this->registry->shared()) {
            throw new ServiceUnavailableHttpException(null, 'Shared API limit registry has not been configured.');
        }
    }
}
