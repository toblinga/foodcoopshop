<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */

use App\Services\Order\OrderRoundService;
use App\Test\TestCase\AppCakeTestCase;

/**
 * Jede zehnte Bestellung (= Abholtag) eines Mitglieds wird markiert.
 * Stornierte Artikel werden in FoodCoopShop physisch gelöscht (kein Storno-order_state),
 * sie fehlen daher in fcs_order_detail und werden nicht gezählt.
 */
class OrderRoundServiceTest extends AppCakeTestCase
{

    private const CUSTOMER_WITH_25_PICKUP_DAYS = 87;
    private const CUSTOMER_WITH_9_PICKUP_DAYS = 88;

    /**
     * @param list<string> $pickupDays
     * @return array<string, int> pickupDay => id_order_detail
     */
    private function createOrderDetails(int $customerId, array $pickupDays): array
    {
        $orderDetailsTable = $this->getTableLocator()->get('OrderDetails');
        $ids = [];
        foreach ($pickupDays as $pickupDay) {
            $entity = $orderDetailsTable->newEntity([
                'product_id' => 1,
                'product_attribute_id' => 0,
                'product_name' => 'Testprodukt',
                'product_amount' => 1,
                'total_price_tax_incl' => 1.00,
                'total_price_tax_excl' => 1.00,
                'tax_unit_amount' => 0.00,
                'tax_total_amount' => 0.00,
                'tax_rate' => 0.00,
                'deposit' => 0.00,
                'id_customer' => $customerId,
                'id_invoice' => null,
                'id_cart_product' => 1,
                'order_state' => 3,
                'pickup_day' => $pickupDay,
                'shopping_price' => 'SP',
            ], ['validate' => false]);
            $saved = $orderDetailsTable->saveOrFail($entity);
            $ids[$pickupDay] = (int) $saved->id_order_detail;
        }
        return $ids;
    }

    /**
     * Der Service liefert die Abholtage im Ausgabeformat der App (z. B. TT.MM.JJ).
     * Fuer den Vergleich mit den Testdaten werden die Schluessel auf JJJJ-MM-TT gebracht.
     *
     * @param array<string, int> $numbersByDay
     * @return array<string, int>
     */
    private function normalizeKeys(array $numbersByDay): array
    {
        $result = [];
        foreach ($numbersByDay as $day => $number) {
            $result[date('Y-m-d', OrderRoundService::toTimestamp((string) $day))] = $number;
        }
        return $result;
    }

    /**
     * @return list<string>
     */
    private function getPickupDays(int $count): array
    {
        // 2025 und 2026 gemischt, damit die Zählung nicht auf das laufende Jahr beschränkt ist
        $days = [];
        $date = new \DateTime('2025-01-03');
        for ($i = 0; $i < $count; $i++) {
            $days[] = $date->format('Y-m-d');
            $date->modify('+7 days');
        }
        return $days;
    }

    public function testCustomerWith25PickupDaysTwoCancelledMarksTenAndTwenty(): void
    {
        $pickupDays = $this->getPickupDays(25);
        $ids = $this->createOrderDetails(self::CUSTOMER_WITH_25_PICKUP_DAYS, $pickupDays);

        // zwei Abholtage werden storniert (Artikel gelöscht)
        $cancelledDays = [$pickupDays[4], $pickupDays[17]];
        foreach ($cancelledDays as $cancelledDay) {
            $this->getTableLocator()->get('OrderDetails')->deleteAll(['id_order_detail' => $ids[$cancelledDay]]);
        }

        $service = new OrderRoundService();
        $numbers = $this->normalizeKeys($service->getOrderNumbersByPickupDay(self::CUSTOMER_WITH_25_PICKUP_DAYS));
        $this->assertCount(23, $numbers, 'stornierte Abholtage werden nicht gezählt');
        foreach ($cancelledDays as $cancelledDay) {
            $this->assertArrayNotHasKey($cancelledDay, $numbers);
        }
        // chronologische Nummerierung ohne Lücken
        $this->assertSame(1, $numbers[$pickupDays[0]]);
        $this->assertSame(23, max($numbers));

        $marked = $this->normalizeKeys($service->getMarkedPickupDays(self::CUSTOMER_WITH_25_PICKUP_DAYS));
        $this->assertSame([10, 20], array_values($marked));
        $this->assertSame(array_keys($numbers)[9], array_keys($marked)[0]);
    }

    public function testCustomerWithLessThanTenOrdersGetsNoMarker(): void
    {
        $this->createOrderDetails(self::CUSTOMER_WITH_9_PICKUP_DAYS, $this->getPickupDays(9));

        $service = new OrderRoundService();
        $this->assertCount(9, $service->getOrderNumbersByPickupDay(self::CUSTOMER_WITH_9_PICKUP_DAYS));
        $this->assertSame([], $service->getMarkedPickupDays(self::CUSTOMER_WITH_9_PICKUP_DAYS));
    }

    public function testBatchVariantReturnsSameResultAsSingleCustomer(): void
    {
        $this->createOrderDetails(self::CUSTOMER_WITH_25_PICKUP_DAYS, $this->getPickupDays(25));
        $service = new OrderRoundService();
        $batch = $service->getMarkedPickupDaysByCustomerIds([self::CUSTOMER_WITH_25_PICKUP_DAYS, self::CUSTOMER_WITH_9_PICKUP_DAYS]);
        $this->assertSame($service->getMarkedPickupDays(self::CUSTOMER_WITH_25_PICKUP_DAYS), $batch[self::CUSTOMER_WITH_25_PICKUP_DAYS]);
        $this->assertSame([], $batch[self::CUSTOMER_WITH_9_PICKUP_DAYS] ?? []);
    }

}
