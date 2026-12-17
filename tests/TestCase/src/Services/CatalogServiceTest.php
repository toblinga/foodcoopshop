<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 4.1.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @author        Mario Rothauer <office@foodcoopshop.com>
 * @copyright     Copyright (c) Mario Rothauer, https://www.rothauer-it.com
 * @link          https://www.foodcoopshop.com
 */

use App\Services\CatalogService;
use App\Test\TestCase\AppCakeTestCase;
use Cake\Core\Configure;
use Cake\ORM\TableRegistry;
use App\Test\Fixture\ProductsFixture;

class CatalogServiceTest extends AppCakeTestCase
{

    public function testGetBarcodeWeight(): void
    {
        $this->setDummyRequest();
        $catalogService = new CatalogService();

        $barcode = '2712345000235';
        $this->assertEquals(0.023, $catalogService->getBarcodeWeight($barcode));

        $barcode = '2112345001234';
        $this->assertEquals(0.123, $catalogService->getBarcodeWeight($barcode));

    }

    public function testGetProductsWithShowOnlyProductsForNextWeekDisabled(): void
    {
        $this->setDummyRequest();
        $catalogService = new CatalogService();
        $products = $catalogService->getProducts(Configure::read('app.categoryAllProducts'));
        $this->assertCount(14, $products);
    }

    public function testGetProductsWithShowOnlyProductsForNextWeekEnabled(): void
    {

        $this->changeConfiguration('FCS_SHOW_ONLY_PRODUCTS_FOR_NEXT_WEEK_FILTER_ENABLED', 1);
        $this->loginAsSuperadmin();
        $this->changeProductDeliveryRhythm(60, '1-week', '2100-01-15');

        $this->setDummyRequest();
        $this->loginAsCustomer();
        $catalogService = new CatalogService();
        $products = $catalogService->getProducts(Configure::read('app.categoryAllProducts'));
        $this->assertCount(13, $products);
    }

    public function testGetProductsByKeywordFindsVariantName(): void
    {
        $productsTable = TableRegistry::getTableLocator()->get('Products');
        $attributesTable = TableRegistry::getTableLocator()->get('Attributes');

        // name match "begins with" and "contains"
        $productsTable->updateAll(['name' => 'Vanillekipferl'], ['id_product' => ProductsFixture::ID_ARTICHOKE]);
        $productsTable->updateAll(['name' => 'Bourbon-Vanille'], ['id_product' => ProductsFixture::ID_GARLIC]);
        // match in description only
        $productsTable->updateAll(['description_short' => 'mit Vanille'], ['id_product' => ProductsFixture::ID_CHARD]);
        // match by variant name only: milk has one matching variant, beef and the stock product have several matching variants
        $attributesTable->updateAll(['name' => 'Vanille'], ['id_attribute' => 33]);
        $attributesTable->updateAll(['name' => '1 kg Vanille'], ['id_attribute' => 35]);
        $attributesTable->updateAll(['name' => '0,5 kg Vanille'], ['id_attribute' => 36]);

        $this->setDummyRequest();
        $catalogService = new CatalogService();
        $products = $catalogService->getProducts(Configure::read('app.categoryAllProducts'), false, 'vanille');
        $productIds = array_map(fn($product) => $product->id_product, $products);

        // every product only once, even with several matching variants
        $this->assertEquals(array_values(array_unique($productIds)), $productIds);

        // order: name begins with keyword, name contains keyword, variant name only (by name), rest (description)
        $this->assertEquals([
            ProductsFixture::ID_ARTICHOKE,
            ProductsFixture::ID_GARLIC,
            ProductsFixture::ID_STOCK_PRODUCT_WITH_ATTRIBUTES,
            ProductsFixture::ID_MILK,
            ProductsFixture::ID_BEEF,
            ProductsFixture::ID_CHARD,
        ], $productIds);
    }

    public function testGetProductsByKeywordFindsManufacturerName(): void
    {
        $manufacturersTable = TableRegistry::getTableLocator()->get('Manufacturers');
        $manufacturersTable->updateAll(['name' => 'Zaubermuehle'], ['name' => 'Demo Gemüse-Hersteller']);
        $manufacturerId = (int) $manufacturersTable->find()->select(['id_manufacturer'])->where(['name' => 'Zaubermuehle'])->firstOrFail()->id_manufacturer;

        $this->setDummyRequest();
        $catalogService = new CatalogService();
        $allProductIds = array_map(fn($product) => $product->id_product, $catalogService->getProducts(Configure::read('app.categoryAllProducts')));
        $manufacturerProductIds = array_values(array_intersect(
            $allProductIds,
            TableRegistry::getTableLocator()->get('Products')->find()->select(['id_product'])->where(['id_manufacturer' => $manufacturerId])->all()->extract('id_product')->toArray(),
        ));
        $this->assertNotEmpty($manufacturerProductIds);

        $products = $catalogService->getProducts(Configure::read('app.categoryAllProducts'), false, 'zaubermuehle');
        $productIds = array_map(fn($product) => $product->id_product, $products);
        $this->assertEqualsCanonicalizing($manufacturerProductIds, $productIds);
    }

    public function testGetProductsByKeywordWithoutVariantMatch(): void
    {
        $this->setDummyRequest();
        $catalogService = new CatalogService();
        $products = $catalogService->getProducts(Configure::read('app.categoryAllProducts'), false, 'vanille');
        $this->assertCount(0, $products);
    }

}
