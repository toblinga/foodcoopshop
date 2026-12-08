<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under The MIT License
 * For full copyright and license information, please see the LICENSE.txt
 * Redistributions of files must retain the above copyright notice.
 *
 * @link          https://www.foodcoopshop.com
 */

use App\Model\Table\CustomerPermissionsTable as P;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use Cake\Core\Configure;

/**
 * Product base of the LS-Zentrale: categories, tax rates, categories and manufacturer per product,
 * creating products and variants from a template (POST /products, POST /products/{id}/attributes).
 */
class ApiProductBaseTest extends AppCakeTestCase
{
    use AppIntegrationTestTrait;

    private string $token;

    public function setUp(): void
    {
        parent::setUp();
        $this->permissions([P::API_PRODUCTS_READ, P::API_PRODUCTS_WRITE]);
        $this->token = $this->getTableLocator()->get('ApiTokens')->generate(Configure::read('test.customerId'), 'test', null);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function api(string $method, string $url, array $body = []): array
    {
        $headers = ['Authorization' => 'Bearer ' . $this->token];
        $request = ['headers' => $headers];
        if ($body) {
            $request = ['headers' => $headers + ['Content-Type' => 'application/json'], 'input' => json_encode($body)];
        }
        $this->_request = [];
        $this->configRequest($request);
        $this->{$method}($url);
        return (array) json_decode((string) $this->_response->getBody(), true);
    }

    /**
     * @param string[] $permissions
     */
    private function permissions(array $permissions): void
    {
        $this->getTableLocator()->get('CustomerPermissions')
            ->setForCustomer(Configure::read('test.customerId'), $permissions, null);
    }

    private function lastLog(string $type): string
    {
        $log = $this->getTableLocator()->get('ActionLogs')->find()
            ->where(['type' => $type])->orderBy(['id' => 'DESC'])->first();
        $this->assertNotNull($log, 'action log ' . $type);
        return (string) $log->text;
    }

    private function productCount(): int
    {
        return $this->getTableLocator()->get('Products')->find()->count();
    }

    public function testCategoriesAndTaxesNeedReadPermission(): void
    {
        $this->permissions([]);
        $this->api('get', '/api/v1/categories');
        $this->assertResponseCode(403);
        $this->api('get', '/api/v1/taxes');
        $this->assertResponseCode(403);
    }

    public function testListCategoriesWithoutInternalOnes(): void
    {
        $data = $this->api('get', '/api/v1/categories');
        $this->assertResponseOk();
        $this->assertSame(count($data['categories']), $data['count']);
        $byId = array_column($data['categories'], null, 'id');
        $this->assertSame(['id' => 16, 'name' => 'Fleischprodukte', 'parent_id' => null, 'active' => 1, 'path' => 'Fleischprodukte'], $byId[16]);
        $this->assertArrayNotHasKey(Configure::read('app.categoryAllProducts'), $byId, '"all products" is internal');

        // sub category with path, filter by active
        $categoriesTable = $this->getTableLocator()->get('Categories');
        $child = $categoriesTable->saveOrFail($categoriesTable->newEntity(['name' => 'Würste', 'id_parent' => 16, 'active' => 0, 'description' => '']));
        $data = $this->api('get', '/api/v1/categories');
        $byId = array_column($data['categories'], null, 'id');
        $this->assertSame(16, $byId[$child->id_category]['parent_id']);
        $this->assertSame('Fleischprodukte > Würste', $byId[$child->id_category]['path']);
        $this->assertSame(0, $byId[$child->id_category]['active']);
        $active = $this->api('get', '/api/v1/categories?active=1');
        $this->assertNotContains($child->id_category, array_column($active['categories'], 'id'));
    }

    public function testListTaxes(): void
    {
        $data = $this->api('get', '/api/v1/taxes');
        $this->assertResponseOk();
        $rates = array_column($data['taxes'], 'rate', 'id');
        $this->assertSame(0.0, $rates[0]); // zero tax is enabled in the test config
        $this->assertSame(10.0, $rates[2]);
        $this->assertSame(13.0, $rates[3]);
        $this->assertSame(20.0, $rates[1]);
    }

    public function testProductsContainCategoryIdsAndDeliveryRhythm(): void
    {
        $product = $this->api('get', '/api/v1/products/102'); // Frankfurter: Fleischprodukte + all products
        $this->assertResponseOk();
        $this->assertSame([16], $product['category_ids']);
        $this->assertSame('week', $product['delivery_rhythm']['type']);
        $this->assertSame(1, $product['delivery_rhythm']['count']);
        $list = $this->api('get', '/api/v1/products?manufacturer_id=5');
        foreach ($list['products'] as $p) {
            $this->assertIsArray($p['category_ids']);
        }
        $milk = $this->api('get', '/api/v1/products/60');
        $this->assertSame(33, $milk['attributes'][0]['attribute_name_id']);
    }

    public function testChangeCategories(): void
    {
        $dry = $this->api('patch', '/api/v1/products/346?dry_run=1', ['category_ids' => [16, 20]]);
        $this->assertResponseOk();
        $this->assertSame(['old' => [], 'new' => [16]], $dry['changes']['category_ids']);
        $this->assertSame([], $this->api('get', '/api/v1/products/346')['category_ids']);

        $result = $this->api('patch', '/api/v1/products/346', ['category_ids' => [16]]);
        $this->assertResponseOk();
        $this->assertSame([16], $result['product']['category_ids']);
        // "all products" stays
        $this->assertSame(2, $this->getTableLocator()->get('CategoryProducts')->find()->where(['id_product' => 346])->count());
        $this->assertStringContainsString('Kategorien: – → Fleischprodukte', $this->lastLog('product_changed_via_api'));

        // same categories: no change
        $this->assertSame([], $this->api('patch', '/api/v1/products/346', ['category_ids' => ['16']])['changes']);

        $result = $this->api('patch', '/api/v1/products/346', ['category_ids' => []]);
        $this->assertSame([], $result['product']['category_ids']);
        $this->assertSame(1, $this->getTableLocator()->get('CategoryProducts')->find()->where(['id_product' => 346])->count());
    }

    public function testChangeCategoriesIsValidated(): void
    {
        $result = $this->api('patch', '/api/v1/products/346', ['category_ids' => [16, 9999]]);
        $this->assertResponseCode(422);
        $this->assertSame([9999], $result['error']['details']['category_ids']);
        $this->api('patch', '/api/v1/products/346', ['category_ids' => 16]);
        $this->assertResponseCode(422);
        $this->api('patch', '/api/v1/products/346', ['category_ids' => ['x']]);
        $this->assertResponseCode(422);
        $this->api('patch', '/api/v1/products/346', ['category_ids' => [1]]); // internal root category
        $this->assertResponseCode(422);
        $this->assertSame([], $this->api('get', '/api/v1/products/346')['category_ids']);
        $this->api('patch', '/api/v1/products/346', ['category_ids' => [16], 'if_unmodified_since' => '2000-01-01T00:00:00+00:00']);
        $this->assertResponseCode(409);
    }

    public function testManufacturerCannotBeChanged(): void
    {
        // order lists and billing use the current manufacturer of the product: changing it would move old orders
        $logsBefore = $this->getTableLocator()->get('ActionLogs')->find()->count();
        foreach ([4, 5, 9999, 'abc', null] as $value) { // 5 = current manufacturer, refused as well
            $result = $this->api('patch', '/api/v1/products/346', ['manufacturer_id' => $value, 'name' => 'Neuer Name']);
            $this->assertResponseCode(422);
            $this->assertStringContainsString('manufacturer_id cannot be changed', $result['error']['message']);
            $this->assertStringContainsString('POST /products (template_id, manufacturer_id)', $result['error']['message']);
        }
        $this->api('patch', '/api/v1/products/346?dry_run=1', ['manufacturer_id' => 4]);
        $this->assertResponseCode(422);
        $product = $this->api('get', '/api/v1/products/346');
        $this->assertSame(5, $product['manufacturer']['id']);
        $this->assertNotSame('Neuer Name', $product['name']);
        $this->assertSame($logsBefore, $this->getTableLocator()->get('ActionLogs')->find()->count());
    }

    public function testCopyToOtherManufacturerAndSetOldProductOffline(): void
    {
        // the intended way instead of changing the manufacturer: copy with the new manufacturer, old product offline
        $old = $this->api('get', '/api/v1/products/346');
        $this->assertSame(5, $old['manufacturer']['id']);
        $result = $this->api('post', '/api/v1/products', ['template_id' => 346, 'manufacturer_id' => 4, 'name' => $old['name'], 'gross_price' => $old['gross_price']]);
        $this->assertResponseCode(201);
        $copy = $result['product'];
        $this->assertNotSame(346, $copy['id']);
        $this->assertSame(4, $copy['manufacturer']['id']);
        $this->assertSame($old['name'], $copy['name']);
        $this->assertSame($old['tax_rate'], $copy['tax_rate']);
        $this->assertSame($old['category_ids'], $copy['category_ids']);
        $this->assertSame(0, $copy['active']);

        $this->api('patch', '/api/v1/products/346', ['active' => 0]);
        $this->assertResponseOk();
        $this->api('patch', '/api/v1/products/' . $copy['id'], ['active' => 1]);
        $this->assertResponseOk();
        $this->assertSame(0, $this->api('get', '/api/v1/products/346')['active']);
        $this->assertSame(5, $this->api('get', '/api/v1/products/346')['manufacturer']['id']);
        $this->assertSame(1, $this->api('get', '/api/v1/products/' . $copy['id'])['active']);
    }

    public function testZeroTaxRateCanBeSet(): void
    {
        $result = $this->api('patch', '/api/v1/products/346', ['tax_rate' => 0]);
        $this->assertResponseOk();
        $this->assertSame(0.0, $result['product']['tax_rate']);
        $this->api('patch', '/api/v1/products/346', ['tax_rate' => 7]);
        $this->assertResponseCode(422);
    }

    public function testCreateNeedsWritePermission(): void
    {
        $this->permissions([P::API_PRODUCTS_READ]);
        $this->api('post', '/api/v1/products', ['manufacturer_id' => 5, 'name' => 'Test', 'gross_price' => 1]);
        $this->assertResponseCode(403);
        $this->api('post', '/api/v1/products/346/attributes', ['attribute_name_id' => 35, 'gross_price' => 1]);
        $this->assertResponseCode(403);
    }

    public function testCreateProductDryRunSavesNothing(): void
    {
        $before = $this->productCount();
        $result = $this->api('post', '/api/v1/products?dry_run=1', [
            'manufacturer_id' => 5, 'name' => 'Rote Rüben', 'gross_price' => 2.5, 'tax_rate' => 10, 'category_ids' => [16],
        ]);
        $this->assertResponseOk();
        $this->assertTrue($result['dry_run']);
        $this->assertSame('Rote Rüben', $result['product']['name']);
        $this->assertSame(0, $result['product']['active']);
        $this->assertSame(10.0, $result['product']['tax_rate']);
        $this->assertSame(2.5, $result['product']['gross_price']);
        $this->assertSame([16], $result['product']['category_ids']);
        $this->assertSame($before, $this->productCount());
    }

    public function testCreateProduct(): void
    {
        $result = $this->api('post', '/api/v1/products', [
            'manufacturer_id' => 5, 'name' => 'Rote <b>Rüben</b> & Kren', 'gross_price' => 2.5, 'tax_rate' => 10,
            'category_ids' => [16], 'deposit' => 0.3, 'unity' => 'ca. 1 kg', 'always_available' => true,
            'description_short' => 'frisch <script>x</script>',
        ]);
        $this->assertResponseCode(201);
        $id = $result['id'];
        $this->assertIsInt($id);
        $product = $result['product'];
        $this->assertSame($id, $product['id']);
        $this->assertSame('Rote Rüben & Kren', $product['name']);
        $this->assertSame(0, $product['active'], 'new products start offline');
        $this->assertSame(5, $product['manufacturer']['id']);
        $this->assertSame(10.0, $product['tax_rate']);
        $this->assertEquals(2.5, $product['gross_price']);
        $this->assertEquals(0.3, $product['deposit']);
        $this->assertSame('ca. 1 kg', $product['unity']);
        $this->assertSame([16], $product['category_ids']);
        $this->assertTrue($product['always_available']);
        $this->assertSame(0, $product['quantity']);
        $this->assertNull($product['price_per_unit']);
        $this->assertStringNotContainsString('script', $product['description_short']);
        $this->assertSame(2, $this->getTableLocator()->get('CategoryProducts')->find()->where(['id_product' => $id])->count());

        $log = $this->lastLog('product_added_via_api');
        $this->assertStringContainsString('API (test): <b>Rote Rüben &amp; Kren</b> (Demo Gemüse-Hersteller, ID ' . $id . '): neu angelegt (offline)', $log);
        $this->assertStringContainsString('Kategorien: Fleischprodukte', $log);
        $this->assertStringContainsString('Pfand: 0,30', $log);

        // and can be changed like every other product
        $this->api('patch', '/api/v1/products/' . $id, ['active' => 1]);
        $this->assertResponseOk();
    }

    public function testCreateProductFromTemplate(): void
    {
        // Forelle: Demo Fleisch-Hersteller, 10 %, Fleischprodukte, price per 100 g, approx. 350 g
        $products = $this->getTableLocator()->get('Products');
        $products->updateAll(['delivery_rhythm_type' => 'week', 'delivery_rhythm_count' => 2, 'delivery_rhythm_first_delivery_day' => '2026-12-11', 'unity' => 'Stück'], ['id_product' => 347]);
        $products->changeDeposit([[347 => 0.5]]);
        $template = $this->api('get', '/api/v1/products/347');

        $result = $this->api('post', '/api/v1/products', ['template_id' => 347, 'name' => 'Forelle geräuchert', 'gross_price' => 7]);
        $this->assertResponseCode(201);
        $product = $result['product'];
        $this->assertSame(0, $product['active']);
        $this->assertSame(4, $product['manufacturer']['id']);
        $this->assertSame($template['tax_rate'], $product['tax_rate']);
        $this->assertSame($template['category_ids'], $product['category_ids']);
        $this->assertSame('Stück', $product['unity']);
        $this->assertEquals($template['deposit'], $product['deposit']);
        $this->assertSame($template['delivery_rhythm'], $product['delivery_rhythm']);
        $this->assertSame(2, $product['delivery_rhythm']['count']);
        $this->assertEquals(7.0, $product['gross_price']);
        // price per unit settings of the template, the price itself from the new gross price
        $this->assertTrue($product['price_per_unit']['enabled']);
        $this->assertSame('g', $product['price_per_unit']['name']);
        $this->assertSame(100, $product['price_per_unit']['amount']);
        $this->assertEquals(350, $product['price_per_unit']['quantity_in_units']);
        $this->assertEquals(2.0, $product['price_per_unit']['price_incl_per_unit']);
        $this->assertStringContainsString('Vorlage: Forelle (ID 347)', $this->lastLog('product_added_via_api'));

        // explicit values win over the template
        $result = $this->api('post', '/api/v1/products', [
            'template_id' => 347, 'name' => 'Saibling', 'manufacturer_id' => 5, 'tax_rate' => 20, 'category_ids' => [],
            'deposit' => 0, 'price_per_unit' => ['price_incl_per_unit' => 30, 'name' => 'kg', 'amount' => 1, 'quantity_in_units' => 0.4],
        ]);
        $this->assertResponseCode(201);
        $product = $result['product'];
        $this->assertSame(5, $product['manufacturer']['id']);
        $this->assertSame(20.0, $product['tax_rate']);
        $this->assertSame([], $product['category_ids']);
        $this->assertEquals(0, $product['deposit']);
        $this->assertEquals(12.0, $product['gross_price']); // 30 €/kg * 0.4 kg
        $this->assertSame('kg', $product['price_per_unit']['name']);

        // no price per unit although the template has one
        $result = $this->api('post', '/api/v1/products', ['template_id' => 347, 'name' => 'Forellenfilet', 'gross_price' => 5, 'price_per_unit' => null]);
        $this->assertResponseCode(201);
        $this->assertNull($result['product']['price_per_unit']);
    }

    public function testCreateProductFromVariantTemplate(): void
    {
        // Rindfleisch, variant 0,5 kg: price per kg, approx. 0.5 kg
        $result = $this->api('post', '/api/v1/products', ['template_id' => '348-11', 'name' => 'Rinderfaschiertes', 'gross_price' => 12]);
        $this->assertResponseCode(201);
        $product = $result['product'];
        $this->assertSame([], $product['attributes'], 'the new product has no variants');
        $this->assertSame([16], $product['category_ids']);
        $this->assertSame('kg', $product['price_per_unit']['name']);
        $this->assertEquals(24.0, $product['price_per_unit']['price_incl_per_unit']);

        $this->api('post', '/api/v1/products', ['template_id' => '348-99', 'name' => 'X', 'gross_price' => 1]);
        $this->assertResponseCode(422);
    }

    public function testCreateProductIsValidated(): void
    {
        $before = $this->productCount();
        $cases = [
            ['name' => 'Ohne Produzent', 'gross_price' => 1],
            ['manufacturer_id' => 5, 'gross_price' => 1],
            ['manufacturer_id' => 5, 'name' => 'X', 'gross_price' => 1], // too short
            ['manufacturer_id' => 9999, 'name' => 'Test', 'gross_price' => 1],
            ['manufacturer_id' => 5, 'name' => 'Test'],
            ['manufacturer_id' => 5, 'name' => 'Test', 'gross_price' => -1],
            ['manufacturer_id' => 5, 'name' => 'Test', 'gross_price' => 1, 'tax_rate' => 7],
            ['manufacturer_id' => 5, 'name' => 'Test', 'gross_price' => 1, 'category_ids' => [9999]],
            ['manufacturer_id' => 5, 'name' => 'Test', 'gross_price' => 1, 'active' => 1],
            ['manufacturer_id' => 5, 'name' => 'Test', 'gross_price' => 1, 'quantity' => 1.5],
            ['template_id' => 999999, 'name' => 'Test', 'gross_price' => 1],
            ['template_id' => 'abc', 'name' => 'Test', 'gross_price' => 1],
            ['manufacturer_id' => 5, 'name' => 'Test', 'price_per_unit' => ['price_incl_per_unit' => 10, 'name' => 'Stück', 'quantity_in_units' => 1]],
            ['manufacturer_id' => 5, 'name' => 'Test', 'price_per_unit' => ['price_incl_per_unit' => 10, 'name' => 'kg']],
            ['manufacturer_id' => 5, 'name' => 'Test', 'price_per_unit' => ['name' => 'kg', 'quantity_in_units' => 1]],
            ['manufacturer_id' => 5, 'name' => 'Test', 'price_per_unit' => ['price_incl_per_unit' => 10, 'quantity_in_units' => 1, 'preis' => 1]],
        ];
        foreach ($cases as $i => $body) {
            $this->api('post', '/api/v1/products', $body);
            $this->assertResponseCode(422, 'case ' . $i . ': ' . json_encode($body));
        }
        $this->assertSame($before, $this->productCount());
    }

    public function testCreateProductPricedByWeight(): void
    {
        $result = $this->api('post', '/api/v1/products', [
            'manufacturer_id' => 5, 'name' => 'Bergkäse', 'tax_rate' => 10, 'quantity' => 3,
            'price_per_unit' => ['price_incl_per_unit' => 28.9, 'name' => 'kg', 'quantity_in_units' => 0.25, 'use_weight_as_amount' => true],
        ]);
        $this->assertResponseCode(201);
        $product = $result['product'];
        $this->assertEquals(7.23, $product['gross_price']); // 28.90 €/kg * 0.25 kg, rounded
        $this->assertTrue($product['price_per_unit']['enabled']);
        $this->assertSame('kg', $product['price_per_unit']['name']);
        $this->assertSame(3, $product['quantity'], 'not a stock product: counted in pieces');
        $this->assertNull($product['quantity_unit']);
    }

    public function testAddVariantByAttributeId(): void
    {
        $dry = $this->api('post', '/api/v1/products/346/attributes?dry_run=1', ['attribute_name_id' => 35, 'gross_price' => 4.2, 'deposit' => 0.5]);
        $this->assertResponseOk();
        $this->assertTrue($dry['dry_run']);
        $this->assertSame('1 kg', $dry['attribute']['name']);
        $this->assertTrue($dry['attribute']['first_variant']);
        $this->assertSame([], $this->api('get', '/api/v1/products/346')['attributes']);

        $result = $this->api('post', '/api/v1/products/346/attributes', ['attribute_name_id' => 35, 'gross_price' => 4.2, 'deposit' => 0.5, 'quantity' => 3]);
        $this->assertResponseCode(201);
        $this->assertSame(346, $result['product_id']);
        $this->assertSame('346-' . $result['attribute_id'], $result['id']);
        $variant = $result['attribute'];
        $this->assertSame($result['attribute_id'], $variant['attribute_id']);
        $this->assertSame('1 kg', $variant['name']);
        $this->assertSame(35, $variant['attribute_name_id']);
        $this->assertEquals(4.2, $variant['gross_price']);
        $this->assertEquals(0.5, $variant['deposit']);
        $this->assertSame(3, $variant['quantity']);
        $this->assertCount(1, $result['product']['attributes']);
        $log = $this->lastLog('product_attribute_added_via_api');
        $this->assertStringContainsString('<b>Artischocke : 1 kg</b>', $log);
        $this->assertStringContainsString('ID ' . $result['id'] . '): Variante neu angelegt', $log);

        // the same variant name twice is refused
        $this->api('post', '/api/v1/products/346/attributes', ['attribute_name_id' => 35, 'gross_price' => 1]);
        $this->assertResponseCode(422);

        // a second variant, then it can be changed with PATCH
        $second = $this->api('post', '/api/v1/products/346/attributes', ['attribute_name' => '0,5 kg', 'gross_price' => 2.3]);
        $this->assertResponseCode(201);
        $this->assertSame(36, $second['attribute']['attribute_name_id']);
        $this->assertCount(2, $second['product']['attributes']);
        $this->api('patch', '/api/v1/products/346/attributes/' . $second['attribute_id'], ['gross_price' => 2.4]);
        $this->assertResponseOk();
    }

    public function testAddVariantWithNewNameAndTemplate(): void
    {
        $attributes = $this->getTableLocator()->get('Attributes');
        $dry = $this->api('post', '/api/v1/products/348/attributes?dry_run=1', ['attribute_name' => '2 kg', 'template_id' => '348-12', 'gross_price' => 15]);
        $this->assertResponseOk();
        $this->assertTrue($dry['attribute']['attribute_name_created']);
        $this->assertSame(0, $attributes->find()->where(['name' => '2 kg'])->count());

        // Rindfleisch, variant with price per 500 g, approx. 300 g
        $result = $this->api('post', '/api/v1/products/348/attributes', ['attribute_name' => '2 kg', 'template_id' => '348-12', 'gross_price' => 15]);
        $this->assertResponseCode(201);
        $this->assertSame(1, $attributes->find()->where(['name' => '2 kg'])->count());
        $variant = $result['attribute'];
        $this->assertSame('2 kg', $variant['name']);
        $this->assertSame('g', $variant['price_per_unit']['name']);
        $this->assertSame(500, $variant['price_per_unit']['amount']);
        $this->assertEquals(25.0, $variant['price_per_unit']['price_incl_per_unit']);
        $this->assertCount(3, $result['product']['attributes']);
        $this->assertStringContainsString('2 kg', $this->lastLog('attribute_added'));
    }

    public function testAddVariantIsValidated(): void
    {
        $this->api('post', '/api/v1/products/999999/attributes', ['attribute_name_id' => 35, 'gross_price' => 1]);
        $this->assertResponseCode(404);
        $cases = [
            ['gross_price' => 1],
            ['attribute_name_id' => 35, 'attribute_name' => '1 kg', 'gross_price' => 1],
            ['attribute_name_id' => 9999, 'gross_price' => 1],
            ['attribute_name_id' => 35],
            ['attribute_name_id' => 35, 'gross_price' => 1, 'name' => 'x'],
            ['attribute_name_id' => 35, 'gross_price' => 1, 'template_id' => '1-1'],
        ];
        foreach ($cases as $i => $body) {
            $this->api('post', '/api/v1/products/346/attributes', $body);
            $this->assertResponseCode(422, 'case ' . $i . ': ' . json_encode($body));
        }
        $this->assertSame([], $this->api('get', '/api/v1/products/346')['attributes']);
    }
}
