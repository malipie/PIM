<?php

declare(strict_types=1);

namespace App\Tests\Api\Asset;

use App\Asset\Application\AssetUploader;
use App\Asset\Domain\Entity\Asset;
use App\Catalog\Contracts\AttributeType;
use App\Catalog\Domain\Entity\Attribute;
use App\Catalog\Domain\Entity\CatalogObject;
use App\Catalog\Domain\Entity\ObjectTypeAttribute;
use App\Catalog\Domain\Entity\ObjectValue;
use App\Catalog\Domain\ObjectKind;
use App\Catalog\Domain\Repository\ObjectTypeRepositoryInterface;
use App\Export\Application\Sync\SyncExportRunner;
use App\Export\Domain\Entity\ExportSession;
use App\Export\Domain\Enum\ExportFormat;
use App\Export\Domain\Enum\ExportSource;
use App\Export\Domain\Enum\ExportTargetScope;
use App\Shared\Application\TenantContext;
use App\Shared\Domain\Tenant;
use App\Tests\Api\Catalog\CatalogApiTestCase;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Uid\Uuid;

use const PHP_URL_PATH;

final class PublicAssetApiTest extends CatalogApiTestCase
{
    #[Test]
    public function publicUrlSurvivesReadsRenameAndRepublishing(): void
    {
        $tenant = $this->tenant();
        $asset = $this->upload($tenant, 10);
        $id = $asset->getId()->toRfc4122();
        $objectId = $asset->getObjectId()?->toRfc4122();
        self::assertNotNull($objectId);

        $admin = $this->authenticatedClient();
        $url = $admin->request('GET', '/api/assets/'.$id.'/public-url')->toArray()['publicUrl'];
        self::assertIsString($url);
        self::assertStringStartsWith('https://', $url);
        self::assertMatchesRegularExpression('#/api/assets/public/[^/]+/[0-9a-f]{64}$#', $url);
        self::assertSame($url, $admin->request('GET', '/api/assets/'.$objectId.'/public-url')->toArray()['publicUrl']);
        $listed = $admin->request('GET', '/api/assets/'.$objectId)->toArray();
        self::assertIsArray($listed['attributesIndexed']);
        self::assertSame($url, $listed['attributesIndexed']['publicUrl']);
        $path = (string) parse_url($url, PHP_URL_PATH);

        $foreign = new Tenant('foreign-media', 'Foreign media');
        $this->em()->persist($foreign);
        $this->em()->flush();
        $foreignId = $foreign->getId()->toRfc4122();

        $anon = static::createClient();
        $response = $anon->request('GET', $path);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('image/png', $response->getHeaders()['content-type'][0]);
        self::assertSame("\x89PNG\r\n\x1a\n", substr($response->getContent(), 0, 8));
        $etag = $response->getHeaders()['etag'][0];
        self::assertSame(304, $anon->request('GET', $path, ['headers' => ['If-None-Match' => $etag]])->getStatusCode());
        self::assertSame(200, $anon->request('HEAD', $path)->getStatusCode());
        self::assertSame(404, $anon->request('GET', str_replace($tenant->getId()->toRfc4122(), $foreignId, $path))->getStatusCode());
        self::assertSame(404, $anon->request('GET', substr($path, 0, -64).str_repeat('0', 64))->getStatusCode());

        self::assertSame(200, $admin->request('PATCH', '/api/assets/'.$id, ['json' => ['publicEnabled' => false]])->getStatusCode());
        self::assertSame(404, $anon->request('GET', $path, ['headers' => ['If-None-Match' => $etag]])->getStatusCode());
        $republished = $admin->request('PATCH', '/api/assets/'.$id, ['json' => ['publicEnabled' => true, 'code' => 'renamed_public_photo']]);
        self::assertSame(200, $republished->getStatusCode());
        self::assertSame($url, $republished->toArray()['publicUrl']);
        $renamed = $admin->request('GET', '/api/assets/'.$objectId)->toArray();
        self::assertSame('renamed_public_photo', $renamed['code']);
        self::assertIsArray($renamed['attributesIndexed']);
        self::assertSame($url, $renamed['attributesIndexed']['publicUrl']);
        self::assertSame(200, $anon->request('GET', $path)->getStatusCode());
        self::assertSame(204, $admin->request('DELETE', '/api/assets/'.$id)->getStatusCode());
        self::assertSame(404, $anon->request('GET', $path)->getStatusCode());
    }

    #[Test]
    public function xmlAndFeedUseStableUrlsForGalleryWhileCsvRetainsIdsByDefault(): void
    {
        $tenant = $this->tenant();
        $first = $this->upload($tenant, 40);
        $second = $this->upload($this->tenant(), 50);
        $tenant = $this->tenant();
        $firstId = $first->getId()->toRfc4122();
        $secondId = $second->getId()->toRfc4122();
        $type = self::getContainer()->get(ObjectTypeRepositoryInterface::class)->findBuiltInByKind(ObjectKind::Product, $tenant);
        self::assertNotNull($type);
        $attribute = new Attribute('med_gallery', ['pl' => 'Galeria'], AttributeType::Asset);
        $product = new CatalogObject($type, 'MED-GALLERY');
        $em = $this->em();
        $em->persist($attribute);
        $em->persist($product);
        $em->persist(new ObjectTypeAttribute($type, $attribute));
        $em->persist(new ObjectValue($product, $attribute, ['asset_id' => [$firstId, $secondId]]));
        $em->flush();
        $typeId = $type->getId()->toRfc4122();

        $admin = $this->authenticatedClient();
        $url1 = $admin->request('GET', '/api/assets/'.$firstId.'/public-url')->toArray()['publicUrl'];
        $url2 = $admin->request('GET', '/api/assets/'.$secondId.'/public-url')->toArray()['publicUrl'];
        self::assertIsString($url1);
        self::assertIsString($url2);
        for ($i = 0; $i < 2; ++$i) {
            self::assertStringContainsString($url1.'|'.$url2, $this->runExport(ExportFormat::Xml));
        }
        self::assertStringContainsString($firstId.'|'.$secondId, $this->runExport(ExportFormat::Csv));
        self::assertStringContainsString($url1.'|'.$url2, $this->runExport(ExportFormat::Csv, assetUrls: true));

        $created = $admin->request('POST', '/api/feeds', ['json' => [
            'template_kind' => 'custom', 'code' => 'med_gallery_feed', 'name' => 'Media gallery feed',
            'object_type_id' => $typeId,
            'descriptor' => ['root' => ['element' => 'products'], 'item' => ['element' => 'product', 'slots' => [
                ['slot' => 'sku', 'node' => 'element', 'required' => true, 'fmt' => 'text'],
                ['slot' => 'images', 'node' => 'repeatable', 'element' => 'image', 'fmt' => 'url'],
            ]]],
            'field_mappings' => [
                ['slot' => 'sku', 'source' => ['kind' => 'attribute', 'ref' => 'sku']],
                ['slot' => 'images', 'source' => ['kind' => 'attribute', 'ref' => 'med_gallery']],
            ],
            'locale' => 'pl',
        ]]);
        self::assertSame(201, $created->getStatusCode(), $created->getContent(false));
        $feedId = $created->toArray()['id'];
        self::assertIsString($feedId);
        $feedUrl = $admin->request('POST', '/api/feeds/'.$feedId.'/token')->toArray()['url'];
        self::assertIsString($feedUrl);
        $anon = static::createClient();
        for ($i = 0; $i < 2; ++$i) {
            self::assertSame(202, $admin->request('POST', '/api/feeds/'.$feedId.'/regenerate')->getStatusCode());
            $xml = $anon->request('GET', $feedUrl)->getContent();
            self::assertStringContainsString('<image>'.$url1.'</image>', $xml);
            self::assertStringContainsString('<image>'.$url2.'</image>', $xml);
        }
    }

    private function runExport(ExportFormat $format, bool $assetUrls = false): string
    {
        $tenant = $this->tenant();
        $session = new ExportSession(
            userId: Uuid::v7(),
            source: ExportSource::CentralTab,
            format: $format,
            targetScope: ExportTargetScope::All,
            selectedColumns: ['sku', 'med_gallery'],
            assetUrls: $assetUrls,
        );
        $session->assignTenant($tenant);
        $path = tempnam(sys_get_temp_dir(), 'pim-med-export-');
        self::assertIsString($path);
        try {
            self::getContainer()->get(SyncExportRunner::class)->runToFile($session, $path);

            return (string) file_get_contents($path);
        } finally {
            unlink($path);
        }
    }

    private function tenant(): Tenant
    {
        $tenant = $this->em()->getRepository(Tenant::class)->findOneBy(['code' => self::TENANT_CODE]);
        self::assertInstanceOf(Tenant::class, $tenant);
        self::getContainer()->get(TenantContext::class)->set($tenant);

        return $tenant;
    }

    /** @param int<0, 255> $color */
    private function upload(Tenant $tenant, int $color): Asset
    {
        self::getContainer()->get(TenantContext::class)->set($tenant);
        $temp = tempnam(sys_get_temp_dir(), 'pim-med-');
        self::assertIsString($temp);
        $image = imagecreatetruecolor(2, 2);
        self::assertNotFalse($image);
        $fill = imagecolorallocate($image, $color, 60, 90);
        self::assertIsInt($fill);
        imagefill($image, 0, 0, $fill);
        imagepng($image, $temp);
        try {
            return self::getContainer()->get(AssetUploader::class)->upload(new File($temp), 'med-'.$color);
        } finally {
            unlink($temp);
        }
    }
}
