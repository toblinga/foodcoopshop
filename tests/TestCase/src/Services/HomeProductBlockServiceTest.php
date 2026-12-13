<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services;

use App\Model\Entity\Block;
use App\Services\HomeProductBlockService;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use App\Test\TestCase\Traits\LoginTrait;
use Cake\Cache\Cache;
use Cake\Core\Configure;

/**
 * Startseiten-Blockart "Produkte": Quelle Beliebt/Neu, Fallback mit zufälligen Produkten (0, 2 und 8 Treffer)
 * und Anzeige auf der Startseite.
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class HomeProductBlockServiceTest extends AppCakeTestCase
{

    use AppIntegrationTestTrait;
    use LoginTrait;

    public function setUp(): void
    {
        parent::setUp();
        // CatalogService liest die Identität aus dem Request (ohne Request schlägt der Test allein fehl)
        $this->setDummyRequest();
        // keine Treffer aus der Auswertung, nur manuell markierte Produkte zählen
        $this->getTableLocator()->get('ProductPopularity')->getConnection()->execute('DELETE FROM fcs_product_popularity');
        $this->getTableLocator()->get('Products')->updateAll(['popular_manual' => false], ['1 = 1']);
        Cache::clearAll();
    }

    /**
     * IDs der Produkte, die der Katalog gerade zeigt.
     *
     * @return list<int>
     */
    private function getCatalogProductIds(): array
    {
        $products = (new \App\Services\CatalogService())->getProducts(Configure::read('app.categoryAllProducts'));
        return array_map(fn($product) => (int) $product->id_product, $products);
    }

    /**
     * @param list<int> $productIds
     */
    private function markPopular(array $productIds): void
    {
        $this->getTableLocator()->get('Products')->updateAll(['popular_manual' => true], ['id_product IN' => $productIds]);
        Cache::clearAll();
    }

    /**
     * @param list<\App\Model\Entity\Product> $products
     * @return list<int>
     */
    private function getIds(array $products): array
    {
        return array_map(fn($product) => (int) $product->id_product, $products);
    }

    public function testFallbackWithoutHits(): void
    {
        $catalogProductIds = $this->getCatalogProductIds();
        $this->assertGreaterThanOrEqual(HomeProductBlockService::MAX_PRODUCTS, count($catalogProductIds), 'Fixture braucht genug Produkte');

        $products = (new HomeProductBlockService())->getProducts(Block::PRODUCT_SOURCE_POPULAR);

        // keine beliebten Produkte: 6 zufällige, online und bestellbar, ohne Doppelte
        $ids = $this->getIds($products);
        $this->assertCount(HomeProductBlockService::MAX_PRODUCTS, $ids);
        $this->assertSame($ids, array_values(array_unique($ids)));
        $this->assertSame([], array_diff($ids, $catalogProductIds));
    }

    public function testFillUpWithTwoHits(): void
    {
        $catalogProductIds = $this->getCatalogProductIds();
        $popularIds = array_slice($catalogProductIds, 0, 2);
        $this->markPopular($popularIds);

        $products = (new HomeProductBlockService())->getProducts(Block::PRODUCT_SOURCE_POPULAR);

        // 2 Treffer zuerst, mit zufälligen auf 4 aufgefüllt
        $ids = $this->getIds($products);
        $this->assertCount(HomeProductBlockService::MIN_PRODUCTS, $ids);
        $this->assertEqualsCanonicalizing($popularIds, array_slice($ids, 0, 2));
        $this->assertSame($ids, array_values(array_unique($ids)));
        $this->assertTrue($products[0]->is_popular);
    }

    public function testLimitWithEightHits(): void
    {
        $catalogProductIds = $this->getCatalogProductIds();
        $this->assertGreaterThanOrEqual(8, count($catalogProductIds), 'Fixture braucht 8 Produkte');
        $popularIds = array_slice($catalogProductIds, 0, 8);
        $this->markPopular($popularIds);

        $products = (new HomeProductBlockService())->getProducts(Block::PRODUCT_SOURCE_POPULAR);

        // höchstens 6, alle aus den Treffern, keine zufälligen
        $ids = $this->getIds($products);
        $this->assertCount(HomeProductBlockService::MAX_PRODUCTS, $ids);
        $this->assertSame([], array_diff($ids, $popularIds));
    }

    public function testCompleteKeepsOrderAndAvoidsDuplicates(): void
    {
        $service = new HomeProductBlockService();
        $productsTable = $this->getTableLocator()->get('Products');
        $catalogProductIds = $this->getCatalogProductIds();
        $first = $productsTable->get($catalogProductIds[0]);

        $ids = $this->getIds($service->complete([$first]));
        $this->assertCount(HomeProductBlockService::MIN_PRODUCTS, $ids);
        $this->assertSame((int) $first->id_product, $ids[0]);
        $this->assertSame($ids, array_values(array_unique($ids)));
    }

    public function testProductBlockOnHomePage(): void
    {
        $this->markPopular(array_slice($this->getCatalogProductIds(), 0, 2));
        $blocksTable = $this->getTableLocator()->get('Blocks');
        $block = $blocksTable->newEntity([
            'type' => Block::TYPE_PRODUCTS,
            'product_source' => Block::PRODUCT_SOURCE_POPULAR,
            'heading' => 'Gerade beliebt bei uns',
            'image_position' => Block::IMAGE_POSITION_LEFT,
            'position' => 0,
            'active' => 1,
            'visibility' => Block::VISIBILITY_BOTH,
        ]);
        $this->assertFalse($block->hasErrors(), json_encode($block->getErrors()));
        $blocksTable->saveOrFail($block);

        $this->loginAsCustomer();
        $this->get('/');

        $this->assertResponseOk();
        $this->assertResponseContains('home-block-products');
        $this->assertResponseContains('Gerade beliebt bei uns');
        $this->assertResponseContains('product-slider-card');
        $this->assertResponseContains('image-badge-popular');
    }

    public function testProductBlockNeedsValidSource(): void
    {
        $block = $this->getTableLocator()->get('Blocks')->newEntity([
            'type' => Block::TYPE_PRODUCTS,
            'product_source' => 'something',
            'image_position' => Block::IMAGE_POSITION_LEFT,
            'position' => 0,
        ]);
        $this->assertTrue($block->hasErrors());
        $this->assertArrayHasKey('product_source', $block->getErrors());
    }

}
