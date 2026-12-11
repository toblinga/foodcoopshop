<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */

namespace App\Services;

use App\Model\Entity\Product;
use Cake\Core\Configure;
use Cake\ORM\TableRegistry;

/**
 * Favoriten der Kunden (Herz auf dem Produktbild, Seite "Favoriten").
 * Ein Favorit gilt für das ganze Produkt (alle Varianten).
 */
class FavoriteService
{

    /**
     * Herz nur für eingeloggte Kunden (keine Hersteller), nicht in Sofort-Bestellung und Selbstbedienung:
     * dort bestellt jemand für eine andere Person bzw. am Selbstbedienungs-Terminal.
     */
    public static function isAvailableForIdentity(mixed $identity): bool
    {
        if ($identity === null) {
            return false;
        }
        if ($identity->isManufacturer()) {
            return false;
        }
        if (OrderCustomerService::isOrderForDifferentCustomerMode() || OrderCustomerService::isSelfServiceMode()) {
            return false;
        }
        return true;
    }

    /**
     * Favoriten je Kunde, einmal pro Anfrage gelesen (viele Herzen auf einer Seite).
     * Wird bei jeder Änderung und zu Beginn jeder Anfrage geleert (resetCache).
     *
     * @var array<int, list<int>>
     */
    protected static array $productIdsByCustomer = [];

    public static function resetCache(): void
    {
        self::$productIdsByCustomer = [];
    }

    /**
     * @return list<int>
     */
    public static function getProductIdsForCustomer(int $customerId): array
    {
        if (!isset(self::$productIdsByCustomer[$customerId])) {
            /** @var \App\Model\Table\CustomerFavoritesTable $customerFavoritesTable */
            $customerFavoritesTable = TableRegistry::getTableLocator()->get('CustomerFavorites');
            self::$productIdsByCustomer[$customerId] = $customerFavoritesTable->getProductIdsByCustomerId($customerId);
        }
        return self::$productIdsByCustomer[$customerId];
    }

    public static function isFavoriteForCustomer(int $customerId, int $productId): bool
    {
        return in_array($productId, self::getProductIdsForCustomer($customerId), true);
    }

    /**
     * Teil des Cache-Schlüssels für gecachte Produkt-Elemente (Herz voll/leer).
     */
    public static function getElementCacheKeyPart(mixed $identity, int $productId): string
    {
        if (!self::isAvailableForIdentity($identity)) {
            return 'fav-none';
        }
        return 'fav-' . (self::isFavoriteForCustomer((int) $identity->getId(), $productId) ? 1 : 0);
    }

    /**
     * Bestellbar = gleiche Bedingungen wie beim Button "In den Warenkorb" (catalog/cartButton):
     * keine Lieferpause, früherer Bestellschluss nicht vorbei und mindestens eine Variante (bzw. das Produkt) verfügbar.
     */
    public static function isOrderable(Product $product): bool
    {
        if (!empty($product->delivery_break_enabled) || !empty($product->early_order_deadline_over)) {
            return false;
        }

        $stockManagement = $product->is_stock_product && !empty($product->manufacturer) && $product->manufacturer->stock_management_enabled;
        if ($stockManagement && Configure::read('app.htmlHelper')->isStockProductOrderPossible(
            OrderCustomerService::isOrderForDifferentCustomerMode(),
            OrderCustomerService::isSelfServiceModeByUrl(),
            (bool) Configure::read('appDb.FCS_ORDER_POSSIBLE_FOR_STOCK_PRODUCTS_IN_ORDERS_WITH_DELIVERY_RHYTHM'),
            true,
            true,
        )) {
            // Lagerprodukt, das nur im Lager (Selbstbedienung/Sofort-Bestellung) bestellt werden kann
            return false;
        }

        $stockAvailables = [];
        if (!empty($product->product_attributes)) {
            foreach ($product->product_attributes as $attribute) {
                $stockAvailables[] = $attribute->stock_available ?? null;
            }
        } else {
            $stockAvailables[] = $product->stock_available ?? null;
        }

        foreach ($stockAvailables as $stockAvailable) {
            if ($stockAvailable === null) {
                continue;
            }
            if (self::isStockAvailable($stockAvailable, $stockManagement)) {
                return true;
            }
        }
        return false;
    }

    protected static function isStockAvailable(mixed $stockAvailable, bool $stockManagement): bool
    {
        $availableQuantity = (float) $stockAvailable->quantity;
        if ($stockManagement) {
            $availableQuantity -= (float) $stockAvailable->quantity_limit;
        }
        if (($stockManagement || !$stockAvailable->always_available) && $availableQuantity <= 0) {
            return false;
        }
        return true;
    }

}
