<?php

declare(strict_types=1);

namespace App\Agent\Presentation\Controller;

use App\Agent\Application\Cost\CloudAiFunding;
use App\Agent\Infrastructure\Billing\CloudGlobalBudget;
use App\Identity\Contracts\Attribute\RequiresPermission;
use App\Shared\Application\TenantContext;
use App\Shared\Application\UserIdentityAware;
use App\Shared\Domain\Tenant;
use InvalidArgumentException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

#[Route('/api/agent/token-packages')]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final readonly class AgentPackageController
{
    public function __construct(private TenantContext $tenantContext, private Security $security, private CloudAiFunding $cloud, private CloudGlobalBudget $global)
    {
    }

    #[Route('/request', name: 'pim_agent_package_request', methods: ['POST'])]
    #[RequiresPermission(module: 'settings', action: 'tenant.manage')]
    public function request(Request $request): JsonResponse
    {
        $tenant = $this->tenant();
        if (!$this->cloud->available($tenant)) {
            throw new AccessDeniedHttpException('Cloud AI funding is unavailable.');
        }
        $body = $request->toArray();
        $id = $body['id'] ?? null;
        $tokens = $body['tokens'] ?? null;
        if (!\is_string($id) || !Uuid::isValid($id) || !\is_int($tokens)) {
            throw new BadRequestHttpException('A request UUID and package size are required.');
        }
        try {
            $this->global->requestPackage($tenant->getCode(), Uuid::fromString($id)->toRfc4122(), $tokens, $this->actor());
        } catch (InvalidArgumentException $exception) {
            throw new BadRequestHttpException($exception->getMessage());
        }

        return new JsonResponse(['updated' => true]);
    }

    #[Route('/{id}/cancel', name: 'pim_agent_package_cancel', methods: ['POST'])]
    #[RequiresPermission(module: 'settings', action: 'tenant.manage')]
    public function cancel(string $id): JsonResponse
    {
        if (!Uuid::isValid($id)) {
            throw new BadRequestHttpException('A request UUID is required.');
        }
        try {
            $this->global->cancelPackage($this->tenant()->getCode(), Uuid::fromString($id)->toRfc4122(), $this->actor());
        } catch (InvalidArgumentException $exception) {
            throw new BadRequestHttpException($exception->getMessage());
        }

        return new JsonResponse(['updated' => true]);
    }

    private function tenant(): Tenant
    {
        $tenant = $this->tenantContext->get();
        if (!$tenant instanceof Tenant || !$this->cloud->selected($tenant)) {
            throw new AccessDeniedHttpException('Cloud AI packages are available for Cloud-funded tenants.');
        }

        return $tenant;
    }

    private function actor(): string
    {
        $user = $this->security->getUser();
        if (!$user instanceof UserIdentityAware) {
            throw new AccessDeniedHttpException('A user principal is required.');
        }

        return $user->getId()->toRfc4122();
    }
}
