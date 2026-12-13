<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services\ProductRecommendation;

use App\Model\Entity\OrderDetail;
use App\Services\ProductRecommendation\ProductRecommendationService as Service;
use App\Test\Fixture\ProductsFixture;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use App\Test\TestCase\Traits\LoginTrait;
use Cake\Cache\Cache;
use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\I18n\DateTime;

/**
 * Auswertung und Auswahl für "Dazu passt" (Fixture: Kundenkonten 87–93, Produkte siehe ProductsFixture).
 * Die Bestellungen werden je Test direkt angelegt, die Fixture-Bestellungen (2018) liegen außerhalb aller Zeiträume.
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class ProductRecommendationServiceTest extends AppCakeTestCase
{

    use AppIntegrationTestTrait;
    use ConsoleIntegrationTestTrait;
    use LoginTrait;

    private const MILK = ProductsFixture::ID_MILK;
    private const CHARD = ProductsFixture::ID_CHARD;
    private const GARLIC = ProductsFixture::ID_GARLIC;
    private const TROUT = ProductsFixture::ID_TROUT;

    public function setUp(): void
    {
        parent::setUp();
        $this->changeConfiguration(Service::SETTING_ENABLED, 1);
    }

    private function addOrderDetail(int $customerId, int $productId, string $pickupDay, DateTime $created): void
    {
        $this->getTableLocator()->get('OrderDetails')->getConnection()->insert('fcs_order_detail', [
            'product_id' => $productId,
            'product_attribute_id' => 0,
            'product_name' => 'Testprodukt',
            'product_amount' => 1,
            'total_price_tax_incl' => 1.00,
            'total_price_tax_excl' => 0.91,
            'tax_unit_amount' => 0.09,
            'tax_total_amount' => 0.09,
            'tax_rate' => 10.00,
            'deposit' => 0.00,
            'id_customer' => $customerId,
            'id_cart_product' => 0,
            'order_state' => OrderDetail::STATE_OPEN,
            'pickup_day' => $pickupDay,
            'shopping_price' => 'SP',
            'created' => $created->format('Y-m-d H:i:s'),
            'modified' => $created->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @param list<int> $customerIds
     * @param list<int> $productIds
     */
    private function addRecentOrder(array $customerIds, array $productIds, string $pickupDay = '2026-12-18'): void
    {
        foreach ($customerIds as $customerId) {
            foreach ($productIds as $productId) {
                $this->addOrderDetail($customerId, $productId, $pickupDay, DateTime::now()->subDays(2));
            }
        }
    }

    private function copurchaseCount(int $productId, int $relatedProductId): ?int
    {
        $row = $this->getTableLocator()->get('ProductCopurchase')->find()
            ->where(['id_product' => $productId, 'id_related_product' => $relatedProductId])
            ->disableHydration()
            ->first();
        return $row === null ? null : (int)$row['customer_count'];
    }

    private function setProductActive(int $productId, int $active): void
    {
        $this->getTableLocator()->get('Products')->updateAll(['active' => $active], ['id_product' => $productId]);
        Cache::clearAll();
    }

    private function setCustomerExcluded(int $customerId, bool $excluded): void
    {
        $this->getTableLocator()->get('Customers')->updateAll(
            ['exclude_from_recommendations' => (int)$excluded],
            ['id_customer' => $customerId],
        );
    }

    public function testRebuildCountsDistinctCustomersPerOrder(): void
    {
        // 87, 88, 89: MILK und CHARD in derselben Abholung; 91: doppelte Zeilen, zählt trotzdem einmal
        $this->addRecentOrder([87, 88, 89], [self::MILK, self::CHARD]);
        $this->addRecentOrder([91], [self::MILK, self::MILK, self::CHARD]);
        // 90: MILK und CHARD, aber in verschiedenen Abholungen, zählt nicht als Paar
        $this->addOrderDetail(90, self::MILK, '2026-12-18', DateTime::now()->subDays(2));
        $this->addOrderDetail(90, self::CHARD, '2026-12-25', DateTime::now()->subDays(2));

        $result = (new Service())->rebuild();

        $this->assertSame(4, $this->copurchaseCount(self::MILK, self::CHARD));
        $this->assertSame(4, $this->copurchaseCount(self::CHARD, self::MILK));
        $this->assertSame(2, $result['copurchase']);
    }

    public function testRebuildRespectsMinimumCustomers(): void
    {
        // nur 2 verschiedene Kund:innen: kein Vorschlag (Datenschutz, Standard 3)
        $this->addRecentOrder([92, 93], [self::TROUT, self::GARLIC]);
        (new Service())->rebuild();
        $this->assertNull($this->copurchaseCount(self::TROUT, self::GARLIC));

        // Einstellung auf 2 gesenkt: jetzt erscheint das Paar
        $this->changeConfiguration(Service::SETTING_MIN_CUSTOMERS, 2);
        (new Service())->rebuild();
        $this->assertSame(2, $this->copurchaseCount(self::TROUT, self::GARLIC));
    }

    public function testRebuildExcludesFlaggedAndDeletedCustomers(): void
    {
        $this->addRecentOrder([87, 88, 89, 91], [self::MILK, self::CHARD]);
        // Konto 999 existiert nicht (gelöscht): Bestellungen fließen nicht ein
        $this->addRecentOrder([999], [self::MILK, self::CHARD]);
        $this->setCustomerExcluded(91, true);

        (new Service())->rebuild();

        $this->assertSame(3, $this->copurchaseCount(self::MILK, self::CHARD));
    }

    public function testRebuildIgnoresStornoedOrderDetails(): void
    {
        $this->addRecentOrder([87, 88, 89], [self::MILK, self::CHARD]);
        $this->addRecentOrder([87, 88, 89], [self::MILK, self::GARLIC]);
        // Storno: Position wird physisch gelöscht, darf nicht mehr zählen
        $garlicOfCustomer89 = $this->getTableLocator()->get('OrderDetails')->find()
            ->where(['id_customer' => 89, 'product_id' => self::GARLIC])
            ->firstOrFail();
        $this->getTableLocator()->get('OrderDetails')->deleteOrderDetail($garlicOfCustomer89);

        (new Service())->rebuild();

        $this->assertSame(3, $this->copurchaseCount(self::MILK, self::CHARD));
        $this->assertNull($this->copurchaseCount(self::MILK, self::GARLIC));
    }

    public function testRebuildRespectsPeriods(): void
    {
        // Paar vor 7 Monaten: außerhalb des Zeitraums von 6 Monaten
        foreach ([87, 88, 89] as $customerId) {
            $this->addOrderDetail($customerId, self::TROUT, '2026-05-01', DateTime::now()->subMonths(7));
            $this->addOrderDetail($customerId, self::GARLIC, '2026-05-01', DateTime::now()->subMonths(7));
        }
        // Beliebtheit: 4 Wochen alt zählt nicht (3 Wochen), 1 Woche alt zählt
        foreach ([87, 88, 89] as $customerId) {
            $this->addOrderDetail($customerId, self::GARLIC, '2026-11-01', DateTime::now()->subWeeks(4));
        }
        foreach ([90, 91, 92] as $customerId) {
            $this->addOrderDetail($customerId, self::TROUT, '2026-12-03', DateTime::now()->subWeeks(1));
        }

        (new Service())->rebuild();

        $this->assertNull($this->copurchaseCount(self::TROUT, self::GARLIC));
        $popularity = [];
        foreach ($this->getTableLocator()->get('ProductPopularity')->find()->disableHydration()->all() as $row) {
            $popularity[(int)$row['id_product']] = (int)$row['customer_count'];
        }
        $this->assertSame(3, $popularity[self::TROUT] ?? null);
        $this->assertArrayNotHasKey(self::GARLIC, $popularity);
    }

    public function testSuggestionsOrderAndExclusionOfCurrentAndCartProducts(): void
    {
        $this->addRecentOrder([87, 88, 89, 91], [self::MILK, self::CHARD]);
        $this->addRecentOrder([87, 88, 89], [self::MILK, self::GARLIC]);
        // Konto 92 hat TROUT in zwei Abholungen bestellt (eigene Historie, ohne Zeitgrenze)
        $this->addOrderDetail(92, self::TROUT, '2025-03-03', DateTime::now()->subYears(1));
        $this->addOrderDetail(92, self::TROUT, '2025-03-10', DateTime::now()->subYears(1));
        (new Service())->rebuild();

        $suggestions = (new Service())->getSuggestions(self::MILK, 92, [self::GARLIC]);

        $this->assertCount(2, $suggestions);
        $this->assertSame(Service::REASON_COPURCHASE, $suggestions[0]['reason']);
        $this->assertSame(self::CHARD, (int)$suggestions[0]['product']->id_product);
        $this->assertSame(Service::REASON_OWN, $suggestions[1]['reason']);
        $this->assertSame(self::TROUT, (int)$suggestions[1]['product']->id_product);
        $this->assertSame(2, $suggestions[1]['count']);
    }

    public function testGuestGetsNoOwnHistory(): void
    {
        $this->addRecentOrder([87, 88, 89], [self::MILK, self::CHARD]);
        $this->addRecentOrder([87, 88, 89], [self::GARLIC]);
        $this->addOrderDetail(92, self::TROUT, '2025-03-03', DateTime::now()->subYears(1));
        $this->addOrderDetail(92, self::TROUT, '2025-03-10', DateTime::now()->subYears(1));
        (new Service())->rebuild();

        $reasons = array_column((new Service())->getSuggestions(self::MILK, null, []), 'reason');

        $this->assertNotContains(Service::REASON_OWN, $reasons);
        $this->assertContains(Service::REASON_COPURCHASE, $reasons);
    }

    public function testBlockHiddenBelowMinimumSuggestions(): void
    {
        $this->addRecentOrder([87, 88, 89], [self::MILK, self::CHARD]);
        (new Service())->rebuild();

        // GARLIC mit MILK im Warenkorb: nur CHARD bleibt übrig, weniger als 2 Vorschläge
        $this->assertSame([], (new Service())->getSuggestions(self::GARLIC, null, [self::MILK]));
    }

    public function testOfflineProductIsNotSuggested(): void
    {
        $this->addRecentOrder([87, 88, 89], [self::MILK, self::CHARD]);
        $this->addOrderDetail(92, self::TROUT, '2025-03-03', DateTime::now()->subYears(1));
        $this->addOrderDetail(92, self::TROUT, '2025-03-10', DateTime::now()->subYears(1));
        (new Service())->rebuild();
        $this->setProductActive(self::CHARD, 0);

        // CHARD ist offline: übrig bleibt nur TROUT, also kein Block
        $this->assertSame([], (new Service())->getSuggestions(self::MILK, 92, []));
    }

    public function testCronjobCommandIsRegisteredAndRuns(): void
    {
        $this->assertSame(
            \App\Command\ProductRecommendationsCommand::class,
            \App\Command\CronCommandFactory::get('ProductRecommendations'),
        );
        $this->addRecentOrder([87, 88, 89], [self::MILK, self::CHARD]);

        $this->exec('product_recommendations');

        $this->assertExitSuccess();
        $this->assertOutputContains('Produktempfehlung:');
        $this->assertSame(3, $this->copurchaseCount(self::MILK, self::CHARD));
    }

}
