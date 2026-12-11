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

use App\Model\Entity\Block;
use Cake\Core\Configure;

/**
 * Produkte für die Startseiten-Blockart "Produkte" (immer als Slider mit MIN_PRODUCTS bis MAX_PRODUCTS Produkten).
 *
 * Inhalt "Beliebt": manuell markierte Produkte zuerst, dann die Auswertung "Gerade beliebt" (PopularProductService).
 * Inhalt "Neu": Produkte mit dem Kennzeichen "Neu", wie auf der Seite "Neue Produkte".
 * Es zählen nur Produkte, die der Katalog gerade zeigt (online, bestellbar, keine Lieferpause).
 *
 * Fallback: Liefert die Quelle keine Produkte, werden MAX_PRODUCTS zufällige Produkte gezeigt; liefert sie weniger als
 * MIN_PRODUCTS, wird mit zufälligen Produkten auf MIN_PRODUCTS aufgefüllt. Die Zufallsauswahl kommt aus dem
 * Katalog-Cache und bleibt damit einen Tag lang gleich.
 */
class HomeProductBlockService
{

    public const MIN_PRODUCTS = 4;
    public const MAX_PRODUCTS = 6;

    private const MAX_VALIDATIONS = 30;

    private CatalogService $catalogService;

    public function __construct(?CatalogService $catalogService = null)
    {
        $this->catalogService = $catalogService ?? new CatalogService();
    }

    /**
     * @return list<\App\Model\Entity\Product> aufbereitet mit CatalogService::prepareProducts()
     */
    public function getProducts(string $source): array
    {
        $products = match ($source) {
            Block::PRODUCT_SOURCE_NEW => $this->getNewProducts(),
            default => $this->getProductsByIds((new PopularProductService())->getPopularProductIds()),
        };
        $products = $this->complete($products);
        if ($products === []) {
            return [];
        }
        return $this->catalogService->prepareProducts($products);
    }

    /**
     * Seite "Beliebt": dieselben Produkte wie der Startseiten-Block "Beliebt" (manuell markierte zuerst, dann die
     * Auswertung), aber ohne Höchstzahl und ohne Auffüllen mit Zufallsprodukten.
     *
     * @return list<\App\Model\Entity\Product> nicht aufbereitet (für Anzahl und Seite)
     */
    public function getPopularProductsForPage(): array
    {
        $categoryId = Configure::read('app.categoryAllProducts');
        $products = [];
        foreach ((new PopularProductService())->getPopularProductIds() as $productId) {
            // gleiche Abfrage wie auf der Produktseite: nur online, bestellbar und nicht in einer Lieferpause
            $result = $this->catalogService->getProducts($categoryId, false, '', $productId);
            if (is_array($result) && $result !== []) {
                $products[] = $result[0];
            }
        }
        return $products;
    }

    /**
     * Höchstens MAX_PRODUCTS übernehmen; ohne Treffer MAX_PRODUCTS zufällige, mit weniger als MIN_PRODUCTS auffüllen.
     *
     * @param list<\App\Model\Entity\Product> $products in der Reihenfolge der Quelle
     * @return list<\App\Model\Entity\Product>
     */
    public function complete(array $products): array
    {
        $products = array_slice($products, 0, self::MAX_PRODUCTS);
        $count = count($products);
        if ($count >= self::MIN_PRODUCTS) {
            return $products;
        }
        $target = $count === 0 ? self::MAX_PRODUCTS : self::MIN_PRODUCTS;

        $usedIds = [];
        foreach ($products as $product) {
            $usedIds[(int) $product->id_product] = true;
        }
        foreach ($this->getRandomProducts() as $randomProduct) {
            if (count($products) >= $target) {
                break;
            }
            if (isset($usedIds[(int) $randomProduct->id_product])) {
                continue;
            }
            $usedIds[(int) $randomProduct->id_product] = true;
            $products[] = $randomProduct;
        }
        return $products;
    }

    /**
     * @return list<\App\Model\Entity\Product>
     */
    private function getNewProducts(): array
    {
        $products = $this->catalogService->getProducts(Configure::read('app.categoryAllProducts'), true);
        return is_array($products) ? array_slice($products, 0, self::MAX_PRODUCTS) : [];
    }

    /**
     * @param list<int> $productIds
     * @return list<\App\Model\Entity\Product>
     */
    private function getProductsByIds(array $productIds): array
    {
        $categoryId = Configure::read('app.categoryAllProducts');
        $products = [];
        $validations = 0;
        foreach ($productIds as $productId) {
            if (count($products) >= self::MAX_PRODUCTS || $validations >= self::MAX_VALIDATIONS) {
                break;
            }
            $validations++;
            // gleiche Abfrage wie auf der Produktseite: nur online, bestellbar und nicht in einer Lieferpause
            $result = $this->catalogService->getProducts($categoryId, false, '', $productId);
            if (is_array($result) && $result !== []) {
                $products[] = $result[0];
            }
        }
        return $products;
    }

    /**
     * Online und bestellbare Produkte in zufälliger Reihenfolge.
     *
     * @return list<\App\Model\Entity\Product>
     */
    private function getRandomProducts(): array
    {
        $products = $this->catalogService->getProducts(Configure::read('app.categoryAllProducts'), false, '', 0, false, false, 0, 1, true);
        return is_array($products) ? $products : [];
    }

}
