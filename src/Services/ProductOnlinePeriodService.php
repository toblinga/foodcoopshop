<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 *
 * Online-Zeitraum eines Produkts ("online von" / "online bis", Datum mit Uhrzeit, beide optional).
 *
 * - Sichtbar und bestellbar ist ein Produkt nur, wenn active = 1 und jetzt im Zeitraum liegt
 *   (online_from <= jetzt <= online_to, NULL = offen). Das prüft die Katalog-Abfrage (CatalogService)
 *   und beim Bestellen der Warenkorb (wie bei einem deaktivierten Produkt).
 * - Wer einen Zeitraum setzt, stellt das Produkt online (active = 1). Liegt "online von" in der Zukunft,
 *   ist das Produkt "geplant": active = 1, aber erst ab "online von" sichtbar.
 * - Der Cronjob DeactivateExpiredProducts setzt abgelaufene Produkte auf offline (active = 0) und leert den Zeitraum.
 * - "Nur nächster Bestelltag": "online bis" = Bestellschluss (letzter Bestelltag, 23:59:59) des nächsten Abholtags
 *   des Produkts (Lieferrhythmus, eigener Bestelllisten-Versandtag, Abholtag-Ausnahmen, Lieferpausen).
 */

namespace App\Services;

use App\Model\Entity\Product;
use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\TableRegistry;

class ProductOnlinePeriodService
{

    public const string STATUS_NONE = 'none';
    public const string STATUS_PLANNED = 'planned';
    public const string STATUS_ONLINE_UNTIL = 'online_until';
    public const string STATUS_STARTED = 'started';
    public const string STATUS_EXPIRED = 'expired';

    private const int MAX_PICKUP_DAYS_TO_CHECK = 60;

    public static function now(): DateTime
    {
        return DateTime::now();
    }

    public static function toDateTime(mixed $value): ?DateTime
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof DateTime) {
            return $value;
        }
        if ($value instanceof \DateTimeInterface) {
            return new DateTime($value->format('Y-m-d H:i:s'));
        }
        return new DateTime((string) $value);
    }

    /**
     * none | planned (online von in der Zukunft) | online_until (im Zeitraum, mit Ende) | started (online von erreicht, ohne Ende) | expired
     */
    public static function getStatus(object $product, ?DateTime $now = null): string
    {
        $now ??= self::now();
        $from = self::toDateTime($product->online_from ?? null);
        $to = self::toDateTime($product->online_to ?? null);
        if ($to !== null && $to->lessThan($now)) {
            return self::STATUS_EXPIRED;
        }
        if ($from !== null && $from->greaterThan($now)) {
            return self::STATUS_PLANNED;
        }
        if ($to !== null) {
            return self::STATUS_ONLINE_UNTIL;
        }
        if ($from !== null) {
            return self::STATUS_STARTED;
        }
        return self::STATUS_NONE;
    }

    public static function isWithinPeriod(object $product, ?DateTime $now = null): bool
    {
        return !in_array(self::getStatus($product, $now), [self::STATUS_PLANNED, self::STATUS_EXPIRED], true);
    }

    /**
     * active = 1 und im Online-Zeitraum: so wird das Produkt im Warenkorb behandelt (sonst wie ein deaktiviertes Produkt)
     */
    public static function getEffectiveActive(Product $product): int
    {
        return (int) $product->active === APP_ON && self::isWithinPeriod($product) ? APP_ON : APP_OFF;
    }

    /**
     * @template T of array|\Cake\Datasource\EntityInterface
     * @param SelectQuery<T> $query
     * @return SelectQuery<T>
     */
    public static function addOnlinePeriodConditions(SelectQuery $query, ?DateTime $now = null): SelectQuery
    {
        $now = ($now ?? self::now())->format('Y-m-d H:i:s');
        $query->where(['OR' => ['Products.online_from IS' => null, 'Products.online_from <=' => $now]]);
        $query->where(['OR' => ['Products.online_to IS' => null, 'Products.online_to >=' => $now]]);
        return $query;
    }

    /**
     * Teil des Cache-Schlüssels für den Katalog: ändert sich, sobald ein "online von" erreicht oder ein "online bis"
     * überschritten ist. So wird der Katalog-Cache (Schlüssel sonst nur mit Datum) genau zu diesen Zeitpunkten neu aufgebaut.
     */
    public static function getCatalogCacheKeyPart(?DateTime $now = null): string
    {
        $now = ($now ?? self::now())->format('Y-m-d H:i:s');
        $productsTable = TableRegistry::getTableLocator()->get('Products');
        $row = $productsTable->getConnection()->execute(
            'SELECT MAX(CASE WHEN online_from <= :now1 THEN online_from END) AS max_from,'
            . ' MAX(CASE WHEN online_to < :now2 THEN online_to END) AS max_to'
            . ' FROM ' . $productsTable->getTable()
            . ' WHERE online_from IS NOT NULL OR online_to IS NOT NULL',
            ['now1' => $now, 'now2' => $now],
        )->fetch('assoc') ?: [];
        $value = ($row['max_from'] ?? '') . '|' . ($row['max_to'] ?? '');
        return $value === '|' ? '0' : substr(md5($value), 0, 10);
    }

    /**
     * Zeitpunkt aus dem Formular / der API: "2026-12-11T18:00", "2026-12-11 18:00(:00)", "2026-12-11", "11.12.2026 18:00",
     * "11.12.2026" oder ISO 8601 mit Zeitzone. Ohne Uhrzeit gilt für "von" 00:00:00 und für "bis" 23:59:59,
     * bei "bis" ohne Sekunden :59 (die angegebene Minute gilt noch).
     */
    public static function parse(mixed $value, bool $isEnd): ?DateTime
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException(__('Online_period_date_{0}_is_not_valid.', [h((string) json_encode($value))]));
        }
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $formats = [
            'Y-m-d\TH:i' => 'minute', 'Y-m-d H:i' => 'minute', 'd.m.Y H:i' => 'minute',
            'Y-m-d\TH:i:s' => 'second', 'Y-m-d H:i:s' => 'second', 'd.m.Y H:i:s' => 'second',
            'Y-m-d' => 'day', 'd.m.Y' => 'day',
        ];
        foreach ($formats as $format => $precision) {
            $date = \DateTime::createFromFormat('!' . $format, $value);
            if ($date === false || $date->format($format) !== $value) {
                continue;
            }
            if ($precision === 'day') {
                $date->setTime($isEnd ? 23 : 0, $isEnd ? 59 : 0, $isEnd ? 59 : 0);
            } elseif ($precision === 'minute' && $isEnd) {
                $date->setTime((int) $date->format('H'), (int) $date->format('i'), 59);
            }
            return new DateTime($date->format('Y-m-d H:i:s'));
        }
        // ISO 8601 with time zone (REST API), converted to the time zone of the shop
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})$/', $value)) {
            try {
                $date = new \DateTime($value);
                $date->setTimezone(new \DateTimeZone(date_default_timezone_get()));
                return new DateTime($date->format('Y-m-d H:i:s'));
            } catch (\Throwable) {
            }
        }
        throw new \InvalidArgumentException(__('Online_period_date_{0}_is_not_valid.', [h($value)]));
    }

    public static function validatePeriod(?DateTime $from, ?DateTime $to, ?DateTime $now = null): void
    {
        $now ??= self::now();
        if ($to !== null && $to->lessThan($now)) {
            throw new \InvalidArgumentException(__('Online_until_needs_to_be_in_the_future.'));
        }
        if ($from !== null && $to !== null && !$to->greaterThan($from)) {
            throw new \InvalidArgumentException(__('Online_until_needs_to_be_after_online_from.'));
        }
    }

    /**
     * Nächster Bestelltag des Produkts: nächster Abholtag, für den noch bestellt werden kann, und dessen Bestellschluss.
     * Abholtage mit Lieferpause (Hersteller oder global) werden übersprungen.
     *
     * @return array{pickup_day: string, last_order_day: string, online_to: DateTime}
     */
    public function getNextOrderDeadline(Product $product, ?string $currentDay = null): array
    {
        if (Configure::read('appDb.FCS_CUSTOMER_CAN_SELECT_PICKUP_DAY')) {
            throw new \InvalidArgumentException(__('Next_order_day_not_available_when_customers_select_the_pickup_day.'));
        }
        $deliveryRhythmService = new DeliveryRhythmService();
        $productsTable = TableRegistry::getTableLocator()->get('Products');
        if (!isset($product->manufacturer)) {
            $product = $productsTable->get($product->id_product, contain: ['Manufacturers']);
        }
        $today = date('Y-m-d');
        $day = $currentDay ?? $today;
        $sendOrderListWeekday = $product->delivery_rhythm_send_order_list_weekday ?? $deliveryRhythmService->getSendOrderListsWeekday();

        for ($i = 0; $i < self::MAX_PICKUP_DAYS_TO_CHECK; $i++) {
            $pickupDay = $deliveryRhythmService->getNextPickupDayForProduct($product, $day);
            if ($pickupDay == 'delivery-rhythm-triggered-delivery-break') {
                $day = date('Y-m-d', strtotime($day . ' +1 day'));
                continue;
            }
            $lastOrderDay = $deliveryRhythmService->getLastOrderDay(
                $pickupDay,
                (string) $product->delivery_rhythm_type,
                (int) $sendOrderListWeekday,
                $product->delivery_rhythm_order_possible_until,
            );
            if ($lastOrderDay === '' || $lastOrderDay < $day) {
                break; // eg. "Individuelles Datum" whose order deadline is over
            }
            $deliveryBreak = $productsTable->deliveryBreakManufacturerEnabled(
                $product->manufacturer->no_delivery_days ?? null,
                $pickupDay,
                (bool) ($product->manufacturer->stock_management_enabled ?? false),
                (bool) $product->is_stock_product,
            ) || $productsTable->deliveryBreakGlobalEnabled(Configure::read('appDb.FCS_NO_DELIVERY_DAYS_GLOBAL'), $pickupDay);
            if ($deliveryBreak) {
                $day = date('Y-m-d', strtotime($lastOrderDay . ' +1 day'));
                continue;
            }
            return [
                'pickup_day' => $pickupDay,
                'last_order_day' => $lastOrderDay,
                'online_to' => new DateTime($lastOrderDay . ' 23:59:59'),
            ];
        }
        throw new \InvalidArgumentException(__('No_next_order_day_found_for_product_{0}.', ['<b>' . h($product->name) . '</b>']));
    }

    /**
     * Zeitraum setzen (und Produkt online stellen) oder entfernen (beide null).
     *
     * @param list<int> $productIds
     * @return list<Product>
     */
    public function setPeriod(array $productIds, ?DateTime $from, ?DateTime $to): array
    {
        if ($from !== null || $to !== null) {
            self::validatePeriod($from, $to);
        }
        $products = $this->getProducts($productIds);
        $productsTable = TableRegistry::getTableLocator()->get('Products');
        $productsTable->getConnection()->transactional(function () use ($products, $productsTable, $from, $to) {
            foreach ($products as $product) {
                $data = ['online_from' => $from, 'online_to' => $to];
                if ($from !== null || $to !== null) {
                    $data['active'] = APP_ON;
                }
                $productsTable->saveOrFail($productsTable->patchEntity($product, $data, ['validate' => false]));
            }
        });
        return $products;
    }

    /**
     * "Nur für den nächsten Bestelltag": je Produkt eigener Bestellschluss (Lieferrhythmus, Versandtag der Bestellliste).
     *
     * @param list<int> $productIds
     * @return list<array{product: Product, pickup_day: string, last_order_day: string, online_to: DateTime}>
     */
    public function setNextOrderDay(array $productIds): array
    {
        $products = $this->getProducts($productIds);
        $result = [];
        foreach ($products as $product) {
            $result[] = ['product' => $product] + $this->getNextOrderDeadline($product);
        }
        $productsTable = TableRegistry::getTableLocator()->get('Products');
        $productsTable->getConnection()->transactional(function () use ($result, $productsTable) {
            foreach ($result as $row) {
                $productsTable->saveOrFail($productsTable->patchEntity($row['product'], [
                    'online_from' => null,
                    'online_to' => $row['online_to'],
                    'active' => APP_ON,
                ], ['validate' => false]));
            }
        });
        return $result;
    }

    /**
     * Cronjob: abgelaufene Produkte offline stellen und Zeitraum leeren; erreichtes "online von" leeren.
     *
     * @return array{expired: int, started: int}
     */
    public function processDue(?DateTime $now = null): array
    {
        $now ??= self::now();
        $productsTable = TableRegistry::getTableLocator()->get('Products');
        $actionLogsTable = TableRegistry::getTableLocator()->get('ActionLogs');

        $expired = $productsTable->find('all',
            conditions: ['Products.online_to <' => $now->format('Y-m-d H:i:s')],
            contain: ['Manufacturers'],
        )->toArray();
        foreach ($expired as $product) {
            $onlineTo = self::toDateTime($product->online_to);
            $wasActive = (int) $product->active === APP_ON;
            $productsTable->saveOrFail($productsTable->patchEntity($product, [
                'active' => APP_OFF,
                'online_from' => null,
                'online_to' => null,
            ], ['validate' => false]));
            $message = __('The_online_period_of_product_{0}_from_manufacturer_{1}_ended_at_{2}.', [
                '<b>' . h($product->name) . '</b>',
                '<b>' . h($product->manufacturer->name ?? '') . '</b>',
                self::format($onlineTo),
            ]);
            $message .= ' ' . ($wasActive ? __('The_product_was_deactivated.') : __('The_product_was_already_deactivated.'));
            $actionLogsTable->customSave('product_online_period_expired', 0, $product->id_product, 'products', $message);
        }

        $started = $productsTable->find('all', conditions: [
            'Products.online_from <=' => $now->format('Y-m-d H:i:s'),
            'OR' => ['Products.online_to IS' => null, 'Products.online_to >=' => $now->format('Y-m-d H:i:s')],
        ])->toArray();
        foreach ($started as $product) {
            $productsTable->saveOrFail($productsTable->patchEntity($product, ['online_from' => null], ['validate' => false]));
        }

        return ['expired' => count($expired), 'started' => count($started)];
    }

    /**
     * @param list<int> $productIds
     * @return list<Product>
     */
    private function getProducts(array $productIds): array
    {
        $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds), fn($id) => $id > 0)));
        if (empty($productIds)) {
            throw new \InvalidArgumentException(__('Online_period_no_products_selected.'));
        }
        $products = TableRegistry::getTableLocator()->get('Products')->find('all',
            conditions: ['Products.id_product IN' => $productIds],
            contain: ['Manufacturers'],
        )->toArray();
        if (count($products) != count($productIds)) {
            throw new \InvalidArgumentException(__('Online_period_no_products_selected.'));
        }
        return $products;
    }

    /**
     * "Fr, 11.12.2026 18:00"
     */
    public static function format(?DateTime $dateTime): string
    {
        if ($dateTime === null) {
            return '';
        }
        return Configure::read('app.timeHelper')->getDateFormattedWithWeekday($dateTime->getTimestamp()) . ' ' . $dateTime->format('H:i');
    }

    public static function getPeriodText(?DateTime $from, ?DateTime $to): string
    {
        if ($from !== null && $to !== null) {
            return __('Online_from_{0}_until_{1}', [self::format($from), self::format($to)]);
        }
        if ($from !== null) {
            return __('Online_from_{0}', [self::format($from)]);
        }
        if ($to !== null) {
            return __('Online_until_{0}', [self::format($to)]);
        }
        return '';
    }

}
