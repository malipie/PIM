<?php

declare(strict_types=1);

namespace App\DataFixtures\Demo;

use App\Catalog\Contracts\AttributeType;
use App\Catalog\Domain\Entity\Attribute;
use App\Catalog\Domain\Entity\AttributeGroup;
use App\Catalog\Domain\Entity\AttributeGroupAttribute;
use App\Catalog\Domain\Entity\AttributeOption;
use App\Catalog\Domain\Entity\ObjectRelation;
use App\Catalog\Domain\Entity\ObjectType;
use App\Catalog\Domain\Entity\ObjectTypeAttribute;
use App\Catalog\Domain\Entity\ObjectTypeAttributeGroup;
use App\Catalog\Domain\ObjectKind;
use App\Catalog\Domain\RelationCardinality;
use App\Catalog\Domain\Repository\ObjectTypeRepositoryInterface;
use App\Shared\Application\TenantContext;
use App\Shared\Domain\Tenant;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;

final readonly class PurlesModelSeeder
{
    private const array GROUP_CODES = [
        'Identyfikacja' => 'purles_identification',
        'Opakowanie i ochrona' => 'purles_packaging',
        'Potrzeby skóry' => 'purles_skin_needs',
        'Skład i deklaracje' => 'purles_ingredients',
        'Opis i użycie' => 'purles_content',
        'Oferta i zdjęcia' => 'purles_offer',
        'Zawartość zestawu' => 'purles_bundle',
        'Źródło danych' => 'purles_source',
    ];

    private const array FILTERABLE = [
        'store_id', 'brand_code', 'brand', 'product_kind', 'product_line', 'product_group',
        'unit_volume_ml', 'pack_count', 'sun_protection', 'skin_types', 'benefits',
        'pregnancy_label', 'active_ingredients', 'formula_claims', 'vegan', 'animal_friendly',
        'natural_origin', 'price', 'snapshot_date',
    ];

    private const array LOCALIZABLE = [
        'name', 'pack_label', 'indications', 'contraindications', 'inci_note', 'description',
        'long_description', 'effects', 'usage', 'results', 'bundle_text',
    ];

    private const array LIST_COLUMNS = ['brand_code', 'name', 'product_line', 'pack_label', 'price'];

    private const array UNUSED_RELATIONS = ['cross_sell', 'up_sell', 'related', 'alternative', 'accessory'];

    private const array RELATION_PREVIEW = ['main_image', 'brand_code', 'name'];

    public function __construct(
        private EntityManagerInterface $em,
        private TenantContext $tenantContext,
        private ObjectTypeRepositoryInterface $objectTypes,
        private PurlesCategorySeeder $categories,
    ) {
    }

    public function seed(Tenant $tenant, PurlesPackage $package): void
    {
        $this->assertScope($tenant);
        $this->em->wrapInTransaction(function () use ($tenant, $package): void {
            $this->model($tenant, $package, true);
        });
    }

    public function assertModel(Tenant $tenant, PurlesPackage $package): void
    {
        $this->assertScope($tenant);
        $this->model($tenant, $package, false);
    }

    /** @param list<string> $path */
    public static function categoryCode(array $path): string
    {
        return PurlesCategorySeeder::code($path);
    }

    private function assertScope(Tenant $tenant): void
    {
        if (!\in_array($tenant->getCode(), ['purles', 'purles-demo'], true)
            || true !== $this->tenantContext->get()?->getId()->equals($tenant->getId())) {
            throw new RuntimeException('Model Purlés wymaga powiązanego kontekstu dedykowanego tenanta.');
        }
    }

    private function model(Tenant $tenant, PurlesPackage $package, bool $create): void
    {
        $productType = $this->objectTypes->findBuiltInByKind(ObjectKind::Product, $tenant)
            ?? throw new RuntimeException('Brakuje wbudowanego typu produktu.');
        $categoryType = $this->objectTypes->findBuiltInByKind(ObjectKind::Category, $tenant)
            ?? throw new RuntimeException('Brakuje wbudowanego typu kategorii.');

        $groups = $this->groups($tenant, $productType, $package, $create);
        $attributes = $this->attributes($tenant, $productType, $package, $groups, $create);
        $this->options($tenant, $package, $attributes, $create);

        $required = [];
        foreach ($package->attributes as $definition) {
            if ('Tak' === $definition['required']) {
                $required[] = $definition['code'];
            }
        }
        $completeness = ['required' => $required];
        $rules = $productType->getCompletenessRules();
        if ($rules !== $completeness) {
            self::expect($create && [] === $rules, 'reguły kompletności produktu');
            $productType->updateCompletenessRules($completeness);
        }

        $label = $attributes['name'];
        foreach ([$productType, $categoryType] as $type) {
            if ($type->getLabelAttribute()?->getId()->equals($label->getId()) !== true) {
                self::expect($create && null === $type->getLabelAttribute(), 'etykieta typu '.$type->getCode());
                $type->assignLabelAttribute($label);
            }
        }

        $image = $attributes['main_image'];
        if ($productType->getImageAttribute()?->getId()->equals($image->getId()) !== true) {
            self::expect($create && null === $productType->getImageAttribute(), 'zdjęcie typu produktu');
            $productType->assignImageAttribute($image);
        }
        if ($productType->hasVariants()) {
            self::expect($create, 'wyłączone warianty produktu');
            $productType->setHasVariants(false);
        }
        $this->hideUnusedRelationFields($tenant, $productType, $create);

        $this->categories->apply($tenant, $package, $categoryType, $productType, $label, $create);
    }

    private function hideUnusedRelationFields(Tenant $tenant, ObjectType $type, bool $create): void
    {
        $attributes = $this->em->getRepository(Attribute::class);
        $junctions = $this->em->getRepository(ObjectTypeAttribute::class);
        $relations = $this->em->getRepository(ObjectRelation::class);
        foreach (self::UNUSED_RELATIONS as $code) {
            $attribute = $attributes->findOneBy(['tenant' => $tenant, 'code' => $code]);
            if (null === $attribute) {
                continue;
            }
            $junction = $junctions->findOneBy(['objectType' => $type, 'attribute' => $attribute]);
            if (null !== $junction) {
                // Keep the built-in definitions. Only detach unused product
                // fields so the initial detail view does not show five empty sections.
                self::expect($create && 0 === $relations->count(['attribute' => $attribute]), 'nieużywana relacja '.$code);
                $this->em->remove($junction);
            }
        }
    }

    /** @return array<string, AttributeGroup> */
    private function groups(Tenant $tenant, ObjectType $type, PurlesPackage $package, bool $create): array
    {
        $groupRepository = $this->em->getRepository(AttributeGroup::class);
        $attachmentRepository = $this->em->getRepository(ObjectTypeAttributeGroup::class);
        $conditionallyVisible = [];
        foreach ($package->attributes as $definition) {
            if ('Wszystkie' !== $definition['scope']) {
                $conditionallyVisible[$definition['group']] = true;
            }
        }

        $groups = [];
        foreach ($package->groups as $position => $label) {
            $code = self::GROUP_CODES[$label] ?? throw new RuntimeException('Nieznana grupa '.$label);
            $group = $groupRepository->findOneBy(['tenant' => $tenant, 'code' => $code]);
            if (null === $group) {
                self::expect($create, 'grupa '.$code);
                $group = new AttributeGroup($code, ['pl' => $label], $position, hasConditionalVisibility: isset($conditionallyVisible[$label]));
                $this->em->persist($group);
            }
            self::expect(($group->getLabel()['pl'] ?? null) === $label && $group->getPosition() === $position
                && $group->hasConditionalVisibility() === isset($conditionallyVisible[$label]), 'grupa '.$code);
            $groups[$label] = $group;

            $mode = 0 === $position ? ObjectTypeAttributeGroup::DISPLAY_MODE_STACKED : ObjectTypeAttributeGroup::DISPLAY_MODE_TAB;
            $attachment = $attachmentRepository->findOneBy(['objectType' => $type, 'attributeGroup' => $group]);
            if (null === $attachment) {
                self::expect($create, 'grupa typu '.$code);
                $attachment = new ObjectTypeAttributeGroup($type, $group, $position, $mode);
                $this->em->persist($attachment);
            }
            self::expect($attachment->getPosition() === $position && $attachment->getDisplayMode() === $mode, 'grupa typu '.$code);
        }

        return $groups;
    }

    /**
     * @param array<string, AttributeGroup> $groups
     *
     * @return array<string, Attribute>
     */
    private function attributes(Tenant $tenant, ObjectType $type, PurlesPackage $package, array $groups, bool $create): array
    {
        $repository = $this->em->getRepository(Attribute::class);
        $members = $this->em->getRepository(AttributeGroupAttribute::class);
        $junctions = $this->em->getRepository(ObjectTypeAttribute::class);
        $listColumns = array_flip(self::LIST_COLUMNS);
        $attributes = [];
        $groupPositions = [];
        $position = 0;
        foreach ($package->attributes as $code => $definition) {
            $groupLabel = $definition['group'];
            $group = $groups[$groupLabel];
            $groupPosition = $groupPositions[$groupLabel] ?? 0;
            $attributeType = AttributeType::from($definition['type']);
            $label = $definition['label'];
            $help = $definition['notes'];
            $localizable = \in_array($code, self::LOCALIZABLE, true);
            $filterable = \in_array($code, self::FILTERABLE, true);
            $scopable = AttributeType::Price === $attributeType;
            $attribute = $repository->findOneBy(['tenant' => $tenant, 'code' => $code]);
            $isNew = null === $attribute;
            if ($isNew) {
                self::expect($create, 'atrybut '.$code);
                $attribute = new Attribute($code, ['pl' => $label], $attributeType);
                $this->em->persist($attribute);
            }
            self::expect($attribute->getType() === $attributeType && !$attribute->isSystem(), 'typ atrybutu '.$code);
            $builtInName = 'name' === $code && null === $attribute->getGroup() && null === $attribute->getHelp()
                && ($attribute->getLabel()['pl'] ?? null) === $label;
            if ($create && ($isNew || $builtInName)) {
                $attribute->assignToGroup($group);
                $attribute->updateHelp(['pl' => $help]);
                $attribute->changeLocalizable($localizable);
                $attribute->changeScopable($scopable);
                $attribute->changeFilterable($filterable);
                $attribute->reorder($position);
                if (AttributeType::Relation === $attributeType) {
                    $attribute->setRelationCardinality(RelationCardinality::Many);
                    $attribute->setRelationTargetObjectTypeIds([$type->getId()->toRfc4122()]);
                    $attribute->setRelationPreviewFields(self::RELATION_PREVIEW);
                }
            }
            self::expect(($attribute->getLabel()['pl'] ?? null) === $label
                && ($attribute->getHelp()['pl'] ?? null) === $help
                && $attribute->getGroup()?->getId()->equals($group->getId()) === true
                && $attribute->isLocalizable() === $localizable
                && $attribute->isScopable() === $scopable
                && $attribute->isFilterable() === $filterable
                && $attribute->getPosition() === $position, 'atrybut '.$code);
            if (AttributeType::Relation === $attributeType) {
                self::expect(RelationCardinality::Many === $attribute->getRelationCardinality()
                    && [$type->getId()->toRfc4122()] === $attribute->getRelationTargetObjectTypeIds()
                    && self::RELATION_PREVIEW === $attribute->getRelationPreviewFields(), 'konfiguracja relacji '.$code);
            }

            $visibleWhen = match ($definition['scope']) {
                'Wszystkie' => null,
                'Kosmetyk' => ['field' => 'product_kind', 'operator' => 'equals', 'value' => 'kosmetyk'],
                'Zestaw' => ['field' => 'product_kind', 'operator' => 'equals', 'value' => 'zestaw'],
                default => throw new RuntimeException('Nieobsługiwane zastosowanie atrybutu '.$code),
            };
            $member = $members->findOneBy(['attributeGroup' => $group, 'attribute' => $attribute]);
            if (null === $member) {
                self::expect($create, 'członkostwo w grupie '.$code);
                $member = new AttributeGroupAttribute($group, $attribute, $groupPosition, visibleWhen: $visibleWhen);
                $this->em->persist($member);
            }
            self::expect($member->getPosition() === $groupPosition
                && self::sameVisibility($member->getVisibleWhen(), $visibleWhen), 'członkostwo w grupie '.$code);

            $required = 'Tak' === $definition['required'];
            $listPosition = $listColumns[$code] ?? null;
            $junction = $junctions->findOneBy(['objectType' => $type, 'attribute' => $attribute]);
            if (null === $junction) {
                self::expect($create, 'przypisanie do typu '.$code);
                $junction = new ObjectTypeAttribute($type, $attribute, $required, $position);
                $junction->setShowInList(null !== $listPosition);
                $junction->setListPosition($listPosition ?? 0);
                $this->em->persist($junction);
            }
            self::expect($junction->isRequiredForCompleteness() === $required && $junction->getSortOrder() === $position
                && $junction->isShownInList() === (null !== $listPosition)
                && $junction->getListPosition() === ($listPosition ?? 0), 'przypisanie do typu '.$code);

            $attributes[$code] = $attribute;
            $groupPositions[$groupLabel] = $groupPosition + 1;
            ++$position;
        }

        return $attributes;
    }

    /**
     * @param array<string, mixed>|null  $actual
     * @param array<string, string>|null $expected
     */
    private static function sameVisibility(?array $actual, ?array $expected): bool
    {
        if (null === $actual || null === $expected) {
            return $actual === $expected;
        }
        ksort($actual);
        ksort($expected);

        return $actual === $expected;
    }

    /** @param array<string, Attribute> $attributes */
    private function options(Tenant $tenant, PurlesPackage $package, array $attributes, bool $create): void
    {
        $repository = $this->em->getRepository(AttributeOption::class);
        foreach ($package->options as $attributeCode => $definitions) {
            $attribute = $attributes[$attributeCode];
            $position = 0;
            foreach ($definitions as $code => $definition) {
                $option = $repository->findOneBy(['tenant' => $tenant, 'attribute' => $attribute, 'code' => $code]);
                if (null === $option) {
                    self::expect($create, 'opcja '.$attributeCode.'.'.$code);
                    $option = new AttributeOption($attribute, $code, ['pl' => $definition['label']], $position);
                    $this->em->persist($option);
                }
                self::expect(($option->getLabel()['pl'] ?? null) === $definition['label']
                    && $option->getPosition() === $position && !$option->isDeprecated(), 'opcja '.$attributeCode.'.'.$code);
                ++$position;
            }
        }
    }

    private static function expect(bool $condition, string $subject): void
    {
        if (!$condition) {
            throw new RuntimeException('Brak lub konflikt konfiguracji modelu Purlés: '.$subject.'.');
        }
    }
}
