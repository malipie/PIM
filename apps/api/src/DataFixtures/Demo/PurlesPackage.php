<?php

declare(strict_types=1);

namespace App\DataFixtures\Demo;

use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;

use const DIRECTORY_SEPARATOR;
use const FILTER_VALIDATE_URL;
use const JSON_THROW_ON_ERROR;

/**
 * Validates the complete source package before any application service can write.
 * The strings mapped to text and textarea fields remain plain text.
 *
 * @phpstan-type Definition array{code: string, label: string, group: string, type: string, scope: string, required: string, source: string, filled: int, notes: string}
 * @phpstan-type Option array{attribute: string, code: string, label: string, sourceUrl: string}
 * @phpstan-type Product array{id: string, storeId: string, brandCode: ?string, name: string, productType: string, line: string, url: string, ...}
 * @phpstan-type Image array{path: string, localPath: string, sha256: string, sourceUrl: string, alt: string}
 * @phpstan-type Value string|int|float|bool|list<string>|array{amount: string, currency: string}
 */
final readonly class PurlesPackage
{
    public const string PILOT_SET = 'purles-96139';

    /** @var array<string, int> */
    public const array CONTROL_COUNTS = [
        'products' => 71,
        'cosmetics' => 56,
        'sets' => 15,
        'images' => 71,
        'relations' => 35,
        'lines' => 15,
        'attributes' => 34,
        'groups' => 8,
        'options' => 234,
        'valueRows' => 1614,
        'skinTypes' => 9,
        'benefits' => 11,
        'activeIngredients' => 168,
        'explicitFalse' => 7,
        'veganTrue' => 42,
        'veganEmpty' => 29,
    ];

    /** @var array<string, string> */
    private const array SOURCES = [
        'storeId' => 'text',
        'brandCode' => 'text',
        'name' => 'text',
        'capacity' => 'text',
        'indications' => 'textarea',
        'contraindications' => 'textarea',
        'inci' => 'textarea',
        'inciNote' => 'textarea',
        'description' => 'textarea',
        'detailedDescription' => 'textarea',
        'effects' => 'textarea',
        'usage' => 'textarea',
        'results' => 'textarea',
        'price' => 'price',
        'images[0]' => 'asset',
        'bundleText' => 'textarea',
        'relations' => 'relation',
        'url' => 'text',
        'meta.generatedAt' => 'date',
    ];

    /**
     * @param array<string, Definition>                          $attributes
     * @param array<string, array<string, Option>>               $options
     * @param list<string>                                       $groups
     * @param array<string, Product>                             $products
     * @param array<string, array<string, Value>>                $values
     * @param array<string, array<string, array<string, mixed>>> $provenance
     * @param array<string, non-empty-list<Image>>               $media
     * @param array<string, list<string>>                        $relations
     * @param array<string, list<non-empty-list<string>>>        $categories
     * @param array<string, int>                                 $counts
     */
    private function __construct(
        public array $attributes,
        public array $options,
        public array $groups,
        public array $products,
        public array $values,
        public array $provenance,
        public array $media,
        public array $relations,
        public array $categories,
        public array $counts,
        public string $snapshotDate,
    ) {
    }

    public static function fromDirectory(string $directory): self
    {
        $root = realpath($directory);
        if (false === $root || !is_dir($root)) {
            throw new InvalidArgumentException('Katalog paczki Purlés nie istnieje.');
        }

        $model = self::document($root, 'model.json');
        $catalog = self::document($root, 'katalog.json');
        $meta = self::record($catalog['meta'] ?? null, 'katalog.meta');
        $date = self::snapshotDate($meta);
        $attributes = self::definitions(self::records($model['attributes'] ?? null, 'model.attributes'));
        $groups = array_values(array_unique(array_column($attributes, 'group')));
        $sources = self::sourceUrls(self::records($catalog['sources'] ?? null, 'katalog.sources'), $date);
        $options = self::optionRows(self::records($model['options'] ?? null, 'model.options'), $attributes, $sources);
        $products = self::productRows(self::records($catalog['products'] ?? null, 'katalog.products'), $sources);

        $categories = $media = $relations = $relationSources = [];
        foreach ($products as $id => $product) {
            $categories[$id] = self::categoryPaths($product);
            $media[$id] = self::images($product, $root);
            [$relations[$id], $relationSources[$id]] = self::relationTargets($product, $products);
        }

        $rows = self::records($model['values'] ?? null, 'model.values');
        [$modelValues, $modelSources] = self::modelValues($rows, $attributes, $products, $options);
        $values = $provenance = [];
        foreach ($products as $id => $product) {
            [$values[$id], $provenance[$id]] = self::mapValues(
                $product,
                $attributes,
                $modelValues[$id] ?? [],
                $modelSources[$id] ?? [],
                $media[$id][0],
                $relations[$id],
                $relationSources[$id],
                $date,
            );
            self::checkClassification($product, $values[$id], $options, $categories[$id]);
        }
        self::checkFilledCounts($attributes, $values);

        $counts = self::countData($attributes, $groups, $options, $products, $media, $relations, $values, count($rows));
        self::checkDeclaredCounts($meta, $counts);

        return new self($attributes, $options, $groups, $products, $values, $provenance, $media, $relations, $categories, $counts, $date);
    }

    /** @return non-empty-list<string> */
    public function pilotIds(): array
    {
        if ([] === ($this->relations[self::PILOT_SET] ?? [])) {
            throw new InvalidArgumentException('W paczce brakuje zestawu pilotażowego '.self::PILOT_SET.' lub jego składników.');
        }

        return [self::PILOT_SET, ...$this->relations[self::PILOT_SET]];
    }

    /** @return list<string> */
    public function controlDifferences(): array
    {
        $differences = [];
        foreach (self::CONTROL_COUNTS as $key => $expected) {
            $actual = $this->counts[$key];
            if ($actual !== $expected) {
                $differences[] = sprintf('%s: oczekiwano %d, odczytano %d.', $key, $expected, $actual);
            }
        }

        return $differences;
    }

    /** @return array<string, mixed> */
    private static function document(string $root, string $filename): array
    {
        $path = self::containedFile($root, $filename);
        $json = file_get_contents($path);
        if (false === $json) {
            throw new InvalidArgumentException('Nie można odczytać '.$filename.'.');
        }

        try {
            return self::record(json_decode($json, true, flags: JSON_THROW_ON_ERROR), $filename);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException($filename.': '.$exception->getMessage(), previous: $exception);
        }
    }

    private static function containedFile(string $root, string $relative): string
    {
        $path = realpath($root.DIRECTORY_SEPARATOR.$relative);
        if (false === $path || !str_starts_with($path, $root.DIRECTORY_SEPARATOR) || !is_file($path) || !is_readable($path)) {
            throw new InvalidArgumentException('Plik jest niedostępny lub wychodzi poza paczkę: '.$relative);
        }

        return $path;
    }

    /** @return array<string, mixed> */
    private static function record(mixed $value, string $path): array
    {
        if (!is_array($value) || array_is_list($value)) {
            throw new InvalidArgumentException('Oczekiwano obiektu: '.$path);
        }
        $record = [];
        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                throw new InvalidArgumentException('Oczekiwano klucza tekstowego: '.$path);
            }
            $record[$key] = $item;
        }

        return $record;
    }

    /** @return list<mixed> */
    private static function items(mixed $value, string $path): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException('Oczekiwano listy: '.$path);
        }

        return $value;
    }

    /** @return list<array<string, mixed>> */
    private static function records(mixed $value, string $path): array
    {
        $records = [];
        foreach (self::items($value, $path) as $index => $item) {
            $records[] = self::record($item, $path.'['.$index.']');
        }

        return $records;
    }

    private static function string(mixed $value, string $path): string
    {
        if (!is_string($value) || '' === trim($value) || str_contains($value, "\0")) {
            throw new InvalidArgumentException('Oczekiwano tekstu: '.$path);
        }

        return $value;
    }

    /** @return list<string> */
    private static function strings(mixed $value, string $path): array
    {
        $strings = [];
        foreach (self::items($value, $path) as $item) {
            $strings[] = self::string($item, $path);
        }

        return $strings;
    }

    private static function url(mixed $value, string $path): string
    {
        $url = self::string($value, $path);
        $parts = parse_url($url);
        if (false === filter_var($url, FILTER_VALIDATE_URL) || 'https' !== ($parts['scheme'] ?? null)
            || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('Oczekiwano adresu HTTPS: '.$path);
        }

        return $url;
    }

    /** @param array<string, mixed> $meta */
    private static function snapshotDate(array $meta): string
    {
        $date = self::string($meta['generatedAt'] ?? null, 'meta.generatedAt');
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (false === $parsed || $parsed->format('Y-m-d') !== $date || 'pl' !== ($meta['language'] ?? null)) {
            throw new InvalidArgumentException('Paczka wymaga języka pl oraz poprawnej daty migawki RRRR-MM-DD.');
        }
        self::url($meta['source'] ?? null, 'meta.source');

        return $date;
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, Definition>
     */
    private static function definitions(array $rows): array
    {
        $definitions = [];
        foreach ($rows as $row) {
            $code = self::string($row['code'] ?? null, 'attributes.code');
            if (isset($definitions[$code]) || !self::isModelCode($code)) {
                throw new InvalidArgumentException('Powtórzony lub niepoprawny kod atrybutu: '.$code);
            }
            $source = self::string($row['source'] ?? null, $code.'.source');
            $type = self::string($row['type'] ?? null, $code.'.type');
            $scope = self::string($row['scope'] ?? null, $code.'.scope');
            $required = self::string($row['required'] ?? null, $code.'.required');
            $filled = $row['filled'] ?? null;
            $validType = 'values' === $source
                ? in_array($type, ['select', 'multiselect', 'number', 'boolean'], true)
                : (self::SOURCES[$source] ?? null) === $type;
            if (!$validType || !in_array($scope, ['Wszystkie', 'Kosmetyk', 'Zestaw'], true)
                || !in_array($required, ['Tak', 'Nie'], true) || !is_int($filled) || $filled < 0) {
                throw new InvalidArgumentException('Niepoprawna definicja atrybutu: '.$code);
            }
            $definitions[$code] = [
                'code' => $code,
                'label' => self::string($row['label'] ?? null, $code.'.label'),
                'group' => self::string($row['group'] ?? null, $code.'.group'),
                'type' => $type,
                'scope' => $scope,
                'required' => $required,
                'source' => $source,
                'filled' => $filled,
                'notes' => self::string($row['notes'] ?? null, $code.'.notes'),
            ];
        }

        return $definitions;
    }

    private static function isModelCode(string $code): bool
    {
        return 1 === preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $code);
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, true>
     */
    private static function sourceUrls(array $rows, string $date): array
    {
        $urls = [];
        foreach ($rows as $row) {
            $url = self::url($row['url'] ?? null, 'sources.url');
            if (isset($urls[$url]) || $date !== ($row['accessedAt'] ?? null)) {
                throw new InvalidArgumentException('Powtórzone źródło lub niewłaściwa data pobrania: '.$url);
            }
            self::string($row['title'] ?? null, 'sources.title');
            $urls[$url] = true;
        }

        return $urls;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, Definition>  $attributes
     * @param array<string, true>        $sourceUrls
     *
     * @return array<string, array<string, Option>>
     */
    private static function optionRows(array $rows, array $attributes, array $sourceUrls): array
    {
        $options = [];
        foreach ($rows as $row) {
            $attribute = self::string($row['attribute'] ?? null, 'options.attribute');
            $code = self::string($row['code'] ?? null, 'options.code');
            $url = self::url($row['sourceUrl'] ?? null, 'options.sourceUrl');
            if (!in_array($attributes[$attribute]['type'] ?? null, ['select', 'multiselect'], true)
                || isset($options[$attribute][$code]) || !self::isModelCode($code) || !isset($sourceUrls[$url])) {
                throw new InvalidArgumentException(sprintf('Powtórzona lub niepoprawna opcja %s/%s.', $attribute, $code));
            }
            $options[$attribute][$code] = [
                'attribute' => $attribute,
                'code' => $code,
                'label' => self::string($row['label'] ?? null, 'options.label'),
                'sourceUrl' => $url,
            ];
        }
        foreach ($attributes as $code => $definition) {
            if (in_array($definition['type'], ['select', 'multiselect'], true) && !isset($options[$code])) {
                throw new InvalidArgumentException('Brakuje opcji dla atrybutu '.$code.'.');
            }
        }

        return $options;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, true>        $sourceUrls
     *
     * @return array<string, Product>
     */
    private static function productRows(array $rows, array $sourceUrls): array
    {
        $products = $storeIds = $brandCodes = $seenUrls = [];
        foreach ($rows as $row) {
            $id = self::string($row['id'] ?? null, 'products.id');
            $storeId = self::string($row['storeId'] ?? null, $id.'.storeId');
            $brandCode = isset($row['brandCode']) ? self::string($row['brandCode'], $id.'.brandCode') : null;
            $kind = self::string($row['productType'] ?? null, $id.'.productType');
            $url = self::url($row['url'] ?? null, $id.'.url');
            if (isset($products[$id]) || isset($storeIds[$storeId]) || isset($seenUrls[$url])
                || (null !== $brandCode && isset($brandCodes[$brandCode]))) {
                throw new InvalidArgumentException('Kolizja klucza karty, numeru lub źródła: '.$id);
            }
            if (!ctype_digit($storeId) || strlen($id) > 128 || 'purles-'.$storeId !== $id
                || !in_array($kind, ['produkt', 'zestaw'], true)
                || ('produkt' === $kind && (null === $brandCode || !ctype_digit($brandCode)))
                || ('zestaw' === $kind && null !== $brandCode) || !isset($sourceUrls[$url])) {
                throw new InvalidArgumentException('Niepoprawna identyfikacja karty: '.$id);
            }
            $products[$id] = [
                'id' => $id,
                'storeId' => $storeId,
                'brandCode' => $brandCode,
                'name' => self::string($row['name'] ?? null, $id.'.name'),
                'productType' => $kind,
                'line' => self::string($row['line'] ?? null, $id.'.line'),
                'url' => $url,
            ] + $row;
            $storeIds[$storeId] = $seenUrls[$url] = true;
            if (null !== $brandCode) {
                $brandCodes[$brandCode] = true;
            }
        }
        if (count($seenUrls) !== count($sourceUrls)) {
            throw new InvalidArgumentException('Lista źródeł i lista kart nie opisują tych samych adresów.');
        }

        return $products;
    }

    /**
     * @param Product $product
     *
     * @return list<non-empty-list<string>>
     */
    private static function categoryPaths(array $product): array
    {
        $id = $product['id'];
        $source = self::strings($product['categories'] ?? null, $id.'.categories');
        if ('zestaw' === $product['productType'] && ['Zestawy'] === $source) {
            return [['Zestawy']];
        }
        if ('produkt' === $product['productType'] && 2 === count($source)
            && in_array($source[0], ['Pielęgnacja twarzy', 'Pielęgnacja ciała'], true)) {
            return [['Kosmetyki', ...$source]];
        }

        throw new InvalidArgumentException('Niepoprawna ścieżka kategorii: '.$id);
    }

    /**
     * @param Product $product
     *
     * @return non-empty-list<Image>
     */
    private static function images(array $product, string $root): array
    {
        $id = $product['id'];
        $mediaDirectory = $root.DIRECTORY_SEPARATOR.'media'.DIRECTORY_SEPARATOR;
        $images = $seenContents = [];
        foreach (self::records($product['images'] ?? null, $id.'.images') as $row) {
            $relative = self::string($row['path'] ?? null, $id.'.images.path');
            if (str_contains($relative, '\\') || !str_starts_with($relative, 'media/')
                || [] !== array_intersect(['', '.', '..'], explode('/', $relative))) {
                throw new InvalidArgumentException('Niepoprawna ścieżka zdjęcia: '.$relative);
            }
            $absolute = self::containedFile($root, $relative);
            if (!str_starts_with($absolute, $mediaDirectory)) {
                throw new InvalidArgumentException('Ścieżka zdjęcia wychodzi poza katalog media: '.$relative);
            }
            $dimensions = @getimagesize($absolute);
            $sha256 = hash_file('sha256', $absolute);
            if (false === $dimensions || $dimensions[0] < 1 || $dimensions[1] < 1
                || !in_array($dimensions['mime'], ['image/png', 'image/jpeg', 'image/webp'], true)
                || false === $sha256 || isset($seenContents[$sha256])) {
                throw new InvalidArgumentException('Niepoprawne lub powtórzone zdjęcie karty: '.$relative);
            }
            $seenContents[$sha256] = true;
            $images[] = [
                'path' => $relative,
                'localPath' => $absolute,
                'sha256' => $sha256,
                'sourceUrl' => self::url($row['sourceUrl'] ?? null, $id.'.images.sourceUrl'),
                'alt' => self::string($row['alt'] ?? null, $id.'.images.alt'),
            ];
        }
        if ([] === $images) {
            throw new InvalidArgumentException('Brakuje zdjęć karty: '.$id);
        }

        return $images;
    }

    /**
     * @param Product                $product
     * @param array<string, Product> $products
     *
     * @return array{list<string>, array<string, string>}
     */
    private static function relationTargets(array $product, array $products): array
    {
        $id = $product['id'];
        $targets = [];
        foreach (self::records($product['relations'] ?? null, $id.'.relations') as $relation) {
            $url = self::url($relation['sourceUrl'] ?? null, $id.'.relations.sourceUrl');
            $ids = self::strings($relation['targetIds'] ?? null, $id.'.relations.targetIds');
            if ('zawiera' !== ($relation['type'] ?? null) || 'zestaw' !== $product['productType'] || [] === $ids
                || $url !== $product['url']) {
                throw new InvalidArgumentException('Niepoprawna relacja zestawu: '.$id);
            }
            foreach ($ids as $target) {
                if ('produkt' !== ($products[$target]['productType'] ?? null) || isset($targets[$target])) {
                    throw new InvalidArgumentException(sprintf('Nierozwiązany, powtórzony lub niepoprawny cel relacji %s → %s.', $id, $target));
                }
                $targets[$target] = $url;
            }
        }
        if ('zestaw' === $product['productType'] && [] === $targets) {
            throw new InvalidArgumentException('Brakuje relacji zestawu: '.$id);
        }

        return [array_keys($targets), $targets];
    }

    /**
     * @param list<array<string, mixed>>           $rows
     * @param array<string, Definition>            $attributes
     * @param array<string, Product>               $products
     * @param array<string, array<string, Option>> $options
     *
     * @return array{array<string, array<string, Value>>, array<string, array<string, array<string, mixed>>>}
     */
    private static function modelValues(array $rows, array $attributes, array $products, array $options): array
    {
        $values = $provenance = [];
        foreach ($rows as $row) {
            $id = self::string($row['productId'] ?? null, 'values.productId');
            $code = self::string($row['attribute'] ?? null, 'values.attribute');
            $url = self::url($row['sourceUrl'] ?? null, 'values.sourceUrl');
            if (($products[$id]['url'] ?? null) !== $url || 'values' !== ($attributes[$code]['source'] ?? null)) {
                throw new InvalidArgumentException(sprintf('Niepoprawne przypisanie wartości %s/%s.', $id, $code));
            }
            $type = $attributes[$code]['type'];
            $value = $row['value'] ?? null;
            $path = $id.'/'.$code;
            if (in_array($type, ['select', 'multiselect'], true)) {
                if (!is_string($value) || !isset($options[$code][$value])) {
                    throw new InvalidArgumentException('Nieznana opcja słownikowa: '.$path);
                }
                $provenance[$id][$code]['optionSourceUrls'][$value] = $url;
            } elseif ('boolean' === $type ? !is_bool($value) : !self::isNumber($value)) {
                throw new InvalidArgumentException('Niepoprawny typ wartości: '.$path);
            }
            $provenance[$id][$code]['sourceUrl'] = $url;
            if ('multiselect' === $type) {
                $previous = $values[$id][$code] ?? [];
                if (!is_array($previous) || in_array($value, $previous, true) || !is_string($value)) {
                    throw new InvalidArgumentException('Powtórzona opcja przypisania: '.$path);
                }
                $values[$id][$code] = [...$previous, $value];
                continue;
            }
            if (isset($values[$id][$code]) || !(is_string($value) || is_int($value) || is_float($value) || is_bool($value))) {
                throw new InvalidArgumentException('Powtórzona lub niepoprawna wartość pojedyncza: '.$path);
            }
            $values[$id][$code] = $value;
        }

        return [$values, $provenance];
    }

    private static function isNumber(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value);
    }

    /**
     * @param Product                             $product
     * @param array<string, Definition>           $attributes
     * @param array<string, Value>                $modelValues
     * @param array<string, array<string, mixed>> $modelSources
     * @param Image                               $mainImage
     * @param list<string>                        $targets
     * @param array<string, string>               $relationSources
     *
     * @return array{array<string, Value>, array<string, array<string, mixed>>}
     */
    private static function mapValues(
        array $product,
        array $attributes,
        array $modelValues,
        array $modelSources,
        array $mainImage,
        array $targets,
        array $relationSources,
        string $date,
    ): array {
        $values = $provenance = [];
        $kind = 'produkt' === $product['productType'] ? 'Kosmetyk' : 'Zestaw';
        foreach ($attributes as $code => $definition) {
            $source = $definition['source'];
            $path = $product['id'].'.'.$source;
            $value = match ($source) {
                'values' => $modelValues[$code] ?? null,
                'meta.generatedAt' => $date,
                'images[0]' => $mainImage['path'],
                'relations' => [] === $targets ? null : $targets,
                'price' => self::price($product[$source] ?? null, $path),
                default => self::sourceText($product, $source, $path),
            };
            $expectedScope = $kind === $definition['scope'] || 'Wszystkie' === $definition['scope'];
            if (null === $value) {
                if ($expectedScope && 'Tak' === $definition['required']) {
                    throw new InvalidArgumentException('Brakuje wymaganej wartości: '.$path);
                }
                continue;
            }
            if (!$expectedScope) {
                throw new InvalidArgumentException('Wartość poza zakresem rodzaju karty: '.$path);
            }
            $values[$code] = $value;
            $provenance[$code] = match ($source) {
                'values' => $modelSources[$code],
                'images[0]' => [
                    'sourceUrl' => $mainImage['sourceUrl'],
                    'path' => $mainImage['path'],
                    'sha256' => $mainImage['sha256'],
                ],
                'relations' => ['sourceUrl' => $product['url'], 'targetSourceUrls' => $relationSources],
                default => ['sourceUrl' => $product['url'], 'sourceField' => $source],
            };
        }
        $properties = self::strings($product['properties'] ?? null, $product['id'].'.properties');
        if ([] !== $properties) {
            $provenance['formula_claims']['rawProperties'] = $properties;
        }

        return [$values, $provenance];
    }

    /** @param Product $product */
    private static function sourceText(array $product, string $field, string $path): ?string
    {
        if (!array_key_exists($field, $product)) {
            throw new InvalidArgumentException('Brak pola w karcie źródłowej: '.$path);
        }

        return null === $product[$field] ? null : self::string($product[$field], $path);
    }

    /** @return array{amount: string, currency: string} */
    private static function price(mixed $value, string $path): array
    {
        $price = self::record($value, $path);
        $amount = self::string($price['amount'] ?? null, $path.'.amount');
        if ('PLN' !== ($price['currency'] ?? null) || 1 !== preg_match('/\A(?:0|[1-9][0-9]{0,9})\.[0-9]{2}\z/', $amount)) {
            throw new InvalidArgumentException('Niepoprawna cena brutto PLN: '.$path);
        }

        return ['amount' => $amount, 'currency' => 'PLN'];
    }

    /**
     * @param Product                              $product
     * @param array<string, Value>                 $values
     * @param array<string, array<string, Option>> $options
     * @param list<non-empty-list<string>>         $paths
     */
    private static function checkClassification(array $product, array $values, array $options, array $paths): void
    {
        $expected = [
            'product_kind' => 'produkt' === $product['productType'] ? 'Kosmetyk' : 'Zestaw',
            'product_line' => $product['line'],
            'product_group' => $paths[0][array_key_last($paths[0])],
        ];
        foreach ($expected as $attribute => $label) {
            $code = $values[$attribute] ?? null;
            if (isset($options[$attribute]) && (!is_string($code) || ($options[$attribute][$code]['label'] ?? null) !== $label)) {
                throw new InvalidArgumentException(sprintf('Model i karta mają inną klasyfikację %s/%s.', $product['id'], $attribute));
            }
        }
    }

    /**
     * @param array<string, Definition>           $attributes
     * @param array<string, array<string, Value>> $values
     */
    private static function checkFilledCounts(array $attributes, array $values): void
    {
        $counts = array_fill_keys(array_keys($attributes), 0);
        foreach ($values as $productValues) {
            foreach (array_keys($productValues) as $code) {
                ++$counts[$code];
            }
        }
        $errors = [];
        foreach ($attributes as $code => $definition) {
            if ($definition['filled'] !== $counts[$code]) {
                $errors[] = sprintf('%s: oczekiwano %d, odczytano %d', $code, $definition['filled'], $counts[$code]);
            }
        }
        if ([] !== $errors) {
            throw new InvalidArgumentException('Niezgodne liczby wypełnionych pól: '.implode(', ', $errors).'.');
        }
    }

    /**
     * @param array<string, Definition>            $attributes
     * @param list<string>                         $groups
     * @param array<string, array<string, Option>> $options
     * @param array<string, Product>               $products
     * @param array<string, non-empty-list<Image>> $media
     * @param array<string, list<string>>          $relations
     * @param array<string, array<string, Value>>  $values
     *
     * @return array<string, int>
     */
    private static function countData(array $attributes, array $groups, array $options, array $products, array $media, array $relations, array $values, int $valueRows): array
    {
        $hashes = [];
        foreach ($media as $images) {
            foreach ($images as $image) {
                $hashes[$image['sha256']] = true;
            }
        }
        $kinds = array_count_values(array_column($products, 'productType'));
        $false = $veganTrue = $veganEmpty = 0;
        foreach ($values as $productValues) {
            $false += count(array_keys($productValues, false, true));
            $veganTrue += true === ($productValues['vegan'] ?? null) ? 1 : 0;
            $veganEmpty += isset($productValues['vegan']) ? 0 : 1;
        }

        return [
            'products' => count($products),
            'cosmetics' => $kinds['produkt'] ?? 0,
            'sets' => $kinds['zestaw'] ?? 0,
            'images' => count($hashes),
            'relations' => array_sum(array_map('count', $relations)),
            'lines' => count(array_unique(array_column($products, 'line'))),
            'attributes' => count($attributes),
            'groups' => count($groups),
            'options' => array_sum(array_map('count', $options)),
            'valueRows' => $valueRows,
            'skinTypes' => count($options['skin_types'] ?? []),
            'benefits' => count($options['benefits'] ?? []),
            'activeIngredients' => count($options['active_ingredients'] ?? []),
            'explicitFalse' => $false,
            'veganTrue' => $veganTrue,
            'veganEmpty' => $veganEmpty,
        ];
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, int>   $counts
     */
    private static function checkDeclaredCounts(array $meta, array $counts): void
    {
        $fields = ['productCount' => 'products', 'cosmeticCount' => 'cosmetics', 'setCount' => 'sets', 'relationCount' => 'relations', 'imageCount' => 'images'];
        foreach ($fields as $field => $counter) {
            $expected = $meta[$field] ?? null;
            if (!is_int($expected) || $expected !== $counts[$counter]) {
                throw new InvalidArgumentException(sprintf('Niepoprawna liczność katalogu %s: odczytano %d.', $field, $counts[$counter]));
            }
        }
    }
}
