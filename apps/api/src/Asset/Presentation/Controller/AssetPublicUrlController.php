<?php

declare(strict_types=1);

namespace App\Asset\Presentation\Controller;

use App\Asset\Application\AssetPublicUrlResolver;
use App\Asset\Domain\Repository\AssetRepositoryInterface;
use App\Identity\Contracts\Attribute\RequiresPermission;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Uid\Uuid;

final readonly class AssetPublicUrlController
{
    public function __construct(
        private AssetRepositoryInterface $assets,
        private AssetPublicUrlResolver $publicUrls,
        private AuthorizationCheckerInterface $authorization,
    ) {
    }

    #[Route(path: '/api/assets/{id}/public-url', name: 'pim_assets_public_url', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['GET'], format: 'json')]
    #[RequiresPermission(module: 'asset', action: 'read', anyOf: ['asset.read', 'multimedia.view'])]
    public function __invoke(string $id): JsonResponse
    {
        if (!Uuid::isValid($id)) {
            throw new NotFoundHttpException();
        }
        $uuid = Uuid::fromString($id);
        $asset = $this->assets->findById($uuid) ?? $this->assets->findByObjectId($uuid);
        if (null === $asset) {
            throw new NotFoundHttpException();
        }
        if (!$this->authorization->isGranted('READ', $asset)) {
            throw new AccessDeniedHttpException();
        }

        return new JsonResponse([
            'publicUrl' => $this->publicUrls->forAsset($asset),
            'publicEnabled' => $asset->isPublicEnabled(),
        ]);
    }
}
