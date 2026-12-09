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
namespace App\Services\Order;

use Cake\ORM\TableRegistry;

/**
 * Zählt die Bestellungen (= Abholtage) pro Mitglied chronologisch über alle Abholtage
 * und markiert jede zehnte Bestellung (Nummer 10, 20, 30 ...).
 *
 * Eine Bestellung ist ein Abholtag (pickup_day) eines Mitglieds mit mindestens einem Artikel
 * (Zeile in fcs_order_detail). Stornierte Artikel werden in FoodCoopShop physisch gelöscht
 * (OrderDetailsTable::deleteOrderDetail), es gibt keinen Storno-order_state. Sie sind deshalb
 * in der Tabelle nicht mehr vorhanden und werden automatisch nicht gezählt.
 */
class OrderRoundService
{

    public const ROUND_SIZE = 10;

    /**
     * Liefert für ein Mitglied alle Abholtage mit ihrer laufenden Bestellnummer.
     *
     * @return array<string, int> Abholtag (Y-m-d) => Bestellnummer (1, 2, 3 ...)
     */
    public function getOrderNumbersByPickupDay(int $customerId): array
    {
        return $this->getOrderNumbersByPickupDayForCustomerIds([$customerId])[$customerId] ?? [];
    }

    /**
     * Liefert nur die markierten Bestellungen (Nummer 10, 20, 30 ...) eines Mitglieds.
     *
     * @return array<string, int> Abholtag (Y-m-d) => Bestellnummer
     */
    public function getMarkedPickupDays(int $customerId): array
    {
        return $this->getMarkedPickupDaysByCustomerIds([$customerId])[$customerId] ?? [];
    }

    /**
     * Batch-Variante: eine Datenbankabfrage für alle übergebenen Mitglieder.
     *
     * @param list<int> $customerIds
     * @return array<int, array<string, int>> customerId => (Abholtag => Bestellnummer)
     */
    public function getOrderNumbersByPickupDayForCustomerIds(array $customerIds): array
    {
        $customerIds = array_values(array_unique(array_map('intval', $customerIds)));
        if (empty($customerIds)) {
            return [];
        }

        $orderDetailsTable = TableRegistry::getTableLocator()->get('OrderDetails');
        $rows = $orderDetailsTable->find('all', conditions: [
            'OrderDetails.id_customer IN' => $customerIds,
        ])
            ->select([
                'id_customer' => 'OrderDetails.id_customer',
                'pickup_day' => 'OrderDetails.pickup_day',
            ])
            ->distinct()
            ->orderBy([
                'OrderDetails.id_customer' => 'ASC',
                'OrderDetails.pickup_day' => 'ASC',
            ])
            ->disableHydration()
            ->toArray();

        return self::numberPickupDaysByCustomer($rows);
    }

    /**
     * Reine Zählung (ohne Datenbank): Abholtage je Mitglied chronologisch nummerieren.
     *
     * @param list<array{id_customer: int|string, pickup_day: string}> $rows distinct Mitglied/Abholtag-Kombinationen
     * @return array<int, array<string, int>> customerId => (Abholtag => Bestellnummer)
     */
    /**
     * Datum (JJJJ-MM-TT, TT.MM.JJ oder TT.MM.JJJJ) in einen Zeitstempel fuer den Vergleich umwandeln.
     */
    public static function toTimestamp(string $day): int
    {
        $day = trim($day);
        // Format anhand der Schreibweise waehlen: "d.m.Y" wuerde zweistellige Jahre als Jahr 22 n. Chr. lesen
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
            $format = 'Y-m-d';
        } elseif (preg_match('/^\d{2}\.\d{2}\.\d{4}$/', $day)) {
            $format = 'd.m.Y';
        } elseif (preg_match('/^\d{2}\.\d{2}\.\d{2}$/', $day)) {
            $format = 'd.m.y';
        } else {
            return (int)strtotime($day);
        }
        $date = \DateTime::createFromFormat('!' . $format, $day);

        return $date !== false ? $date->getTimestamp() : 0;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, int>>
     */
    public static function numberPickupDaysByCustomer(array $rows): array
    {
        $daysByCustomer = [];
        foreach ($rows as $row) {
            $daysByCustomer[(int) $row['id_customer']][(string) $row['pickup_day']] = true;
        }

        $result = [];
        foreach ($daysByCustomer as $customerId => $days) {
            $pickupDays = array_keys($days);
            // Nach echtem Datum sortieren: die Abholtage koennen als Text in verschiedenen Formaten vorliegen
            usort($pickupDays, fn(string $a, string $b): int => self::toTimestamp($a) <=> self::toTimestamp($b));
            $number = 0;
            foreach ($pickupDays as $pickupDay) {
                $result[$customerId][$pickupDay] = ++$number;
            }
        }

        return $result;
    }

    /**
     * Batch-Variante: nur markierte Bestellungen (Nummer % ROUND_SIZE == 0).
     *
     * @param list<int> $customerIds
     * @return array<int, array<string, int>> customerId => (Abholtag => Bestellnummer)
     */
    public function getMarkedPickupDaysByCustomerIds(array $customerIds): array
    {
        $marked = [];
        foreach ($this->getOrderNumbersByPickupDayForCustomerIds($customerIds) as $customerId => $pickupDays) {
            $marked[$customerId] = array_filter($pickupDays, fn(int $number): bool => $number % self::ROUND_SIZE === 0);
        }
        return $marked;
    }

}
