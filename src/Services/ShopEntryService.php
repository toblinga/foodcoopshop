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
 */
namespace App\Services;

use Cake\Core\Configure;
use Cake\ORM\TableRegistry;

/**
 * Einstieg in den Shop (/shop): "Deine Favoriten" (nur eingeloggt), "Im Angebot" und "Beliebt" statt aller Produkte.
 *
 * Jedes Produkt kommt nur einmal vor, im ersten passenden Abschnitt (die HTML-IDs "pw-<id>" müssen eindeutig sein).
 * Leere Abschnitte entfallen. Ergeben "Im Angebot" und "Beliebt" zusammen weniger als MIN_PRODUCTS Produkte, zeigt
 * /shop den ganzen Katalog (siehe CategoriesController::detail).
 */
class ShopEntryService
{

    public const MIN_PRODUCTS = 4;
    public const MAX_PRODUCTS_PER_SECTION = 12;

    private CatalogService $catalogService;

    public function __construct(
        private readonly mixed $identity,
        ?CatalogService $catalogService = null,
    ) {
        $this->catalogService = $catalogService ?? new CatalogService();
    }

    /**
     * @return list<array{title: string, products: list<\App\Model\Entity\Product>, showAllLabel: string|null, showAllUrl: string|null}>|null
     *      Produkte aufbereitet mit CatalogService::prepareProducts(); null = zu wenige Produkte, ganzen Katalog zeigen
     */
    public function getSections(): ?array
    {
        $categoryId = Configure::read('app.categoryAllProducts');

        // gleiche Auswahl wie auf den Seiten "Im Angebot" und "Beliebt"
        $offers = $this->catalogService->getProducts($categoryId, filterByDiscountedProducts: true);
        $popularProducts = (new HomeProductBlockService($this->catalogService))->getPopularProductsForPage();

        $productIds = array_merge($this->getProductIds($offers), $this->getProductIds($popularProducts));
        if (count(array_unique($productIds)) < self::MIN_PRODUCTS) {
            return null;
        }

        $sections = [];
        $usedProductIds = [];

        $favoritesSection = $this->getFavoritesSection();
        if ($favoritesSection !== null) {
            $sections[] = $favoritesSection;
            $usedProductIds = $this->getProductIds($favoritesSection['products']);
        }

        $offersCount = (int) $this->catalogService->getProducts($categoryId, countMode: true, filterByDiscountedProducts: true);
        $offers = array_slice($this->withoutProductIds($offers, $usedProductIds), 0, self::MAX_PRODUCTS_PER_SECTION);
        if ($offers !== []) {
            $hasMoreOffers = $offersCount > self::MAX_PRODUCTS_PER_SECTION;
            $sections[] = [
                'title' => __('Discounted_products'),
                'products' => $this->catalogService->prepareProducts($offers),
                'showAllLabel' => $hasMoreOffers ? __('Show_all_offers_{0}', [$offersCount]) : null,
                'showAllUrl' => $hasMoreOffers ? Configure::read('app.slugHelper')->getDiscountedProducts() : null,
            ];
            $usedProductIds = array_merge($usedProductIds, $this->getProductIds($offers));
        }

        $popularProducts = $this->withoutProductIds($popularProducts, $usedProductIds);
        if ($popularProducts !== []) {
            $sections[] = [
                'title' => __('Popular_products'),
                'products' => $this->catalogService->prepareProducts($popularProducts),
                'showAllLabel' => null,
                'showAllUrl' => null,
            ];
        }

        return $sections;
    }

    /**
     * Gleiche Auswahl wie auf der Seite "Favoriten": nur Produkte, die gerade online und bestellbar sind.
     *
     * @return array{title: string, products: list<\App\Model\Entity\Product>, showAllLabel: string|null, showAllUrl: string|null}|null
     */
    public function getFavoritesSection(): ?array
    {
        if (!FavoriteService::isAvailableForIdentity($this->identity)) {
            return null;
        }

        $favorites = $this->catalogService->getProducts(
            Configure::read('app.categoryAllProducts'),
            filterByProductIds: FavoriteService::getProductIdsForCustomer((int) $this->identity->getId()),
            onlyOrderableProducts: true,
        );
        if ($favorites === []) {
            return null;
        }
        $favoritesCount = (int) $this->catalogService->getProducts(
            Configure::read('app.categoryAllProducts'),
            countMode: true,
            filterByProductIds: FavoriteService::getProductIdsForCustomer((int) $this->identity->getId()),
            onlyOrderableProducts: true,
        );

        $hasMoreFavorites = $favoritesCount > self::MAX_PRODUCTS_PER_SECTION;
        return [
            'title' => __('Your_favorites'),
            'products' => $this->catalogService->prepareProducts(array_slice($favorites, 0, self::MAX_PRODUCTS_PER_SECTION)),
            'showAllLabel' => $hasMoreFavorites ? __('Show_all_favorites_{0}', [$favoritesCount]) : null,
            'showAllUrl' => $hasMoreFavorites ? Configure::read('app.slugHelper')->getFavorites() : null,
        ];
    }

    /**
     * Kategorien als Kacheln für das Handy (unter den Produkten, über "Alle Produkte anzeigen").
     * Nur Hauptkategorien mit gerade sichtbaren Produkten.
     *
     * @return list<array{name: string, url: string}>
     */
    public function getCategoryTiles(): array
    {
        $categoriesTable = TableRegistry::getTableLocator()->get('Categories');
        $tiles = [];
        /** @var \App\Model\Entity\Category $category */
        foreach ($categoriesTable->getThreaded(['Categories.active' => APP_ON]) as $category) {
            $productCount = (int) $this->catalogService->getProducts((int) $category->id_category, countMode: true);
            if ($productCount === 0) {
                continue;
            }
            $tiles[] = [
                'name' => self::removeSortNumber((string) $category->name),
                'url' => Configure::read('app.slugHelper')->getCategoryDetail((int) $category->id_category, (string) $category->name),
            ];
        }
        return $tiles;
    }

    /**
     * Entfernt die Sortiernummer am Anfang eines Kategorienamens, z. B. "02. Gemüse" => "Gemüse".
     */
    public static function removeSortNumber(string $name): string
    {
        return trim((string) preg_replace('/^\d+\.\s*/', '', $name));
    }

    /**
     * @param list<\App\Model\Entity\Product> $products
     * @param list<int> $productIds
     * @return list<\App\Model\Entity\Product>
     */
    public function withoutProductIds(array $products, array $productIds): array
    {
        return array_values(array_filter($products, fn($product) => !in_array((int) $product->id_product, $productIds, true)));
    }

    /**
     * @param list<\App\Model\Entity\Product> $products
     * @return list<int>
     */
    public function getProductIds(array $products): array
    {
        return array_map(fn($product) => (int) $product->id_product, $products);
    }

}
