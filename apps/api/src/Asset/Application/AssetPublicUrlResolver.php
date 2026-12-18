<?php

declare(strict_types=1);

namespace App\Asset\Application;

use App\Asset\Contracts\Service\AssetPublicUrls;
use App\Asset\Domain\Entity\Asset;
use App\Asset\Domain\Repository\AssetRepositoryInterface;
use App\Shared\Domain\Tenant;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

final readonly class AssetPublicUrlResolver implements AssetPublicUrls
{
    public function __construct(
        private AssetRepositoryInterface $assets,
        #[Autowire(env: 'APP_BASE_URL')]
        private string $baseUrl,
    ) {
    }

    public function forAsset(Asset $asset): ?string
    {
        $tenant = $asset->getTenant();
        if (null === $tenant || !$asset->isPublicEnabled() || !MimeTypeWhitelist::isAccepted($asset->getMimeType())) {
            return null;
        }

        return rtrim($this->baseUrl, '/').'/api/assets/public/'.$tenant->getId()->toRfc4122().'/'.$asset->getPublicToken();
    }

    public function resolve(array $ids, Tenant $tenant): array
    {
        $normalized = [];
        foreach ($ids as $id) {
            if (Uuid::isValid($id)) {
                $normalized[$id] = Uuid::fromString($id)->toRfc4122();
            }
        }
        if ([] === $normalized) {
            return [];
        }

        $urls = [];
        foreach ($this->assets->findPublishedByIds(array_values(array_unique($normalized)), $tenant) as $asset) {
            $url = $this->forAsset($asset);
            if (null === $url) {
                continue;
            }
            $urls[$asset->getId()->toRfc4122()] = $url;
            if (null !== $asset->getObjectId()) {
                $urls[$asset->getObjectId()->toRfc4122()] = $url;
            }
        }

        foreach ($normalized as $original => $canonical) {
            if (isset($urls[$canonical])) {
                $urls[$original] = $urls[$canonical];
            }
        }

        return $urls;
    }
}
