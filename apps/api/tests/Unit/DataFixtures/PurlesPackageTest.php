<?php

declare(strict_types=1);

namespace App\Tests\Unit\DataFixtures;

use App\DataFixtures\Demo\PurlesPackage;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

use const JSON_THROW_ON_ERROR;

final class PurlesPackageTest extends TestCase
{
    private const string COSMETIC = 'purles-96089';
    private const string SET = 'purles-96139';
    private const string COSMETIC_URL = 'https://example.test/181';
    private const string SET_URL = 'https://example.test/96139';
    private const string DATE = '2026-12-15';
    private const string FIRST_IMAGE = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC';
    private const string SECOND_IMAGE = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGNgYPgPAAEDAQAIicLsAAAAAElFTkSuQmCC';

    private string $directory;
    /** @var array{meta: array<string, int|string>, products: list<array<string, mixed>>, sources: list<array<string, string>>} */
    private array $catalog;
    /** @var array{attributes: list<array<string, int|string>>, options: list<array<string, string>>, values: list<array<string, bool|int|string>>} */
    private array $model;

    private static function fixtureImage(string $base64): string
    {
        $decoded = base64_decode($base64, true);
        self::assertIsString($decoded);

        return $decoded;
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/pim-purles-'.bin2hex(random_bytes(12));
        $filesystem = new Filesystem();
        $filesystem->mkdir($this->directory.'/media', 0o700);
        $filesystem->dumpFile($this->directory.'/media/cosmetic.png', self::fixtureImage(self::FIRST_IMAGE));
        $filesystem->dumpFile($this->directory.'/media/set.png', self::fixtureImage(self::SECOND_IMAGE));
        $this->catalog = [
            'meta' => [
                'source' => 'https://example.test',
                'language' => 'pl',
                'generatedAt' => self::DATE,
                'productCount' => 2,
                'cosmeticCount' => 1,
                'setCount' => 1,
                'relationCount' => 1,
                'imageCount' => 2,
            ],
            'products' => [
                self::product('96089', '0181', self::COSMETIC_URL, 'cosmetic'),
                self::product('96139', null, self::SET_URL, 'set'),
            ],
            'sources' => [
                ['url' => self::COSMETIC_URL, 'title' => 'Serum', 'accessedAt' => self::DATE],
                ['url' => self::SET_URL, 'title' => 'Zestaw', 'accessedAt' => self::DATE],
            ],
        ];
        $this->model = [
            'attributes' => [
                self::attribute('brand_code', 'text', 'brandCode', 1, 'Kosmetyk'),
                self::attribute('description', 'textarea', 'description', 2),
                self::attribute('price', 'price', 'price', 2),
                self::attribute('main_image', 'asset', 'images[0]', 2),
                self::attribute('snapshot_date', 'date', 'meta.generatedAt', 2),
                self::attribute('bundle_components', 'relation', 'relations', 1, 'Zestaw'),
                self::attribute('formula_claims', 'multiselect', 'values', 1, 'Kosmetyk'),
                self::attribute('product_kind', 'select', 'values', 2),
                self::attribute('vegan', 'boolean', 'values', 1, 'Kosmetyk'),
                self::attribute('pack_count', 'number', 'values', 1, 'Kosmetyk'),
            ],
            'options' => [
                ['attribute' => 'formula_claims', 'code' => 'bez_a', 'label' => 'Bez A', 'sourceUrl' => self::COSMETIC_URL],
                ['attribute' => 'formula_claims', 'code' => 'bez_b', 'label' => 'Bez B', 'sourceUrl' => self::COSMETIC_URL],
                ['attribute' => 'product_kind', 'code' => 'kosmetyk', 'label' => 'Kosmetyk', 'sourceUrl' => self::COSMETIC_URL],
                ['attribute' => 'product_kind', 'code' => 'zestaw', 'label' => 'Zestaw', 'sourceUrl' => self::SET_URL],
            ],
            'values' => [
                self::value('formula_claims', 'bez_b'),
                self::value('formula_claims', 'bez_a'),
                self::value('product_kind', 'kosmetyk'),
                ['productId' => self::SET, 'attribute' => 'product_kind', 'value' => 'zestaw', 'sourceUrl' => self::SET_URL],
                self::value('vegan', false),
                self::value('pack_count', 2),
            ],
        ];
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testRepeatReadPreservesTypesOrderAndSourceTrace(): void
    {
        $package = $this->load();
        self::assertEquals($package, PurlesPackage::fromDirectory($this->directory));
        $cosmetic = $package->values[self::COSMETIC];

        self::assertSame('0181', $cosmetic['brand_code']);
        self::assertSame('<strong>Tekst źródłowy</strong>', $cosmetic['description']);
        self::assertSame(['amount' => '99.90', 'currency' => 'PLN'], $cosmetic['price']);
        self::assertSame(['bez_b', 'bez_a'], $cosmetic['formula_claims']);
        self::assertSame(2, $cosmetic['pack_count']);
        self::assertFalse($cosmetic['vegan']);
        self::assertArrayNotHasKey('vegan', $package->values[self::SET]);
        self::assertSame(self::DATE, $cosmetic['snapshot_date']);
        self::assertSame(['Bez B', 'Bez A'], $package->provenance[self::COSMETIC]['formula_claims']['rawProperties']);
        self::assertSame(
            ['bez_b' => self::COSMETIC_URL, 'bez_a' => self::COSMETIC_URL],
            $package->provenance[self::COSMETIC]['formula_claims']['optionSourceUrls'],
        );
        self::assertSame([['Kosmetyki', 'Pielęgnacja twarzy', 'Serum']], $package->categories[self::COSMETIC]);
        self::assertSame([['Zestawy']], $package->categories[self::SET]);
        self::assertSame([self::SET, self::COSMETIC], $package->pilotIds());
        self::assertSame([self::COSMETIC], $package->values[self::SET]['bundle_components']);
        self::assertSame('media/cosmetic.png', $cosmetic['main_image']);
        self::assertSame(hash('sha256', self::fixtureImage(self::FIRST_IMAGE)), $package->media[self::COSMETIC][0]['sha256']);
        self::assertSame(1, $package->counts['explicitFalse']);
        self::assertSame(1, $package->counts['veganEmpty']);
    }

    public function testRejectsDuplicateProductKey(): void
    {
        $this->catalog['products'][] = $this->catalog['products'][0];
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Kolizja klucza karty');
        $this->load();
    }

    public function testRejectsDuplicateOptionKey(): void
    {
        $this->model['options'][] = $this->model['options'][0];
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Powtórzona lub niepoprawna opcja formula_claims/bez_a');
        $this->load();
    }

    public function testRejectsASecondValueOfSingleSelect(): void
    {
        $this->model['values'][] = self::value('product_kind', 'zestaw');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Powtórzona lub niepoprawna wartość pojedyncza');
        $this->load();
    }

    public function testRejectsRepeatedValueWithinMultiselect(): void
    {
        $this->model['values'][] = self::value('formula_claims', 'bez_a');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Powtórzona opcja przypisania');
        $this->load();
    }

    public function testRejectsUnknownOptionAndReportsTheAffectedProduct(): void
    {
        $this->model['values'][0]['value'] = 'nieobecna';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Nieznana opcja słownikowa: purles-96089/formula_claims');
        $this->load();
    }

    public function testRejectsUnresolvedRelationTarget(): void
    {
        $this->catalog['products'][1]['relations'] = [[
            'type' => 'zawiera',
            'targetIds' => ['purles-99999'],
            'sourceUrl' => self::SET_URL,
        ]];
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('purles-96139 → purles-99999');
        $this->load();
    }

    public function testRejectsMediaTraversal(): void
    {
        $this->catalog['products'][0]['images'] = [self::image('media/../catalog.png')];
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Niepoprawna ścieżka zdjęcia');
        $this->load();
    }

    public function testRejectsMediaSymlinkOutOfPackage(): void
    {
        new Filesystem()->symlink(__FILE__, $this->directory.'/media/outside.png');
        $this->catalog['products'][0]['images'] = [self::image('media/outside.png')];
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('wychodzi poza paczkę');
        $this->load();
    }

    public function testRejectsAFileWithImageExtensionAndNonImageContents(): void
    {
        new Filesystem()->dumpFile($this->directory.'/media/cosmetic.png', 'not an image');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Niepoprawne lub powtórzone zdjęcie karty');
        $this->load();
    }

    public function testRejectsPriceWithInvalidCurrency(): void
    {
        $this->catalog['products'][0]['price'] = ['amount' => '99.90', 'currency' => 'EUR'];
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Niepoprawna cena brutto PLN');
        $this->load();
    }

    public function testRejectsPriceWithInvalidPrecision(): void
    {
        $this->catalog['products'][0]['price'] = ['amount' => '99.999', 'currency' => 'PLN'];
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Niepoprawna cena brutto PLN');
        $this->load();
    }

    public function testRejectsFilledCountsMismatchAndReportsAllAffectedAttributes(): void
    {
        $this->model['attributes'][0]['filled'] = 2;
        $this->model['attributes'][1]['filled'] = 1;
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('brand_code: oczekiwano 2, odczytano 1, description: oczekiwano 1, odczytano 2');
        $this->load();
    }

    private function load(): PurlesPackage
    {
        $filesystem = new Filesystem();
        $filesystem->dumpFile($this->directory.'/model.json', json_encode($this->model, JSON_THROW_ON_ERROR));
        $filesystem->dumpFile($this->directory.'/katalog.json', json_encode($this->catalog, JSON_THROW_ON_ERROR));

        return PurlesPackage::fromDirectory($this->directory);
    }

    /** @return array<string, mixed> */
    private static function product(string $storeId, ?string $brandCode, string $url, string $image): array
    {
        $cosmetic = null !== $brandCode;

        return [
            'id' => 'purles-'.$storeId,
            'storeId' => $storeId,
            'brandCode' => $brandCode,
            'name' => $cosmetic ? '181 Serum' : 'Zestaw',
            'productType' => $cosmetic ? 'produkt' : 'zestaw',
            'line' => 'Exosome Revital System',
            'url' => $url,
            'description' => '<strong>Tekst źródłowy</strong>',
            'categories' => $cosmetic ? ['Pielęgnacja twarzy', 'Serum'] : ['Zestawy'],
            'properties' => $cosmetic ? ['Bez B', 'Bez A'] : [],
            'price' => ['amount' => '99.90', 'currency' => 'PLN'],
            'images' => [self::image('media/'.$image.'.png')],
            'relations' => $cosmetic ? [] : [['type' => 'zawiera', 'targetIds' => [self::COSMETIC], 'sourceUrl' => $url]],
        ];
    }

    /** @return array{path: string, sourceUrl: string, alt: string} */
    private static function image(string $path): array
    {
        return ['path' => $path, 'sourceUrl' => 'https://example.test/zdjecie.png', 'alt' => 'Zdjęcie'];
    }

    /** @return array<string, int|string> */
    private static function attribute(string $code, string $type, string $source, int $filled, string $scope = 'Wszystkie'): array
    {
        return [
            'code' => $code,
            'type' => $type,
            'source' => $source,
            'filled' => $filled,
            'scope' => $scope,
            'required' => 'Nie',
            'group' => 'Dane karty',
            'label' => 'Pole '.$code,
            'notes' => 'Wskazówka',
        ];
    }

    /** @return array<string, bool|int|string> */
    private static function value(string $attribute, bool|int|string $value): array
    {
        return ['productId' => self::COSMETIC, 'attribute' => $attribute, 'value' => $value, 'sourceUrl' => self::COSMETIC_URL];
    }
}
