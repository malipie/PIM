<?php

declare(strict_types=1);

namespace App\Tests\Unit\Asset;

use App\Asset\Application\AssetPublicUrlResolver;
use App\Asset\Domain\Entity\Asset;
use App\Asset\Domain\Repository\AssetRepositoryInterface;
use App\Shared\Domain\Tenant;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class AssetPublicUrlResolverTest extends TestCase
{
    #[Test]
    public function resolvesStorageAndCatalogIdsWithOneBatchLookup(): void
    {
        $tenant = new Tenant('media', 'Media');
        $photo = new Asset('photo', 'photo.jpg', 'image/jpeg', 200, 'photo.jpg');
        $photo->assignTenant($tenant);
        $objectId = Uuid::v7();
        $photo->linkToObject($objectId);
        $id = $photo->getId()->toRfc4122();
        $object = $objectId->toRfc4122();
        $missing = Uuid::v7()->toRfc4122();
        $repo = $this->createMock(AssetRepositoryInterface::class);
        $repo->expects(self::once())->method('findPublishedByIds')
            ->with([$id, $object, $missing], $tenant)->willReturn([$photo]);
        $resolver = new AssetPublicUrlResolver($repo, 'https://pim.example/');
        $url = 'https://pim.example/api/assets/public/'.$tenant->getId()->toRfc4122().'/'.$photo->getPublicToken();

        self::assertSame([
            $id => $url,
            $object => $url,
            strtoupper($id) => $url,
        ], $resolver->resolve([$id, strtoupper($id), $object, $id, $missing, 'invalid'], $tenant));
    }

    #[Test]
    public function documentRequiresExplicitPublicationAndRetainsItsToken(): void
    {
        $tenant = new Tenant('media', 'Media');
        $pdf = new Asset('manual', 'manual.pdf', 'application/pdf', 200, 'manual.pdf');
        $pdf->assignTenant($tenant);
        $repo = $this->createMock(AssetRepositoryInterface::class);
        $repo->expects(self::never())->method('findPublishedByIds');
        $resolver = new AssetPublicUrlResolver($repo, 'https://pim.example');

        self::assertSame([], $resolver->resolve(['invalid'], $tenant));
        self::assertNull($resolver->forAsset($pdf));
        $pdf->setPublicEnabled(true);
        $url = $resolver->forAsset($pdf);
        self::assertNotNull($url);
        $pdf->setPublicEnabled(false);
        self::assertNull($resolver->forAsset($pdf));
        $pdf->rename('new-manual');
        $pdf->setPublicEnabled(true);
        self::assertSame($url, $resolver->forAsset($pdf));
    }
}
