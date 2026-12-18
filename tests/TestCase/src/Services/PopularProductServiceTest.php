<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services;

use App\Services\PopularProductService;
use App\Test\Fixture\ProductsFixture;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use App\Test\TestCase\Traits\LoginTrait;
use Cake\Cache\Cache;
use Cake\I18n\Date;

/**
 * Kennzeichen "Beliebt": manuelle Markierung mit Zeitraum, Auswertung "Gerade beliebt", Vorrang der manuellen Auswahl
 * und Admin (einzeln / markierte Produkte).
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class PopularProductServiceTest extends AppCakeTestCase
{

    use AppIntegrationTestTrait;
    use LoginTrait;

    private const CHARD = ProductsFixture::ID_CHARD;
    private const GARLIC = ProductsFixture::ID_GARLIC;
    private const TROUT = ProductsFixture::ID_TROUT;
    private const ARTICHOKE = ProductsFixture::ID_ARTICHOKE;

    private function setManual(int $productId, bool $popular, ?string $from = null, ?string $to = null): void
    {
        $this->getTableLocator()->get('Products')->updateAll([
            'popular_manual' => $popular,
            'popular_from' => $from,
            'popular_to' => $to,
        ], ['id_product' => $productId]);
        Cache::clearAll();
    }

    /**
     * @param array<int, int> $customerCountByProductId
     */
    private function setAnalysis(array $customerCountByProductId): void
    {
        $connection = $this->getTableLocator()->get('ProductPopularity')->getConnection();
        $connection->execute('DELETE FROM fcs_product_popularity');
        foreach ($customerCountByProductId as $productId => $customerCount) {
            $connection->insert('fcs_product_popularity', ['id_product' => $productId, 'customer_count' => $customerCount]);
        }
    }

    public function testManualPeriodBeforeInAndAfter(): void
    {
        $from = new Date('2026-12-10');
        $to = new Date('2026-12-20');

        $this->assertFalse(PopularProductService::isManualActive(true, $from, $to, new Date('2026-12-09')), 'vor dem Zeitraum');
        $this->assertTrue(PopularProductService::isManualActive(true, $from, $to, new Date('2026-12-10')), 'erster Tag');
        $this->assertTrue(PopularProductService::isManualActive(true, $from, $to, new Date('2026-12-15')), 'im Zeitraum');
        $this->assertTrue(PopularProductService::isManualActive(true, $from, $to, new Date('2026-12-20')), 'letzter Tag');
        $this->assertFalse(PopularProductService::isManualActive(true, $from, $to, new Date('2026-12-21')), 'nach dem Zeitraum');

        // leer = unbefristet, ohne Markierung nie
        $this->assertTrue(PopularProductService::isManualActive(true, null, null, new Date('2030-01-01')));
        $this->assertTrue(PopularProductService::isManualActive(true, null, $to, new Date('2020-01-01')));
        $this->assertTrue(PopularProductService::isManualActive(true, $from, null, new Date('2030-01-01')));
        $this->assertFalse(PopularProductService::isManualActive(false, null, null, new Date('2026-12-15')));
    }

    public function testManualPeriodIsUsedForProductsAndQuery(): void
    {
        $this->setAnalysis([]);
        $this->setManual(self::CHARD, true, '2026-12-10', '2026-12-20');
        $this->setManual(self::GARLIC, true);
        $service = new PopularProductService();

        $this->assertSame([self::GARLIC], $service->getManualProductIds(new Date('2026-12-09')));
        $this->assertEqualsCanonicalizing([self::CHARD, self::GARLIC], $service->getManualProductIds(new Date('2026-12-15')));
        $this->assertSame([self::GARLIC], $service->getManualProductIds(new Date('2026-12-21')));

        $chard = $this->getTableLocator()->get('Products')->get(self::CHARD);
        $this->assertFalse($service->isPopular($chard, [], new Date('2026-12-09')));
        $this->assertTrue($service->isPopular($chard, [], new Date('2026-12-15')));
        $this->assertFalse($service->isPopular($chard, [], new Date('2026-12-21')));
        $this->assertSame('planned', PopularProductService::getManualStatus($chard, new Date('2026-12-09')));
        $this->assertSame('active', PopularProductService::getManualStatus($chard, new Date('2026-12-15')));
        $this->assertSame('expired', PopularProductService::getManualStatus($chard, new Date('2026-12-21')));
    }

    public function testProductIsPopularByAnalysisOrManual(): void
    {
        $this->setAnalysis([self::TROUT => 5]);
        $this->setManual(self::ARTICHOKE, true);
        $service = new PopularProductService();
        $productsTable = $this->getTableLocator()->get('Products');

        $this->assertTrue($service->isPopular($productsTable->get(self::TROUT)), 'aus der Auswertung');
        $this->assertTrue($service->isPopular($productsTable->get(self::ARTICHOKE)), 'manuell');
        $this->assertFalse($service->isPopular($productsTable->get(self::GARLIC)));
    }

    public function testExpiredManualMarkFallsBackToAnalysis(): void
    {
        $this->setAnalysis([self::TROUT => 5]);
        $this->setManual(self::TROUT, true, '2020-01-01', '2020-01-31');
        $service = new PopularProductService();

        $this->assertTrue($service->isPopular($this->getTableLocator()->get('Products')->get(self::TROUT)));
        $this->assertSame([], $service->getManualProductIds());
    }

    public function testManualSelectionHasPrecedence(): void
    {
        // Auswertung: TROUT vor GARLIC; manuell: ARTICHOKE (nicht in der Auswertung) und GARLIC
        $this->setAnalysis([self::TROUT => 9, self::GARLIC => 4]);
        $this->setManual(self::ARTICHOKE, true);
        $this->setManual(self::GARLIC, true);

        $ids = (new PopularProductService())->getPopularProductIds();

        // manuell markierte zuerst, jedes Produkt nur einmal
        $this->assertCount(3, $ids);
        $this->assertEqualsCanonicalizing([self::ARTICHOKE, self::GARLIC], array_slice($ids, 0, 2));
        $this->assertSame(self::TROUT, $ids[2]);
    }

    public function testAnalysisIsLimited(): void
    {
        $counts = [];
        $productIds = $this->getTableLocator()->get('Products')->find()->select(['id_product'])->limit(PopularProductService::ANALYSIS_LIMIT + 3)->all()->extract('id_product')->toList();
        foreach ($productIds as $index => $productId) {
            $counts[(int) $productId] = 100 - $index;
        }
        $this->setAnalysis($counts);

        $this->assertCount(min(count($productIds), PopularProductService::ANALYSIS_LIMIT), (new PopularProductService())->getAnalysisProductIds());
    }

    public function testCatalogMarksPopularProducts(): void
    {
        $this->setAnalysis([]);
        $this->setManual(self::ARTICHOKE, true);
        $this->changeConfiguration('FCS_SHOW_PRODUCTS_FOR_GUESTS', 1);

        $catalogService = new \App\Services\CatalogService();
        $products = $catalogService->prepareProducts($catalogService->getProducts(\Cake\Core\Configure::read('app.categoryAllProducts'), false, '', self::ARTICHOKE));
        $this->assertTrue($products[0]->is_popular);

        $products = $catalogService->prepareProducts($catalogService->getProducts(\Cake\Core\Configure::read('app.categoryAllProducts'), false, '', self::TROUT));
        $this->assertFalse($products[0]->is_popular);
    }

    public function testEditPopularForSelectedProducts(): void
    {
        $this->loginAsAdmin();
        $this->ajaxPost('/admin/products/editPopular/', [
            'productIds' => [self::ARTICHOKE, self::TROUT],
            'popularFrom' => '2026-12-10',
            'popularTo' => '24.12.2026',
        ]);
        $this->assertJsonOk();

        $productsTable = $this->getTableLocator()->get('Products');
        foreach ([self::ARTICHOKE, self::TROUT] as $productId) {
            $product = $productsTable->get($productId);
            $this->assertTrue((bool) $product->popular_manual);
            $this->assertSame('2026-12-10', $product->popular_from->format('Y-m-d'));
            $this->assertSame('2026-12-24', $product->popular_to->format('Y-m-d'));
        }
        $actionLog = $this->getTableLocator()->get('ActionLogs')->find()->where(['type' => 'product_popular_changed'])->first();
        $this->assertNotNull($actionLog);
        $this->assertStringContainsString('2 Produkte', $actionLog->text);

        // ohne Daten: unbefristet
        $this->ajaxPost('/admin/products/editPopular/', ['productIds' => [self::GARLIC]]);
        $this->assertJsonOk();
        $garlic = $productsTable->get(self::GARLIC);
        $this->assertTrue((bool) $garlic->popular_manual);
        $this->assertNull($garlic->popular_from);
        $this->assertNull($garlic->popular_to);

        // entfernen
        $this->ajaxPost('/admin/products/editPopular/', ['productIds' => [self::TROUT], 'end' => 1]);
        $this->assertJsonOk();
        $trout = $productsTable->get(self::TROUT);
        $this->assertFalse((bool) $trout->popular_manual);
        $this->assertNull($trout->popular_from);
        $this->assertNull($trout->popular_to);
        $this->assertNotNull($this->getTableLocator()->get('ActionLogs')->find()->where(['type' => 'product_popular_ended'])->first());
    }

    public function testEditPopularKeepsPeriodsForMixedSelection(): void
    {
        $this->loginAsAdmin();
        $this->setManual(self::ARTICHOKE, true, '2026-12-10', '2026-12-20');
        $this->setManual(self::TROUT, true, '2026-12-01', '2026-12-05');
        $productsTable = $this->getTableLocator()->get('Products');

        // leere Felder: jeder Zeitraum bleibt
        $this->ajaxPost('/admin/products/editPopular/', [
            'productIds' => [self::ARTICHOKE, self::TROUT],
            'popularFrom' => '',
            'popularTo' => '',
            'keepPeriods' => 1,
        ]);
        $this->assertJsonOk();
        $artichoke = $productsTable->get(self::ARTICHOKE);
        $this->assertSame('2026-12-10', $artichoke->popular_from->format('Y-m-d'));
        $this->assertSame('2026-12-20', $artichoke->popular_to->format('Y-m-d'));
        $trout = $productsTable->get(self::TROUT);
        $this->assertSame('2026-12-01', $trout->popular_from->format('Y-m-d'));
        $this->assertSame('2026-12-05', $trout->popular_to->format('Y-m-d'));

        // ausgefülltes Feld gilt für alle, das leere bleibt beim jeweiligen Produkt
        $this->ajaxPost('/admin/products/editPopular/', [
            'productIds' => [self::ARTICHOKE, self::TROUT],
            'popularFrom' => '',
            'popularTo' => '24.12.2026',
            'keepPeriods' => 1,
        ]);
        $this->assertJsonOk();
        $artichoke = $productsTable->get(self::ARTICHOKE);
        $this->assertSame('2026-12-10', $artichoke->popular_from->format('Y-m-d'));
        $this->assertSame('2026-12-24', $artichoke->popular_to->format('Y-m-d'));
        $trout = $productsTable->get(self::TROUT);
        $this->assertSame('2026-12-01', $trout->popular_from->format('Y-m-d'));
        $this->assertSame('2026-12-24', $trout->popular_to->format('Y-m-d'));
    }

    public function testEditPopularValidation(): void
    {
        $this->loginAsSuperadmin();
        foreach ([
            ['popularFrom' => '2026-12-20', 'popularTo' => '2026-12-10'],
            ['popularFrom' => '31.02.2026', 'popularTo' => ''],
        ] as $data) {
            $this->ajaxPost('/admin/products/editPopular/', ['productIds' => [self::ARTICHOKE]] + $data);
            $this->assertJsonError();
        }
        $this->ajaxPost('/admin/products/editPopular/', ['productIds' => [999999]]);
        $this->assertJsonError();
        $this->assertFalse((bool) $this->getTableLocator()->get('Products')->get(self::ARTICHOKE)->popular_manual);
    }

    public function testEditPopularNotAllowedForManufacturer(): void
    {
        $this->loginAsVegetableManufacturer();
        $this->ajaxPost('/admin/products/editPopular/', ['productIds' => [self::ARTICHOKE]]);
        $this->assertAccessDeniedFlashMessage();
        $this->assertFalse((bool) $this->getTableLocator()->get('Products')->get(self::ARTICHOKE)->popular_manual);
    }

}
