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

use Cake\Http\Session;
use Cake\Routing\Router;

/**
 * Zusätzliche Shop-Filter in der Seitenleiste (Block "Filter"):
 * "Nur Favoriten", "Nur Produkte im Angebot" und "Nur neue Produkte".
 *
 * Die Filter werden per Link umgeschaltet (wie "Nur Produkte für diese Woche anzeigen")
 * und in der Session gespeichert, damit sie auch für Gäste funktionieren.
 * Aktive Filter werden UND-verknüpft und gelten in allen Produktlisten
 * (Kategorien, Hersteller, Suche, Neue Produkte, Angebote, Favoriten).
 */
class ShopFilterService
{

    public const string FILTER_FAVORITES = 'favorites';
    public const string FILTER_DISCOUNTED = 'discounted';
    public const string FILTER_NEW = 'new';

    public const string SESSION_KEY = 'ShopFilters';

    /**
     * @return list<string>
     */
    public static function getAllFilters(): array
    {
        return [
            self::FILTER_FAVORITES,
            self::FILTER_DISCOUNTED,
            self::FILTER_NEW,
        ];
    }

    public static function isValidFilter(string $filter): bool
    {
        return in_array($filter, self::getAllFilters(), true);
    }

    /**
     * Nicht in Sofort-Bestellung und Selbstbedienung; "Nur Favoriten" nur für eingeloggte Kunden.
     */
    public static function isFilterAvailable(string $filter, mixed $identity): bool
    {
        if (!self::isValidFilter($filter)) {
            return false;
        }
        if (OrderCustomerService::isOrderForDifferentCustomerMode() || OrderCustomerService::isSelfServiceMode()) {
            return false;
        }
        if ($filter === self::FILTER_FAVORITES) {
            return FavoriteService::isAvailableForIdentity($identity);
        }
        return true;
    }

    /**
     * @return list<string>
     */
    public static function getAvailableFilters(mixed $identity): array
    {
        return array_values(array_filter(self::getAllFilters(), function (string $filter) use ($identity) {
            return self::isFilterAvailable($filter, $identity);
        }));
    }

    protected static function getSession(): ?Session
    {
        $request = Router::getRequest();
        if ($request === null) {
            return null;
        }
        return $request->getSession();
    }

    /**
     * Gespeicherter Zustand (ohne Prüfung, ob der Filter gerade verfügbar ist).
     */
    public static function isStored(string $filter): bool
    {
        $session = self::getSession();
        if ($session === null) {
            return false;
        }
        return (bool) $session->read(self::SESSION_KEY . '.' . $filter);
    }

    public static function isActive(string $filter, mixed $identity): bool
    {
        return self::isFilterAvailable($filter, $identity) && self::isStored($filter);
    }

    /**
     * @return list<string>
     */
    public static function getActiveFilters(mixed $identity): array
    {
        return array_values(array_filter(self::getAllFilters(), function (string $filter) use ($identity) {
            return self::isActive($filter, $identity);
        }));
    }

    public static function toggle(string $filter, Session $session): bool
    {
        $newValue = !$session->read(self::SESSION_KEY . '.' . $filter);
        if ($newValue) {
            $session->write(self::SESSION_KEY . '.' . $filter, true);
        } else {
            $session->delete(self::SESSION_KEY . '.' . $filter);
        }
        return $newValue;
    }

    /**
     * Teil von Cache-Schlüsseln (z. B. Kategorien-Menü mit Produktanzahl).
     */
    public static function getCacheKeyPart(mixed $identity): string
    {
        $activeFilters = self::getActiveFilters($identity);
        if (empty($activeFilters)) {
            return 'sf-none';
        }
        $result = 'sf-' . join('-', $activeFilters);
        if (in_array(self::FILTER_FAVORITES, $activeFilters, true)) {
            $productIds = FavoriteService::getProductIdsForCustomer($identity->getId());
            sort($productIds);
            $result .= '-' . substr(md5(join(',', $productIds)), 0, 10);
        }
        return $result;
    }

    /**
     * Wendet die aktiven Filter auf die Parameter von CatalogService::getProducts an.
     *
     * @param array<int|string>|null $filterByProductIds
     * @return array{0: bool, 1: bool, 2: array<int|string>|null}
     */
    public static function applyToCatalogParams(
        mixed $identity,
        bool $filterByNewProducts,
        bool $filterByDiscountedProducts,
        ?array $filterByProductIds,
    ): array
    {
        foreach (self::getActiveFilters($identity) as $filter) {
            switch ($filter) {
                case self::FILTER_NEW:
                    $filterByNewProducts = true;
                    break;
                case self::FILTER_DISCOUNTED:
                    $filterByDiscountedProducts = true;
                    break;
                case self::FILTER_FAVORITES:
                    $favoriteProductIds = FavoriteService::getProductIdsForCustomer($identity->getId());
                    if ($filterByProductIds === null) {
                        $filterByProductIds = $favoriteProductIds;
                    } else {
                        $filterByProductIds = array_values(array_intersect(array_map('intval', $filterByProductIds), $favoriteProductIds));
                    }
                    break;
            }
        }
        return [$filterByNewProducts, $filterByDiscountedProducts, $filterByProductIds];
    }

}
