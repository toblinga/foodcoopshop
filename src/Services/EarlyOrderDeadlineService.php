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
 * Products with an earlier order deadline ("früherer Bestellschluss").
 *
 * FoodCoopShop has no own deadline field: a product gets an earlier deadline through its delivery rhythm setting
 * "send order list weekday" (products.delivery_rhythm_send_order_list_weekday). The last order day is the day before
 * that weekday. Example (pickup Friday, order lists normally on Thursday): meat with order lists on Wednesday can be
 * ordered until Tuesday 23:59, all other products until Wednesday 23:59, the next order round starts on Thursday 00:00.
 * Between Wednesday 00:00 and Thursday 00:00 FoodCoopShop offers such a product for the pickup day after next.
 *
 * The manufacturer setting `early_order_deadline_mode` decides what the shop does in that window:
 * - next_pickup_day (default): as before, the product is offered for the pickup day after next
 * - hide: the product is not shown (catalog query, cart, instant order, API orders)
 * - not_orderable: the product is shown like a product during a delivery break, with the hint
 *   "order deadline over – can be ordered again from Thursday, 10.12."
 *
 * The window is computed per day like all pickup days in FoodCoopShop (deadline = end of the last order day), so
 * the state changes exactly at 00:00. The catalog cache key contains the day, so the cache follows.
 *
 * Not affected: products with "individual date" (their own fixed deadline, FoodCoopShop already hides them
 * afterwards), stock products of manufacturers with stock management (they do not depend on the order list),
 * shops where customers select the pickup day themselves and the self-service mode.
 */

namespace App\Services;

use App\Model\Entity\Product;
use Cake\Core\Configure;
use Cake\ORM\TableRegistry;
use Cake\Routing\Router;

class EarlyOrderDeadlineService
{

    public const string MODE_NEXT_PICKUP_DAY = 'next_pickup_day';
    public const string MODE_HIDE = 'hide';
    public const string MODE_NOT_ORDERABLE = 'not_orderable';

    public const array MODES = [
        self::MODE_NEXT_PICKUP_DAY,
        self::MODE_HIDE,
        self::MODE_NOT_ORDERABLE,
    ];

    private const int MAX_DAYS_TO_CHECK = 60;

    private DeliveryRhythmService $deliveryRhythmService;

    public function __construct()
    {
        $this->deliveryRhythmService = new DeliveryRhythmService();
    }

    /**
     * @return array<string, string>
     */
    public static function getModesForDropdown(): array
    {
        return [
            self::MODE_NEXT_PICKUP_DAY => __('Early_order_deadline_mode_next_pickup_day'),
            self::MODE_HIDE => __('Early_order_deadline_mode_hide'),
            self::MODE_NOT_ORDERABLE => __('Early_order_deadline_mode_not_orderable'),
        ];
    }

    /**
     * the feature is not used when customers select the pickup day or in the self-service mode
     */
    public static function isActiveInCurrentContext(): bool
    {
        if (Configure::read('appDb.FCS_CUSTOMER_CAN_SELECT_PICKUP_DAY')) {
            return false;
        }
        if (Router::getRequest() === null) {
            return true;
        }
        if (OrderCustomerService::isSelfServiceModeByUrl()) {
            return false;
        }
        // isSelfServiceModeByReferer() needs REQUEST_URI (not set when the catalog is used without a request, e.g. in tests)
        return !(isset(Router::getRequest()->getServerParams()['REQUEST_URI']) && OrderCustomerService::isSelfServiceModeByReferer());
    }

    public static function getCurrentDay(): string
    {
        return Configure::read('app.timeHelper')->getCurrentDateForDatabase();
    }

    public function getMode(Product $product): string
    {
        $mode = (string) ($product->manufacturer->early_order_deadline_mode ?? self::MODE_NEXT_PICKUP_DAY);
        return in_array($mode, self::MODES, true) ? $mode : self::MODE_NEXT_PICKUP_DAY;
    }

    /**
     * true if the product has an own order deadline that is over while the regular order round
     * (pickup day of the products with the default order list weekday) is still running
     */
    public function isDeadlineOver(Product $product, ?string $currentDay = null): bool
    {
        if (!$this->hasEarlyOrderDeadline($product)) {
            return false;
        }
        $currentDay ??= self::getCurrentDay();

        $regularProduct = clone $product;
        $regularProduct->delivery_rhythm_send_order_list_weekday = null;
        $regularPickupDay = $this->deliveryRhythmService->getNextPickupDayForProduct($regularProduct, $currentDay);
        if ($regularPickupDay == 'delivery-rhythm-triggered-delivery-break') {
            return false;
        }

        $pickupDay = $this->deliveryRhythmService->getNextPickupDayForProduct($product, $currentDay);
        if ($pickupDay == 'delivery-rhythm-triggered-delivery-break') {
            return true;
        }
        return $pickupDay > $regularPickupDay;
    }

    /**
     * first day (Y-m-d) from which the product can be ordered again: the next order round has started
     * and the pickup day of the product is not blocked by a delivery break (manufacturer or global)
     */
    public function getOrderableAgainFrom(Product $product, ?string $currentDay = null): ?string
    {
        $currentDay ??= self::getCurrentDay();
        $productsTable = TableRegistry::getTableLocator()->get('Products');
        $day = $currentDay;
        for ($i = 0; $i < self::MAX_DAYS_TO_CHECK; $i++) {
            $day = date('Y-m-d', strtotime($day . ' +1 day'));
            if ($this->isDeadlineOver($product, $day)) {
                continue;
            }
            $pickupDay = $this->deliveryRhythmService->getNextPickupDayForProduct($product, $day);
            if ($pickupDay == 'delivery-rhythm-triggered-delivery-break') {
                continue;
            }
            $deliveryBreak = $productsTable->deliveryBreakManufacturerEnabled(
                $product->manufacturer->no_delivery_days ?? null,
                $pickupDay,
                (bool) ($product->manufacturer->stock_management_enabled ?? false),
                (bool) $product->is_stock_product,
            ) || $productsTable->deliveryBreakGlobalEnabled(Configure::read('appDb.FCS_NO_DELIVERY_DAYS_GLOBAL'), $pickupDay);
            if ($deliveryBreak) {
                continue;
            }
            return $day;
        }
        return null;
    }

    /**
     * @return array{mode: string, deadline_over: bool, orderable: bool, orderable_again_from: string|null}
     */
    public function getState(Product $product, ?string $currentDay = null): array
    {
        $this->loadManufacturer($product);
        $mode = $this->getMode($product);
        $deadlineOver = $this->isDeadlineOver($product, $currentDay);
        $orderable = !$deadlineOver || $mode == self::MODE_NEXT_PICKUP_DAY;
        return [
            'mode' => $mode,
            'deadline_over' => $deadlineOver,
            'orderable' => $orderable,
            'orderable_again_from' => $orderable ? null : $this->getOrderableAgainFrom($product, $currentDay),
        ];
    }

    /**
     * Catalog: removes products (mode "hide") or marks them as not orderable (mode "not_orderable").
     * Products with "next_pickup_day" stay as they are.
     *
     * @param list<Product> $products
     * @return list<Product>
     */
    public function applyToProducts(array $products, ?string $currentDay = null): array
    {
        if (!self::isActiveInCurrentContext()) {
            return $products;
        }
        $result = [];
        foreach ($products as $product) {
            if ($this->getMode($product) == self::MODE_NEXT_PICKUP_DAY || !$this->isDeadlineOver($product, $currentDay)) {
                $result[] = $product;
                continue;
            }
            if ($this->getMode($product) == self::MODE_HIDE) {
                continue;
            }
            $product->delivery_break_enabled = true;
            $product->early_order_deadline_over = true;
            $product->orderable_again_from = $this->getOrderableAgainFrom($product, $currentDay);
            $result[] = $product;
        }
        return $result;
    }

    /**
     * "Bestellschluss vorbei – wieder bestellbar ab Donnerstag, 10.12."
     */
    public static function getInfoText(?string $orderableAgainFrom): string
    {
        if ($orderableAgainFrom === null || $orderableAgainFrom === '') {
            return __('Early_order_deadline_over');
        }
        return __('Early_order_deadline_over_orderable_again_from_{0}', [self::formatDay($orderableAgainFrom)]);
    }

    /**
     * "Donnerstag, 10.12."
     */
    public static function formatDay(string $day): string
    {
        $timeHelper = Configure::read('app.timeHelper');
        $timestamp = strtotime($day);
        return $timeHelper->getWeekdayName($timeHelper->formatAsWeekday($timestamp)) . ', ' . date('d.m.', $timestamp);
    }

    private function hasEarlyOrderDeadline(Product $product): bool
    {
        if (Configure::read('appDb.FCS_CUSTOMER_CAN_SELECT_PICKUP_DAY')) {
            return false;
        }
        if ($product->delivery_rhythm_type == 'individual') {
            return false;
        }
        if (is_null($product->delivery_rhythm_send_order_list_weekday)
            || (int) $product->delivery_rhythm_send_order_list_weekday == $this->deliveryRhythmService->getSendOrderListsWeekday()) {
            return false;
        }
        $this->loadManufacturer($product);
        if ($product->is_stock_product && ($product->manufacturer->stock_management_enabled ?? false)) {
            return false;
        }
        return true;
    }

    private function loadManufacturer(Product $product): void
    {
        if (!isset($product->manufacturer)) {
            $product->manufacturer = TableRegistry::getTableLocator()->get('Manufacturers')->get($product->id_manufacturer);
        }
    }

}
