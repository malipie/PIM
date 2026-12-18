<?php

declare(strict_types=1);

namespace App\DataFixtures\Demo;

use App\Catalog\Domain\Entity\Attribute;
use App\Catalog\Domain\Entity\CatalogObject;
use App\Catalog\Domain\Entity\ObjectType;
use App\Catalog\Domain\Entity\ObjectValue;
use App\Catalog\Domain\ObjectKind;
use App\Catalog\Domain\Provenance;
use App\Catalog\Domain\Repository\CatalogObjectRepositoryInterface;
use App\Catalog\Domain\Repository\ObjectValueRepositoryInterface;
use App\Shared\Domain\Tenant;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Symfony\Component\String\Slugger\AsciiSlugger;

final readonly class PurlesCategorySeeder
{
    public function __construct(
        private EntityManagerInterface $em,
        private CatalogObjectRepositoryInterface $objects,
        private ObjectValueRepositoryInterface $values,
    ) {
    }

    /** @param list<string> $path */
    public static function code(array $path): string
    {
        return implode('_', self::segments($path));
    }

    /**
     * @param list<string> $path
     *
     * @return list<string>
     */
    private static function segments(array $path): array
    {
        $slugger = new AsciiSlugger('pl');

        return ['purles', ...array_map(
            static fn (string $label): string => $slugger->slug($label, '_')->lower()->toString(),
            $path,
        )];
    }

    public function apply(
        Tenant $tenant,
        PurlesPackage $package,
        ObjectType $categoryType,
        ObjectType $productType,
        Attribute $name,
        bool $create,
    ): void {
        $categories = [];
        foreach (self::definitions($package) as $code => [$label, $segments, $parentCode]) {
            $parent = null === $parentCode ? null : $categories[$parentCode];
            $path = implode('.', $segments);
            $object = $this->objects->findByCode($code, ObjectKind::Category, $tenant);
            if (null === $object) {
                if (!$create) {
                    throw new RuntimeException('Brakuje kategorii Purlés '.$code.'.');
                }
                $object = new CatalogObject($categoryType, $code);
                $object->scopeCategoryTo($productType);
                $object->assignParent($parent);
                $object->attachToPath($path);
                $object->updateAttributeIndex(['name' => ['value' => $label]]);
                $this->em->persist($object);

                $value = new ObjectValue($object, $name, ['value' => $label], Provenance::Import);
                $value->updateProvenanceMeta(['source' => 'purles-demo', 'classification' => 'catalogue category path']);
                $this->em->persist($value);
            } else {
                $canonicalName = $this->values->findOneByScope($object, $name)?->getValue()['value'] ?? null;
                if ($object->getPath() !== $path
                    || $object->getParent()?->getId()->toRfc4122() !== $parent?->getId()->toRfc4122()
                    || $object->getCategoryTargetObjectType()?->getId()->equals($productType->getId()) !== true
                    || $canonicalName !== $label) {
                    throw new RuntimeException('Konflikt kategorii Purlés '.$code.'.');
                }
            }
            $categories[$code] = $object;
        }
    }

    /** @return array<string, array{string, list<string>, ?string}> */
    private static function definitions(PurlesPackage $package): array
    {
        $definitions = ['purles' => ['Purlés', ['purles'], null]];
        foreach ($package->categories as $paths) {
            foreach ($paths as $path) {
                $prefix = [];
                $parent = 'purles';
                foreach ($path as $label) {
                    $prefix[] = $label;
                    $segments = self::segments($prefix);
                    $code = implode('_', $segments);
                    $definition = [$label, $segments, $parent];
                    if ((isset($definitions[$code]) && $definitions[$code] !== $definition) || \strlen($code) > 64 || '' === end($segments)) {
                        throw new RuntimeException('Kolizja lub nieprawidłowy kod kategorii Purlés '.$code.'.');
                    }
                    $definitions[$code] = $definition;
                    $parent = $code;
                }
            }
        }

        return $definitions;
    }
}
