<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 3.5.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @author        Mario Rothauer <office@foodcoopshop.com>
 * @copyright     Copyright (c) Mario Rothauer, https://www.rothauer-it.com
 * @link          https://www.foodcoopshop.com
 */
namespace App\Services;

use Cake\I18n\I18n;
use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\Utility\Hash;
use Cake\Database\Query;
use Cake\Utility\Security;
use App\Services\DeliveryRhythmService;
use Cake\Database\Expression\QueryExpression;
use Cake\Database\Expression\StringExpression;
use Cake\Routing\Router;
use Cake\I18n\Date;
use Cake\ORM\TableRegistry;
use Cake\ORM\Query\SelectQuery;

class CatalogService
{

    protected mixed $identity;
    public bool $showOnlyProductsForNextWeekFilterEnabled = true;

    const int MAX_PRODUCTS_PER_PAGE = 100;
    const string BARCODE_WITH_WEIGHT_PREFIX = '27';
    const string BARCODE_WITH_WEIGHT_PREFIX_INHOUSE = '21';

    public function __construct()
    {
        $this->identity = Router::getRequest()->getAttribute('identity');
    }

    /**
     * Admin oder Superadmin eingeloggt (nicht Hersteller, nicht Kunde)
     */
    public function isAdminIdentity(): bool
    {
        return $this->identity !== null && ($this->identity->isAdmin() || $this->identity->isSuperadmin());
    }

    public function showOnlyProductsForNextWeekFilterEnabled(): bool
    {
        return $this->identity !== null
            && Configure::read('appDb.FCS_SHOW_ONLY_PRODUCTS_FOR_NEXT_WEEK_FILTER_ENABLED')
            && !OrderCustomerService::isOrderForDifferentCustomerMode()
            && !Configure::read('appDb.FCS_CUSTOMER_CAN_SELECT_PICKUP_DAY');
    }

    public function getPagesCount(int $totalProductCount): int
    {
        return (int) ceil($totalProductCount / self::MAX_PRODUCTS_PER_PAGE);
    }

    /**
     * @param array<int|string>|null $filterByProductIds nur diese Produkte (z. B. Favoriten), null = kein Filter
     * @param bool $keepOrderOfProductIds Reihenfolge von $filterByProductIds übernehmen statt nach Name (z. B. Rangfolge der Suche)
     * @param bool $onlyOrderableProducts nur Produkte, die gerade bestellbar sind (keine Lieferpause, nicht ausverkauft, Bestellschluss nicht vorbei)
     * @param bool $includeOfflineProductsForAdmin Admin/Superadmin sehen auch offline Produkte (inaktiv oder außerhalb des Online-Zeitraums), sonst ohne Wirkung
     * @return list<\App\Model\Entity\Product>|int
     */
    public function getProducts(
        int|string $categoryId,
        bool $filterByNewProducts = false,
        string $keyword = '',
        int $productId = 0,
        bool $countMode = false,
        bool $getOnlyStockProducts = false,
        int $manufacturerId = 0,
        int $page = 1,
        bool $randomize = false,
        bool $filterByDiscountedProducts = false,
        ?array $filterByProductIds = null,
        bool $onlyOrderableProducts = false,
        bool $keepOrderOfProductIds = false,
        bool $includeOfflineProductsForAdmin = false,
        ): array|int
    {
        $includeOfflineProducts = $includeOfflineProductsForAdmin && $this->isAdminIdentity();

        // Favoriten: leere Liste ergibt keine Produkte (kein "IN ()")
        if ($filterByProductIds !== null && empty($filterByProductIds)) {
            return $countMode ? 0 : [];
        }
        if ($filterByProductIds !== null) {
            $filterByProductIds = array_values(array_unique(array_map('intval', $filterByProductIds)));
            if (!$keepOrderOfProductIds) {
                sort($filterByProductIds);
            }
        }

        $cacheKey = join('_', [
            'Catalog_getProducts',
            'categoryId-' . $categoryId,
            'isLoggedIn-' . ((int) ($this->identity !== null)),
            'fdc-' . (OrderCustomerService::isOrderForDifferentCustomerMode() || OrderCustomerService::isSelfServiceModeByUrl()),
            'fbnp-' . $filterByNewProducts,
            'fbdp-' . $filterByDiscountedProducts,
            'fbpids-' . ($filterByProductIds !== null ? substr(md5(join(',', $filterByProductIds)), 0, 10) : ''),
            'oop-' . $onlyOrderableProducts,
            'koop-' . $keepOrderOfProductIds,
            'offl-' . (int) $includeOfflineProducts,
            'randomize-' . $randomize,
            'sopffdd-' . ($this->identity !== null ? $this->identity->show_only_products_for_next_week : 0),
            'keywords-' . substr(md5($keyword), 0, 10),
            'pId-' . $productId,
            'mId-' . $manufacturerId,
            'gosp-' . $this->getOnlyStockProductsRespectingConfiguration($getOnlyStockProducts),
            // früherer Bestellschluss: Zustand wechselt mit dem Tag (auch bei Testzeit)
            'eod-' . EarlyOrderDeadlineService::getCurrentDay(),
            'page-' . $page,
            'cm-' . $countMode,
            'date-' . date('Y-m-d'),
            // Online-Zeitraum: neuer Schlüssel, sobald ein "online von" erreicht oder ein "online bis" überschritten ist
            'op-' . ProductOnlinePeriodService::getCatalogCacheKeyPart(),
        ]);
        $products = Cache::read($cacheKey);

        if ($products === null) {
            $query = $this->getQuery($categoryId, $filterByNewProducts, $keyword, $productId, $getOnlyStockProducts, $manufacturerId, $randomize, $filterByDiscountedProducts, $includeOfflineProducts);
            if ($filterByProductIds !== null) {
                $query->where(['Products.id_product IN' => $filterByProductIds]);
            }
            $products = $query->toArray();
            if ($filterByProductIds !== null && $keepOrderOfProductIds) {
                $positions = array_flip($filterByProductIds);
                usort($products, fn ($a, $b) => $positions[$a->id_product] <=> $positions[$b->id_product]);
            }
            $products = $this->hideProductsWithActivatedDeliveryRhythmOrDeliveryBreak($products);
            // früherer Bestellschluss: nach dem eigenen Bestellschluss bis zum Beginn der nächsten Bestellrunde
            // ausblenden bzw. als nicht bestellbar markieren (Einstellung des Herstellers)
            $products = (new EarlyOrderDeadlineService())->applyToProducts($products);
            $products = $this->removeProductIfAllAttributesRemovedDueToNoPurchasePrice($products);
            $products = $this->removeProductIfShowOnlyProductsForNextWeekEnabled($products);
            $products = $this->addOrderedProductsTotalAmount($products);
            if ($onlyOrderableProducts) {
                $products = array_values(array_filter($products, [FavoriteService::class, 'isOrderable']));
            }
            if (!$countMode) {
                $offset = $page * self::MAX_PRODUCTS_PER_PAGE - self::MAX_PRODUCTS_PER_PAGE;
                $products = array_slice($products, $offset, self::MAX_PRODUCTS_PER_PAGE);
            }
            Cache::write($cacheKey, $products);
        }

        $result = $products;
        if ($countMode) {
            $result = count($products);
        }
        return $result;

    }

    /**
     * @return list<\App\Model\Entity\Product>|int
     */
    public function getProductsByManufacturerId(int $manufacturerId, bool $countMode = false, int $page = 1): array|int
    {
        return $this->getProducts(0, false, '', 0, $countMode, false, $manufacturerId, $page);
    }

    public function getOnlyStockProductsRespectingConfiguration(bool $getOnlyStockProducts): bool
    {

        if (Configure::read('appDb.FCS_SHOW_NON_STOCK_PRODUCTS_IN_INSTANT_ORDERS')) {
            if (OrderCustomerService::isOrderForDifferentCustomerMode()) {
                $getOnlyStockProducts = true;
            }
        }

        return $getOnlyStockProducts;

    }

    /**
     * @return SelectQuery<\App\Model\Entity\Product>
     */
    protected function getQuery(
        int|string $categoryId,
        bool $filterByNewProducts,
        string $keyword,
        int $productId,
        bool $getOnlyStockProducts,
        int $manufacturerId,
        bool $randomize=false,
        bool $filterByDiscountedProducts = false,
        bool $includeOfflineProducts = false,
        ): SelectQuery
    {

        $productsTable = TableRegistry::getTableLocator()->get('Products');

        $query = $productsTable->find('all');
        $query = $this->addContains($query);
        if ($keyword == '') {
            if ($randomize) {
                $query = $this->addOrderByRand($query);
            } else {
                $query = $this->addOrder($query);
            }
        }
        if ($keyword != '') {
            $query = $this->addOrderKeyword($query, $keyword);
        }
        $query = $this->addDefaultConditions($query, $includeOfflineProducts);
        $query = $this->addSelectFields($query);
        $query = $this->addPurchasePriceIsSetFilter($query);
        $query = $this->addProductIdFilter($query, $productId);
        $query = $this->addCategoryIdFilter($query, $categoryId);
        $query = $this->addManufacturerIdFilter($query, $manufacturerId);

        $getOnlyStockProducts = $this->getOnlyStockProductsRespectingConfiguration($getOnlyStockProducts);
        $query = $this->addGetOnlyStockProductsFilter($query, $getOnlyStockProducts);
        $query = $this->addNewProductsFilter($query, $filterByNewProducts);
        if ($filterByDiscountedProducts) {
            $query = ProductDiscountService::addActiveDiscountCondition($query);
        }
        $query = $this->addKeywordFilter($query, $keyword);

        /** @var SelectQuery<\App\Model\Entity\Product> $query */
        return $query;

    }

    /**
     * @template T of array|\Cake\Datasource\EntityInterface
     * @param SelectQuery<T> $query
     * @return SelectQuery<T>
     */
    protected function addOrderKeyword(SelectQuery $query, string $keyword): SelectQuery
    {

        $query->orderByDesc(function (QueryExpression $exp, Query $query) use ($keyword) {
            return $exp->case()
                ->when($query->expr()->like('Products.name', $keyword.'%'))->then(20) //list product "Birnensaft" before "Apfel-Birnesaft" for keyword "Birnensaft"
                ->when($query->expr()->like('Products.name', '%'.$keyword.'%'))->then(10)
                ->when($query->expr()->in('Products.id_product', $this->getProductIdsByAttributeNameQuery($query, $keyword)))->then(5) // found only by variant name; integers (not strings) so that 5 is sorted below 10 and 20
                ->else(0);
            }
        );

        $query->orderBy([
            'Products.name' => 'ASC',
        ]);

        return $query;

    }

    /**
     * @template T of array|\Cake\Datasource\EntityInterface
     * @param SelectQuery<T> $query
     * @return SelectQuery<T>
     */
    protected function addOrder(SelectQuery $query): SelectQuery
    {
        $query->orderBy([
            'Products.name' => 'ASC',
            'Images.id_image' => 'DESC',
        ]);
        return $query;
    }

    /**
     * @template T of array|\Cake\Datasource\EntityInterface
     * @param SelectQuery<T> $query
     * @return SelectQuery<T>
     */
    protected function addOrderByRand(SelectQuery $query): SelectQuery
    {
        $query->orderBy(['RAND()']);
        return $query;
    }

    /**
     * @template T of array|\Cake\Datasource\EntityInterface
     * @param SelectQuery<T> $query
     * @return SelectQuery<T>
     */
    protected function addSelectFields(SelectQuery $query): SelectQuery
    {
        $productsTable = TableRegistry::getTableLocator()->get('Products');
        $depositProductsTable = TableRegistry::getTableLocator()->get('DepositProducts');
        $taxesTable = TableRegistry::getTableLocator()->get('Taxes');
        $manufacturersTable = TableRegistry::getTableLocator()->get('Manufacturers');
        $unitProductsTable = TableRegistry::getTableLocator()->get('UnitProducts');
        $stockAvailablesTable = TableRegistry::getTableLocator()->get('StockAvailables');

        $query
            ->select('Products.id_product')->distinct()
            ->select($productsTable)
            ->select($depositProductsTable)
            ->select(['Images.id_image', 'Images.credit'])
            ->select($taxesTable)
            ->select($manufacturersTable)
            ->select($unitProductsTable)
            ->select($stockAvailablesTable);

        return $query;
    }

    /**
     * @template T of array|\Cake\Datasource\EntityInterface
     * @param SelectQuery<T> $query
     * @return SelectQuery<T>
     */
    protected function addContains(SelectQuery $query): SelectQuery
    {
        $query->contain([
            'Images',
            'DepositProducts',
            'Manufacturers',
            'StockAvailables' => [
                'conditions' => [
                    'StockAvailables.id_product_attribute' => 0
                ]
            ],
            'UnitProducts',
            'Taxes',
            'ProductAttributes',
            'ProductAttributes.StockAvailables' => [
                'conditions' => [
                    'StockAvailables.id_product_attribute > 0'
                ]
            ],
            'ProductAttributes.DepositProductAttributes',
            'ProductAttributes.UnitProductAttributes',
            'ProductAttributes.ProductAttributeCombinations.Attributes',
        ]);
        return $query;
    }

    /**
     * @template T of array|\Cake\Datasource\EntityInterface
     * @param SelectQuery<T> $query
     * @return SelectQuery<T>
     */
    protected function addDefaultConditions(SelectQuery $query, bool $includeOfflineProducts = false): SelectQuery
    {
        if ($this->identity === null) {
            $query->where([
                'Manufacturers.is_private' => APP_OFF,
            ]);
        }

        $query->where([
            'Manufacturers.active' => APP_ON,
        ]);

        // nur Admin/Superadmin in der Suche: offline Produkte (inaktiv oder außerhalb des Online-Zeitraums) anzeigen
        if ($includeOfflineProducts) {
            return $query;
        }

        $query->where([
            'Products.active' => APP_ON,
        ]);

        // Online-Zeitraum (online von / online bis): gilt für Katalog, Suche, Kategorien, Hersteller, Neue Produkte,
        // Startseite, Produktseite, Sofortbestellung und Selbstbedienung
        $query = ProductOnlinePeriodService::addOnlinePeriodConditions($query);

        return $query;
    }

    /**
     * @template T of array|\Cake\Datasource\EntityInterface
     * @param SelectQuery<T> $query
     * @return SelectQuery<T>
     */
    protected function addManufacturerIdFilter(SelectQuery $query, int $manufacturerId): SelectQuery
    {
        if ($manufacturerId == 0) {
            return $query;
        }

        $query->where([
            'Manufacturers.id_manufacturer' => $manufacturerId,
        ]);

        return $query;

    }

    /**
     * @template T of array|\Cake\Datasource\EntityInterface
     * @param SelectQuery<T> $query
     * @return SelectQuery<T>
     */
    protected function addProductIdFilter(SelectQuery $query, int $productId): SelectQuery
    {
        if ($productId == 0) {
            return $query;
        }

        $query->where([
            'Products.id_product' => $productId,
        ]);

        return $query;

    }

    /**
     * @template T of array|\Cake\Datasource\EntityInterface
     * @param SelectQuery<T> $query
     * @return SelectQuery<T>
     */
    protected function addCategoryIdFilter(SelectQuery $query, int|string $categoryId): SelectQuery
    {
        if ($categoryId == 0) {
            return $query;
        }

        $query->innerJoinWith('CategoryProducts', function ($q) use ($categoryId) {
            return $q->where(['CategoryProducts.id_category' => $categoryId]);
        });

        return $query;

    }

    /**
     * @template T of array|\Cake\Datasource\EntityInterface
     * @param SelectQuery<T> $query
     * @return SelectQuery<T>
     */
    protected function addGetOnlyStockProductsFilter(SelectQuery $query, bool $getOnlyStockProducts): SelectQuery
    {
        if (!$getOnlyStockProducts) {
            return $query;
        }

        $query->where(function (QueryExpression $exp, Query $q) {
            return $exp->and([
                $q->expr()->eq('Manufacturers.stock_management_enabled', APP_ON),
                $q->expr()->eq('Products.is_stock_product', APP_ON),
            ]);
        });

        return $query;

    }

    /**
     * @template T of array|\Cake\Datasource\EntityInterface
     * @param SelectQuery<T> $query
     * @return SelectQuery<T>
     */
    protected function addNewProductsFilter(SelectQuery $query, bool $filterByNewProducts): SelectQuery
    {
        if (!$filterByNewProducts) {
            return $query;
        }

        $query->where(function (QueryExpression $exp) {
            return $exp->gt('Products.new', Date::now()->subDays((int) Configure::read('appDb.FCS_DAYS_SHOW_PRODUCT_AS_NEW'))->format('Y-m-d'));
        });

        return $query;
    }

    /**
     * @template T of array|\Cake\Datasource\EntityInterface
     * @param SelectQuery<T> $query
     * @return SelectQuery<T>
     */
    protected function addPurchasePriceIsSetFilter(SelectQuery $query): SelectQuery
    {
        if (!Configure::read('appDb.FCS_PURCHASE_PRICE_ENABLED')) {
            return $query;
        }

        $purchasePriceProductsTable = TableRegistry::getTableLocator()->get('PurchasePriceProducts');
        $query->select(['system_bar_code' => $this->getProductIdentifierField()]);
        $query->select($purchasePriceProductsTable);
        $query->contain([
            'PurchasePriceProducts',
            'ProductAttribute',
            'ProductAttributes.PurchasePriceProductAttributes',
        ]);

        $query->where(function (QueryExpression $exp, Query $q) {
            return $exp->or([
                $q->expr()->isNotNull('ProductAttribute.id_product'),
                $exp->or([
                    $exp->and([
                        $q->expr()->eq('UnitProducts.price_per_unit_enabled', APP_ON),
                        $q->expr()->isNotNull('UnitProducts.purchase_price_incl_per_unit'),
                    ]),
                    $q->expr()->isNotNull('PurchasePriceProducts.price'),
                ]),
            ]);
        });

        $query->contain([
            'ProductAttributes' => [
                'conditions' => function(QueryExpression $exp, Query $q) {
                    return $exp->or([
                        $exp->and([
                            $q->expr()->eq('UnitProductAttributes.price_per_unit_enabled', APP_ON),
                            $q->expr()->isNotNull('UnitProductAttributes.purchase_price_incl_per_unit'),
                        ]),
                        $exp->and([
                            $q->expr()->isNotNull('PurchasePriceProductAttributes.price'),
                        ]),
                    ]);
                }
            ],
        ]);

        return $query;

    }

    /**
     * @template T of array|\Cake\Datasource\EntityInterface
     * @param SelectQuery<T> $query
     * @return SelectQuery<T>
     */
    protected function addKeywordFilter(SelectQuery $query, string $keyword): SelectQuery
    {
        if ($keyword == '') {
            return $query;
        }

        if (Configure::read('appDb.FCS_SELF_SERVICE_MODE_FOR_STOCK_PRODUCTS_ENABLED')) {
            $barcodeProductsTable = TableRegistry::getTableLocator()->get('BarcodeProducts');
            $query->select(['system_bar_code' => $this->getProductIdentifierField()]);
            $query->select($barcodeProductsTable);
            $query->contain([
                'BarcodeProducts',
                'ProductAttributes.BarcodeProductAttributes',
            ]);
            $query->leftJoinWith('ProductAttributes.BarcodeProductAttributes');
        }

        $query->where(function (QueryExpression $exp, Query $q) use($keyword) {
            $searchValue = '%' . $keyword . '%';
            if (I18n::getLocale() == 'de_DE') {
                $searchValue = new StringExpression('%'.$keyword.'%', 'utf8mb4_german2_ci');
            }
            $or = [
                $q->expr()->like('Products.name', $searchValue),
                $q->expr()->like('Products.description_short', $searchValue),
                $q->expr()->eq('Products.id_product', (int) $keyword),
                $q->expr()->in('Products.id_product', $this->getProductIdsByAttributeNameQuery($q, $keyword)),
            ];
            if (Configure::read('appDb.FCS_SELF_SERVICE_MODE_FOR_STOCK_PRODUCTS_ENABLED')) {
                $or = array_merge($or, [
                    $q->expr()->eq('BarcodeProducts.barcode', $keyword),
                    $q->expr()->eq('BarcodeProductAttributes.barcode', $keyword),
                ]);
                // fixes https://github.com/foodcoopshop/foodcoopshop/issues/938
                if (strlen($keyword) == 8) {
                    $or = array_merge($or, [
                        $q->expr()->like($this->getProductIdentifierField(), strtolower(substr($keyword, 0, 4))),
                    ]);
                }
                if ($this->hasABarcodeWeightPrefix($keyword)) {
                    $productBarcodeWithoutWeight = $this->getBarcodeWeightFilledWithNull($keyword);
                    $or = array_merge($or, [
                        $q->expr()->eq('BarcodeProducts.barcode', $productBarcodeWithoutWeight),
                        $q->expr()->eq('BarcodeProductAttributes.barcode', $productBarcodeWithoutWeight),
                    ]);
				}
            }
            return $exp->or($or);
        });

        return $query;

    }

    /**
     * Subquery: ids of products having at least one variant whose attribute name contains the keyword.
     * Used as IN condition, therefore products with several matching variants are not duplicated.
     */
    protected function getProductIdsByAttributeNameQuery(Query $query, string $keyword): Query
    {
        $searchValue = '%' . $keyword . '%';
        if (I18n::getLocale() == 'de_DE') {
            $searchValue = new StringExpression('%'.$keyword.'%', 'utf8mb4_german2_ci');
        }
        $locator = TableRegistry::getTableLocator();
        return $query->getConnection()->selectQuery(['KeywordProductAttributes.id_product'])
            ->from(['KeywordProductAttributes' => $locator->get('ProductAttributes')->getTable()])
            ->innerJoin(
                ['KeywordProductAttributeCombinations' => $locator->get('ProductAttributeCombinations')->getTable()],
                'KeywordProductAttributeCombinations.id_product_attribute = KeywordProductAttributes.id_product_attribute',
            )
            ->innerJoin(
                ['KeywordAttributes' => $locator->get('Attributes')->getTable()],
                'KeywordAttributes.id_attribute = KeywordProductAttributeCombinations.id_attribute',
            )
            ->where(function (QueryExpression $exp) use ($searchValue) {
                return $exp->like('KeywordAttributes.name', $searchValue);
            });
    }

    /**
     * @param list<\App\Model\Entity\Product> $products
     * @return list<\App\Model\Entity\Product>
     */
    protected function addOrderedProductsTotalAmount(array $products): array
    {

        if (!Configure::read('app.showOrderedProductsTotalAmountInCatalog')) {
            return $products;
        }

        if ($this->identity === null) {
            return $products;
        }

        if (OrderCustomerService::isOrderForDifferentCustomerMode() || OrderCustomerService::isSelfServiceModeByUrl()) {
            return $products;
        }

        $orderDetailsTable = TableRegistry::getTableLocator()->get('OrderDetails');

        $deliveryRhytmService = new DeliveryRhythmService();
        $i = -1;
        foreach($products as $product) {
            $i++;
            $pickupDay = $deliveryRhytmService->getNextDeliveryDayForProduct($product);
            if (empty($product->product_attributes)) {
                $product->ordered_total_amount = $orderDetailsTable->getTotalOrderDetails($pickupDay, $product->id_product, 0);
            } else {
                foreach($product->product_attributes as &$attribute) {
                    $attribute->ordered_total_amount = $orderDetailsTable->getTotalOrderDetails($pickupDay, $product->id_product, $attribute->id_product_attribute);
                }
            }
        }

        return $products;

    }

    /**
     * @param \App\Model\Entity\Product[] $products
     * @param list<\App\Model\Entity\Product> $products
     * @return list<\App\Model\Entity\Product>
     */
    protected function removeProductIfShowOnlyProductsForNextWeekEnabled(array $products): array
    {
        if ($this->identity === null ||
            !$this->showOnlyProductsForNextWeekFilterEnabled ||
            Configure::read('appDb.FCS_SHOW_ONLY_PRODUCTS_FOR_NEXT_WEEK_FILTER_ENABLED') == 0 ||
            OrderCustomerService::isOrderForDifferentCustomerMode() ||
            !$this->identity->show_only_products_for_next_week) {
            return $products;
        }

        $i = -1;
        foreach($products as $product) {
            $i++;
            $nextDeliveryDayOfProduct = (new DeliveryRhythmService())->getNextDeliveryDayForProduct($product);
            $nextDeliveryDayGlobal = date(Configure::read('app.timeHelper')->getI18Format('DatabaseAlt'), (new DeliveryRhythmService())->getDeliveryDayByCurrentDay());
            if ($nextDeliveryDayOfProduct != $nextDeliveryDayGlobal) {
                unset($products[$i]);
            }
        }
        $products = array_values($products);
        return $products;
    }

    /**
     * @param \App\Model\Entity\Product[] $products
     * @param list<\App\Model\Entity\Product> $products
     * @return list<\App\Model\Entity\Product>
     */
    protected function removeProductIfAllAttributesRemovedDueToNoPurchasePrice(array $products): array
    {
        if (!Configure::read('appDb.FCS_PURCHASE_PRICE_ENABLED')) {
            return $products;
        }

        $productAttributes = Cache::remember('productAttributes', function() {
            $productAttributesTable = TableRegistry::getTableLocator()->get('ProductAttributes');
            return $productAttributesTable->find('all')
                ->select(['ProductAttributes.id_product'])
                ->groupBy('ProductAttributes.id_product')
                ->toArray();
        });
        $productIdsWithAttributes = Hash::extract($productAttributes, '{n}.id_product');
        $i = -1;
        foreach($products as $product) {
            $i++;
            if (empty($product->product_attributes) && in_array($product->id_product, $productIdsWithAttributes)) {
                unset($products[$i]);
            }
        }
        $products = array_values($products);
        return $products;
    }

    /**
     * @param \App\Model\Entity\Product[] $products
     * @param list<\App\Model\Entity\Product> $products
     * @return list<\App\Model\Entity\Product>
     */
    protected function hideProductsWithActivatedDeliveryRhythmOrDeliveryBreak(array $products): array
    {

        if (Configure::read('appDb.FCS_CUSTOMER_CAN_SELECT_PICKUP_DAY') || OrderCustomerService::isOrderForDifferentCustomerMode() || OrderCustomerService::isSelfServiceModeByUrl()) {
            return $products;
        }

        $productsTable = TableRegistry::getTableLocator()->get('Products');
        $deliveryRhythmService = new DeliveryRhythmService();
        $i = -1;
        foreach($products as $product) {
            $i++;
            $deliveryDate = $deliveryRhythmService->getNextPickupDayForProduct($product);

            // deactivates the product if it can not be ordered this week
            if ($deliveryDate == 'delivery-rhythm-triggered-delivery-break') {
                $products[$i]->delivery_break_enabled = true;
            }

            // deactivates the product if manufacturer based delivery break is enabled
            if ($productsTable->deliveryBreakManufacturerEnabled(
                $product->manufacturer->no_delivery_days,
                $deliveryDate,
                $product->manufacturer->stock_management_enabled,
                $product->is_stock_product)) {
                    $products[$i]->delivery_break_enabled = true;
            }

            // deactivates the product if global delivery break is enabled
            if ($productsTable->deliveryBreakGlobalEnabled(Configure::read('appDb.FCS_NO_DELIVERY_DAYS_GLOBAL'), $deliveryDate)) {
                $products[$i]->delivery_break_enabled = true;
            }

            // hides products when order_possible_until is reached (do not apply if product is stock product)
            if (!($product->is_stock_product && $product->manufacturer->stock_management_enabled) &&
                $product->delivery_rhythm_type == 'individual' &&
                !is_null($product->delivery_rhythm_order_possible_until) &&
                $product->delivery_rhythm_order_possible_until->i18nFormat(Configure::read('app.timeHelper')->getI18Format('Database')) < Configure::read('app.timeHelper')->getCurrentDateForDatabase()) {
                    unset($products[$i]);
                }

        }

        $products = array_values($products);
        return $products;

    }

    public function getProductIdentifierField(): string
    {
        return 'SUBSTRING(SHA1(CONCAT(Products.id_product, "' .  Security::getSalt() . '", "product")), 1, 4)';
    }

    /**
     * @param \App\Model\Entity\Product[] $products
     * @param list<\App\Model\Entity\Product> $products
     * @return list<\App\Model\Entity\Product>
     */
    public function prepareProducts(array $products): array
    {
        $productsTable = TableRegistry::getTableLocator()->get('Products');
        $customersTable = TableRegistry::getTableLocator()->get('Customers');

        // Beliebt: Auswertung einmal für die ganze Liste laden
        $popularProductService = new PopularProductService();
        $popularAnalysisProductIds = $products === [] ? [] : $popularProductService->getAnalysisProductIds();

        $i = 0;
        foreach ($products as $product) {

            $products[$i]->is_popular = $popularProductService->isPopular($products[$i], $popularAnalysisProductIds);

            $taxRate = $products[$i]->tax_rate;

            $products[$i]->deposit_product = $products[$i]->deposit_product ?? (object) ['deposit' => 0];
            $products[$i]->tax = $products[$i]->tax ?? (object) ['rate' => 0];
            $products[$i]->unit_product = $products[$i]->unit_product ?? (object) [
                'price_per_unit_enabled' => 0,
                'price_incl_per_unit' => 0,
                'quantity_in_units' => 0,
                'name' => '',
            ];

            // START: override shopping with purchase prices / zero prices
            $modifiedProductPricesByShoppingPrice = $customersTable->getModifiedProductPricesByShoppingPrice(
                $products[$i]->id_product,
                $products[$i]->price,
                $products[$i]->unit_product->price_incl_per_unit,
                $products[$i]->deposit_product->deposit,
                $taxRate,
            );

            $products[$i]->selling_prices = [
                'gross_price' => $productsTable->getGrossPrice($products[$i]->price, $taxRate),
                'price_incl_per_unit' => $products[$i]->unit_product->price_incl_per_unit,
            ];

            $products[$i]->price = $modifiedProductPricesByShoppingPrice['price'];
            $products[$i]->unit_product->price_incl_per_unit = $modifiedProductPricesByShoppingPrice['price_incl_per_unit'];
            $products[$i]->deposit_product->deposit = $modifiedProductPricesByShoppingPrice['deposit'];
            // END: override shopping with purchase prices / zero prices

            // START: Aktion (Rabatt in Prozent) - Preis und Grundpreis rabattiert, Pfand nie
            $products[$i]->discount = null;
            $discountPercent = ProductDiscountService::getPercentForCurrentCustomer($products[$i]);
            if ($discountPercent !== null) {
                $products[$i]->discount = [
                    'percent' => $discountPercent,
                    'original_gross_price' => $productsTable->getGrossPrice($products[$i]->price, $taxRate),
                    'original_price_incl_per_unit' => (float) $products[$i]->unit_product->price_incl_per_unit,
                ];
                $products[$i]->price = ProductDiscountService::getDiscountedNetPrice($products[$i]->price, $taxRate, $discountPercent);
                if ($products[$i]->unit_product->price_per_unit_enabled) {
                    $products[$i]->unit_product->price_incl_per_unit = ProductDiscountService::applyToPricePerUnit($products[$i]->unit_product->price_incl_per_unit, $discountPercent);
                }
            }
            // END: Aktion

            $grossPrice = $productsTable->getGrossPrice($products[$i]->price, $taxRate);

            $products[$i]->gross_price = $grossPrice;
            $products[$i]->calculated_tax = $grossPrice - $products[$i]->price;
            $products[$i]->tax->rate = $taxRate;

            if (!Configure::read('app.isDepositEnabled')) {
                $products[$i]->deposit_product->deposit = 0;
            }

            $products[$i]->next_delivery_day = (new DeliveryRhythmService())->getNextDeliveryDayForProduct($product);

            foreach ($product->product_attributes as &$attribute) {

                $attribute->unit_product_attribute = $attribute->unit_product_attribute ?? (object) [
                    'price_per_unit_enabled' => 0,
                    'price_incl_per_unit' => 0,
                    'quantity_in_units' => 0,
                    'name' => '',
                ];

                $attribute->deposit_product_attribute = $attribute->deposit_product_attribute ?? (object) [
                    'deposit' => 0,
                ];

                if (!Configure::read('app.isDepositEnabled')) {
                    $attribute->deposit_product_attribute->deposit = 0;
                }

                // START: override shopping with purchase prices / zero prices
                $modifiedAttributePricesByShoppingPrice = $customersTable->getModifiedAttributePricesByShoppingPrice($attribute->id_product, $attribute->id_product_attribute, $attribute->price, $attribute->unit_product_attribute->price_incl_per_unit, $attribute->deposit_product_attribute->deposit, $taxRate);

                $attribute->selling_prices = [
                    'gross_price' => $productsTable->getGrossPrice($attribute->price, $taxRate),
                    'price_incl_per_unit' => $attribute->unit_product_attribute->price_incl_per_unit,
                ];

                $attribute->price = $modifiedAttributePricesByShoppingPrice['price'];
                $attribute->unit_product_attribute->price_incl_per_unit = $modifiedAttributePricesByShoppingPrice['price_incl_per_unit'];
                $attribute->deposit_product_attribute->deposit = $modifiedAttributePricesByShoppingPrice['deposit'];
                // END: override shopping with purchase prices / zero prices

                // START: Aktion (Rabatt in Prozent) gilt für alle Varianten des Produkts
                $attribute->discount = null;
                if ($discountPercent !== null) {
                    $attribute->discount = [
                        'percent' => $discountPercent,
                        'original_gross_price' => $productsTable->getGrossPrice($attribute->price, $taxRate),
                        'original_price_incl_per_unit' => (float) $attribute->unit_product_attribute->price_incl_per_unit,
                    ];
                    $attribute->price = ProductDiscountService::getDiscountedNetPrice($attribute->price, $taxRate, $discountPercent);
                    if ($attribute->unit_product_attribute->price_per_unit_enabled) {
                        $attribute->unit_product_attribute->price_incl_per_unit = ProductDiscountService::applyToPricePerUnit($attribute->unit_product_attribute->price_incl_per_unit, $discountPercent);
                    }
                }
                // END: Aktion

                $grossPrice = $productsTable->getGrossPrice($attribute->price, $taxRate);

                $attribute->gross_price = $grossPrice;
                $attribute->calculated_tax = $grossPrice - $attribute->price;

            }

            $i++;
        }

        return $products;

    }

    public function hasABarcodeWeightPrefix(string $barcode): bool
    {
        return strpos($barcode, self::BARCODE_WITH_WEIGHT_PREFIX) === 0 || strpos($barcode, self::BARCODE_WITH_WEIGHT_PREFIX_INHOUSE) === 0;
    }

    public function getBarcodeWeightFilledWithNull(string $barcode): string
    {
        $productBarcodeWithoutWeight = substr($barcode, 0, 7);
        $productBarcodeWithoutWeight .= "000000";
        return $productBarcodeWithoutWeight;
    }

    public function getBarcodeWeight(string $barcode): float
    {
        $productBarcodeWeight = substr($barcode, 7, 5);
        $leadingDecimalPlaces = substr($productBarcodeWeight, 0, 2);
        $trailingDecimalPlaces = substr($productBarcodeWeight, 2, 3);
        $productBarcodeWeight = $leadingDecimalPlaces;
        $productBarcodeWeight .= ".";
        $productBarcodeWeight .= $trailingDecimalPlaces;
        $productBarcodeWeight = floatval($productBarcodeWeight);
        return $productBarcodeWeight;
    }

}
