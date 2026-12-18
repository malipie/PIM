<?php

declare(strict_types=1);

namespace App\DataFixtures\Demo;

use App\Asset\Contracts\AssetIngestorInterface;
use App\Asset\Domain\Repository\AssetRepositoryInterface;
use App\Catalog\Application\ObjectRelationService;
use App\Catalog\Contracts\Service\ProductAssetLinker;
use App\Catalog\Domain\Entity\Attribute;
use App\Catalog\Domain\Entity\CatalogObject;
use App\Catalog\Domain\Entity\ObjectCategory;
use App\Catalog\Domain\Entity\ObjectValue;
use App\Catalog\Domain\ObjectKind;
use App\Catalog\Domain\Provenance;
use App\Catalog\Domain\Repository\AttributeRepositoryInterface;
use App\Catalog\Domain\Repository\CatalogObjectRepositoryInterface;
use App\Catalog\Domain\Repository\ObjectCategoryRepositoryInterface;
use App\Catalog\Domain\Repository\ObjectTypeRepositoryInterface;
use App\Catalog\Domain\Repository\ObjectValueRepositoryInterface;
use App\Shared\Domain\Tenant;
use App\Shared\Infrastructure\Tenant\TenantScopeBinder;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Symfony\Component\Uid\Uuid;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_UNICODE;

final readonly class PurlesCatalogSeeder
{
    private const string IMPORT = 'purles-demo';
    private const string RELATION = 'bundle_components';

    public function __construct(
        private EntityManagerInterface $em,
        private TenantScopeBinder $binder,
        private CatalogObjectRepositoryInterface $objects,
        private AttributeRepositoryInterface $attributes,
        private ObjectTypeRepositoryInterface $types,
        private ObjectValueRepositoryInterface $values,
        private ObjectCategoryRepositoryInterface $categoryLinks,
        private AssetIngestorInterface $ingestor,
        private AssetRepositoryInterface $assets,
        private ProductAssetLinker $gallery,
        private ObjectRelationService $relations,
    ) {
    }

    /**
     * Load the pilot or full catalog. Product data, galleries, categories and
     * relations commit together. Content-addressed binaries can be reused after
     * a stopped run even when the product transaction was never committed.
     *
     * @param list<string> $ids
     *
     * @return array<string, mixed>
     */
    public function load(Tenant $tenant, PurlesPackage $package, array $ids, bool $dryRun): array
    {
        $summary = [
            'productsCreated' => 0,
            'productsReused' => 0,
            'valuesWritten' => 0,
            'assetsCreated' => 0,
            'assetsReused' => 0,
            'categoryLinksCreated' => 0,
            'galleryLinksCreated' => 0,
            'relationEdgesWritten' => 0,
            'conflicts' => [],
            'ids' => [],
        ];
        $existing = $this->existing($tenant, $ids);
        foreach ($existing as $id => $product) {
            $owned = false;
            foreach ($this->values->findByObject($product) as $value) {
                if (self::IMPORT === ($value->getProvenanceMeta()['import'] ?? null)) {
                    $owned = true;
                    break;
                }
            }
            if (!$owned) {
                $summary['conflicts'][] = $id.' jest już używany przez kartę spoza tego importu.';
            }
        }
        if ([] !== $summary['conflicts']) {
            return $summary;
        }

        if ($dryRun) {
            return [
                'productsToCreate' => \count($ids) - \count($existing),
                'productsToCompare' => \count($existing),
                'assetReferences' => array_sum(array_map(static fn (string $id): int => \count($package->media[$id]), $ids)),
            ];
        }

        $media = [];
        foreach ($ids as $id) {
            foreach ($package->media[$id] as $entry) {
                if (hash_file('sha256', $entry['localPath']) !== $entry['sha256']) {
                    throw new RuntimeException(\sprintf('Plik %s zmieniono po walidacji.', $entry['path']));
                }
                $result = $this->ingestor->ingest($entry['localPath'], basename($entry['path']), 'purles');
                $media[$id][] = $result->assetId;
                ++$summary[$result->reused ? 'assetsReused' : 'assetsCreated'];
                if (!$this->em->contains($tenant)) {
                    $tenant = $this->em->find(Tenant::class, $tenant->getId())
                        ?? throw new RuntimeException('Po przetworzeniu zdjęcia nie odnaleziono tenanta.');
                }
                $this->binder->bind($tenant);
            }
        }

        return $this->em->wrapInTransaction(function () use ($tenant, $package, $ids, $media, $summary): array {
            $attributes = $this->attributesFor($tenant, $package);
            $type = $this->types->findBuiltInByKind(ObjectKind::Product, $tenant)
                ?? throw new RuntimeException('Brakuje wbudowanego typu produktu.');
            $existing = $this->existing($tenant, $ids);
            $products = $existing;

            foreach ($ids as $id) {
                $isNew = !isset($existing[$id]);
                if ($isNew) {
                    $products[$id] = new CatalogObject($type, $id);
                    $this->em->persist($products[$id]);
                }
                ++$summary[$isNew ? 'productsCreated' : 'productsReused'];
                $product = $products[$id];
                $summary['ids'][$id] = $product->getId()->toRfc4122();

                $categories = $this->expectedCategories($tenant, $package, $id);
                if ($isNew) {
                    foreach ($categories as $position => $category) {
                        $this->em->persist(new ObjectCategory($product, $category, 0 === $position, $position));
                        ++$summary['categoryLinksCreated'];
                    }
                } elseif ($this->categoryCodes($product) !== $this->expectedCategoryCodes($categories)) {
                    $summary['conflicts'][] = $id.'.categories: zachowano istniejące przypisania.';
                }

                $current = $this->globalValues($product, $isNew);
                foreach ($attributes as $code => $attribute) {
                    if (self::RELATION === $code) {
                        continue;
                    }
                    $expected = $this->payload($package, $id, $code, $media[$id][0]);
                    if ($this->writeValue($product, $attribute, $current[$code] ?? null, $expected, $package->provenance[$id][$code] ?? [], $isNew, $summary['conflicts'])) {
                        ++$summary['valuesWritten'];
                    }
                }
            }
            $this->em->flush();

            foreach ($products as $id => $product) {
                $isNew = !isset($existing[$id]);
                if ($isNew) {
                    $this->gallery->linkAssetsToProduct($product->getId(), $media[$id]);
                    $summary['galleryLinksCreated'] += \count($media[$id]);
                } elseif (self::uuidStrings($media[$id]) !== self::uuidStrings($this->gallery->findAssetIdsForProduct($product->getId()))) {
                    $summary['conflicts'][] = $id.'.gallery: zachowano istniejące zdjęcia i kolejność.';
                }

                $targets = $package->relations[$id] ?? [];
                $actual = array_map(static fn ($row): string => $row->getTarget()->getCode(), $this->relations->listForSource($product, $attributes[self::RELATION]));
                if ($actual === $targets) {
                    continue;
                }
                if (!$isNew) {
                    $summary['conflicts'][] = $id.'.'.self::RELATION.': zachowano istniejące relacje.';
                    continue;
                }
                $edges = [];
                foreach ($targets as $target) {
                    $edges[] = ['id' => ($products[$target] ?? throw new RuntimeException(\sprintf('Brakuje karty składnika %s.', $target)))->getId()];
                }
                $this->relations->replaceForSourceAndAttribute($product, $attributes[self::RELATION], $edges);
                $summary['relationEdgesWritten'] += \count($edges);
            }

            return $summary;
        });
    }

    /** Restore import trace only after the pilot UI has put the original serum name back. */
    public function restorePilotNameTrace(Tenant $tenant, PurlesPackage $package, bool $dryRun): bool
    {
        $serumId = 'purles-96089';
        $product = $this->objects->findByCode($serumId, ObjectKind::Product, $tenant)
            ?? throw new RuntimeException('Brakuje serum pilotażowego.');
        $current = $this->globalValues($product, false);
        $name = $current['name'] ?? null;
        $expected = $this->payload($package, $serumId, 'name', null);
        $hash = self::fingerprint($expected);
        if (
            null === $name || null === $hash
            || self::IMPORT !== (($current['store_id'] ?? null)?->getProvenanceMeta()['import'] ?? null)
            || $hash !== self::fingerprint($name->getValue())
        ) {
            throw new RuntimeException('Przywróć dokładną nazwę źródłową serum z pakietu przed odtworzeniem śladu.');
        }
        if ($dryRun || Provenance::Import === $name->getProvenance()) {
            return false;
        }
        $name->changeProvenance(Provenance::Import);
        $name->updateProvenanceMeta([...$package->provenance[$serumId]['name'], 'import' => self::IMPORT, 'valueHash' => $hash]);
        $this->em->flush();

        return true;
    }

    /**
     * Read persisted values and links, including empty and false values.
     *
     * @return array<string, mixed>
     */
    public function verify(Tenant $tenant, PurlesPackage $package): array
    {
        $attributes = $this->attributesFor($tenant, $package);
        $products = $this->existing($tenant, array_keys($package->products));
        $differences = [];
        /** @var array<string, array{expected: int, actual: int, example: ?array{id: string, value: array<mixed>}}> $report */
        $report = [];
        $assetIds = [];
        $thumbnails = [];
        $edges = 0;
        $reverse = [];
        foreach ($package->relations as $source => $targets) {
            foreach ($targets as $target) {
                $reverse[$target][] = $source;
            }
        }

        foreach ($package->attributes as $code => $definition) {
            $report[$code] = ['expected' => $definition['filled'], 'actual' => 0, 'example' => null];
        }

        foreach ($package->products as $id => $_row) {
            $product = $products[$id] ?? null;
            if (null === $product) {
                $differences[] = 'Brak produktu '.$id;
                continue;
            }

            $categoryCodes = $this->expectedCategoryCodes($this->expectedCategories($tenant, $package, $id));
            if ($this->categoryCodes($product) !== $categoryCodes) {
                $differences[] = $id.'.categories';
            }
            $galleryIds = $this->gallery->findAssetIdsForProduct($product->getId());
            $actualHashes = [];
            foreach ($galleryIds as $assetId) {
                $asset = $this->assets->findById($assetId);
                $actualHashes[] = $asset?->getContentHash();
                if (null !== $asset) {
                    $assetIds[$assetId->toRfc4122()] = true;
                    $thumbnails[$assetId->toRfc4122()] = $asset->getThumbnailsStatus()->value;
                }
            }
            if (array_column($package->media[$id], 'sha256') !== $actualHashes) {
                $differences[] = $id.'.gallery';
            }

            $values = $this->globalValues($product, false);
            foreach ($attributes as $code => $attribute) {
                if (self::RELATION === $code) {
                    $targets = array_map(static fn ($row): string => $row->getTarget()->getCode(), $this->relations->listForSource($product, $attribute));
                    $actual = [] !== $targets ? $targets : null;
                    $expected = $package->relations[$id] ?? [];
                    $expected = [] !== $expected ? $expected : null;
                    $edges += \count($targets);
                } else {
                    $value = $values[$code] ?? null;
                    $actual = $value?->getValue();
                    $expected = $this->payload($package, $id, $code, $galleryIds[0] ?? null);
                    if (null !== $value && null !== $expected) {
                        $metadata = $value->getProvenanceMeta();
                        $trace = $package->provenance[$id][$code] ?? [];
                        if (
                            Provenance::Import !== $value->getProvenance()
                            || self::normalizeArray(array_intersect_key($metadata, $trace)) !== self::normalizeArray($trace)
                        ) {
                            $differences[] = $id.'.'.$code.' pochodzenie';
                        }
                    }
                }
                if (null !== $actual) {
                    ++$report[$code]['actual'];
                    $report[$code]['example'] ??= ['id' => $id, 'value' => $actual];
                }
                if (self::fingerprint($actual) !== self::fingerprint($expected)) {
                    $differences[] = $id.'.'.$code;
                }
            }

            $incoming = [];
            foreach ($this->relations->findByTarget($product) as $relation) {
                if (self::RELATION === $relation->getAttribute()->getCode()) {
                    $incoming[] = $relation->getSource()->getCode();
                }
            }
            $expectedIncoming = $reverse[$id] ?? [];
            sort($incoming);
            sort($expectedIncoming);
            if ($incoming !== $expectedIncoming) {
                $differences[] = $id.'.reverseRelations';
            }
        }

        foreach ($report as $code => $result) {
            if ($package->attributes[$code]['filled'] !== $result['actual']) {
                $differences[] = $code.': liczba kart';
            }
        }
        $unexpected = [];
        foreach ($this->objects->findByKind(ObjectKind::Product, $tenant) as $product) {
            if (!isset($package->products[$product->getCode()])) {
                $unexpected[] = $product->getCode();
            }
        }
        if ([] !== $unexpected) {
            $differences[] = 'Dodatkowe produkty: '.implode(', ', $unexpected);
        }

        return [
            'products' => \count($products),
            'assets' => \count($assetIds),
            'thumbnails' => array_count_values($thumbnails),
            'relationEdges' => $edges,
            'attributes' => $report,
            'ids' => array_map(static fn (CatalogObject $row): string => $row->getId()->toRfc4122(), $products),
            'differences' => $differences,
        ];
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, CatalogObject>
     */
    private function existing(Tenant $tenant, array $ids): array
    {
        $products = [];
        foreach ($ids as $id) {
            $object = $this->objects->findByCode($id, ObjectKind::Product, $tenant);
            if (null !== $object) {
                $products[$id] = $object;
            }
        }

        return $products;
    }

    /** @return array<string, Attribute> */
    private function attributesFor(Tenant $tenant, PurlesPackage $package): array
    {
        $attributes = [];
        foreach (array_keys($package->attributes) as $code) {
            $attributes[$code] = $this->attributes->findByCode($code, $tenant)
                ?? throw new RuntimeException(\sprintf('Brakuje atrybutu modelu %s.', $code));
        }

        return $attributes;
    }

    /** @return list<CatalogObject> */
    private function expectedCategories(Tenant $tenant, PurlesPackage $package, string $id): array
    {
        $categories = [];
        foreach ($package->categories[$id] as $path) {
            $code = PurlesModelSeeder::categoryCode($path);
            $categories[] = $this->objects->findByCode($code, ObjectKind::Category, $tenant)
                ?? throw new RuntimeException(\sprintf('Brakuje kategorii modelu %s.', $code));
        }

        return $categories;
    }

    /** @return list<array{string, bool}> */
    private function categoryCodes(CatalogObject $product): array
    {
        return array_map(static fn (ObjectCategory $link): array => [$link->getCategory()->getCode(), $link->isPrimary()], $this->categoryLinks->findByProduct($product));
    }

    /**
     * @param list<CatalogObject> $categories
     *
     * @return list<array{string, bool}>
     */
    private function expectedCategoryCodes(array $categories): array
    {
        $codes = [];
        foreach ($categories as $position => $category) {
            $codes[] = [$category->getCode(), 0 === $position];
        }

        return $codes;
    }

    /** @return array<string, ObjectValue> */
    private function globalValues(CatalogObject $product, bool $isNew): array
    {
        $current = [];
        foreach ($isNew ? [] : $this->values->findByObject($product) as $value) {
            if (null === $value->getChannelId() && null === $value->getLocale()) {
                $current[$value->getAttribute()->getCode()] = $value;
            }
        }

        return $current;
    }

    /** @return array<string, mixed>|null */
    private function payload(PurlesPackage $package, string $id, string $code, ?Uuid $mainImage): ?array
    {
        $source = $package->values[$id][$code] ?? null;
        if (null === $source) {
            return null;
        }

        $type = $package->attributes[$code]['type'];
        if ('price' === $type) {
            if (!\is_array($source) || !isset($source['amount'], $source['currency'])) {
                throw new RuntimeException(\sprintf('Niepoprawna cena karty %s.', $id));
            }

            return ['amount' => (float) $source['amount'], 'currency' => $source['currency']];
        }

        return match ($type) {
            'select' => ['option_code' => $source],
            'multiselect' => ['option_codes' => $source],
            'asset' => null === $mainImage ? null : ['asset_id' => $mainImage->toRfc4122()],
            default => ['value' => $source],
        };
    }

    /**
     * @param array<string, mixed>|null $expected
     * @param array<string, mixed>      $provenance
     * @param list<string>              $conflicts
     */
    private function writeValue(CatalogObject $product, Attribute $attribute, ?ObjectValue $current, ?array $expected, array $provenance, bool $isNew, array &$conflicts): bool
    {
        $actual = self::fingerprint($current?->getValue());
        $desired = self::fingerprint($expected);
        if ($actual === $desired) {
            return false;
        }

        $prior = $current?->getProvenanceMeta();
        if (
            null === $expected
            || (!$isNew && (
                Provenance::Import !== $current?->getProvenance()
                || self::IMPORT !== ($prior['import'] ?? null)
                || $actual !== ($prior['valueHash'] ?? null)
            ))
        ) {
            $conflicts[] = $product->getCode().'.'.$attribute->getCode().': zachowano istniejącą wartość.';

            return false;
        }

        if (null === $current) {
            $current = new ObjectValue($product, $attribute, $expected, Provenance::Import);
            $this->em->persist($current);
        } else {
            $current->updateValue($expected);
        }
        $current->updateProvenanceMeta([...$provenance, 'import' => self::IMPORT, 'valueHash' => $desired]);

        return true;
    }

    /** @param array<mixed>|null $value */
    private static function fingerprint(?array $value): ?string
    {
        if (null === $value) {
            return null;
        }

        return hash('sha256', json_encode(self::normalizeArray($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * JSONB may return associative keys in a different order. Preserve list order.
     *
     * @param array<mixed> $value
     *
     * @return array<mixed>
     */
    private static function normalizeArray(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map(static fn (mixed $entry): mixed => \is_array($entry) ? self::normalizeArray($entry) : $entry, $value);
    }

    /**
     * @param array<int, Uuid> $ids
     *
     * @return list<string>
     */
    private static function uuidStrings(array $ids): array
    {
        return array_values(array_map(static fn (Uuid $id): string => $id->toRfc4122(), $ids));
    }
}
