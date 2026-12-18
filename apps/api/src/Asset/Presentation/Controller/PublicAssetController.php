<?php

declare(strict_types=1);

namespace App\Asset\Presentation\Controller;

use App\Asset\Application\MimeTypeWhitelist;
use App\Asset\Domain\Repository\AssetRepositoryInterface;
use App\Identity\Contracts\Attribute\NoPermissionRequired;
use App\Shared\Domain\Repository\TenantRepositoryInterface;
use App\Shared\Domain\Tenant;
use App\Shared\Infrastructure\Tenant\TenantScopeBinder;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

final readonly class PublicAssetController
{
    public function __construct(
        private AssetRepositoryInterface $assets,
        private FilesystemOperator $assetsStorage,
        private TenantRepositoryInterface $tenants,
        private TenantScopeBinder $tenantScope,
        private RateLimiterFactoryInterface $publicAssetLimiter,
    ) {
    }

    #[Route(path: '/api/assets/public/{tenantId}/{token}', name: 'pim_assets_public_file', defaults: ['_pim_openapi_public_asset' => true], requirements: ['tenantId' => '[0-9a-fA-F-]{36}', 'token' => '[0-9a-f]{64}'], methods: ['GET', 'HEAD'])]
    #[NoPermissionRequired(reason: 'A persistent, independent random public asset token authorizes read-only delivery of the published original file, scoped to its tenant.')]
    public function __invoke(string $tenantId, string $token, Request $request): Response
    {
        $limit = $this->publicAssetLimiter->create($request->getClientIp() ?? 'unknown')->consume();
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Public asset rate limit exceeded.');
        }
        if (!Uuid::isValid($tenantId)) {
            throw new NotFoundHttpException();
        }

        $tenant = $this->tenants->findById(Uuid::fromString($tenantId));
        if (!$tenant instanceof Tenant) {
            throw new NotFoundHttpException();
        }

        // The capability is independent of the current user's session. RLS
        // and the explicit tenant predicate both constrain the token lookup.
        $this->tenantScope->bind($tenant);
        $asset = $this->assets->findPublishedByToken($token, $tenant);
        if (null === $asset || !MimeTypeWhitelist::isAccepted($asset->getMimeType())) {
            throw new NotFoundHttpException();
        }

        $headers = [
            'Content-Type' => $asset->getMimeType(),
            'Content-Length' => (string) $asset->getSize(),
            'Cache-Control' => 'public, max-age=0, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
            'Cross-Origin-Resource-Policy' => 'cross-origin',
            'Content-Security-Policy' => "sandbox; default-src 'none'; img-src data:",
        ];
        $hash = $asset->getContentHash() ?? hash('sha256', $asset->getId()->toRfc4122().':'.$asset->getSize());
        $headers['ETag'] = '"'.$hash.'"';

        $path = $asset->getStoragePath();
        try {
            if ($request->isMethod('HEAD') || [] !== $request->getETags()) {
                if (!$this->assetsStorage->fileExists($path)) {
                    throw new NotFoundHttpException();
                }
                $response = new Response(headers: $headers);
                if ($response->isNotModified($request) || $request->isMethod('HEAD')) {
                    return $response;
                }
            }
            $stream = $this->assetsStorage->readStream($path);
        } catch (FilesystemException $e) {
            throw new NotFoundHttpException(previous: $e);
        }

        return new StreamedResponse(static function () use ($stream): void {
            if (\is_resource($stream)) {
                fpassthru($stream);
                fclose($stream);
            }
        }, headers: $headers);
    }
}
