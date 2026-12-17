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
 * Einstieg in den Shop (/shop): "Deine Favoriten" (nur eingeloggt), "Im Angebot", "Beliebt" und Knopf "Alle Produkte
 * anzeigen"; jedes Produkt nur einmal; ganzer Katalog, wenn Angebote und beliebte Produkte zusammen weniger als 4 sind.
 */

use App\Services\CatalogService;
use App\Services\ShopEntryService;
use App\Test\Fixture\ProductsFixture;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use App\Test\TestCase\Traits\LoginTrait;
use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\I18n\Date;
use Cake\I18n\DateTime;

class ShopEntryTest extends AppCakeTestCase
{

    use AppIntegrationTestTrait;
    use LoginTrait;

    private const POPULAR = [
        ProductsFixture::ID_ARTICHOKE,
        ProductsFixture::ID_GARLIC,
        ProductsFixture::ID_CHARD,
        ProductsFixture::ID_MILK,
    ];

    private bool $cacheWasEnabled = true;

    public function setUp(): void
    {
        parent::setUp();
        $this->getTableLocator()->get('ProductPopularity')->getConnection()->execute('DELETE FROM fcs_product_popularity');
        $this->getTableLocator()->get('Products')->updateAll(['popular_manual' => false, 'popular_from' => null, 'popular_to' => null], ['1 = 1']);
        $this->changeConfiguration('FCS_SHOW_PRODUCTS_FOR_GUESTS', true);
        Cache::clearAll();
    }

    public function tearDown(): void
    {
        Cache::clearAll();
        if (!$this->cacheWasEnabled) {
            Cache::disable();
        }
        parent::tearDown();
    }

    /**
     * @param list<int> $productIds in der Reihenfolge der Auswertung
     */
    private function setPopular(array $productIds): void
    {
        $connection = $this->getTableLocator()->get('ProductPopularity')->getConnection();
        $customerCount = 100;
        foreach ($productIds as $productId) {
            $connection->insert('fcs_product_popularity', ['id_product' => $productId, 'customer_count' => $customerCount--]);
        }
        Cache::clearAll();
    }

    private function setDiscount(int $productId, ?Date $from = null, ?Date $to = null): void
    {
        $this->getTableLocator()->get('Products')->changeDiscount([$productId], 10.0, $from, $to);
        Cache::clearAll();
    }

    /**
     * @param list<int> $productIds
     */
    private function addFavorites(int $customerId, array $productIds): void
    {
        $table = $this->getTableLocator()->get('CustomerFavorites');
        foreach ($productIds as $productId) {
            $entity = $table->newEntity([
                'customer_id' => $customerId,
                'product_id' => $productId,
            ]);
            $entity->set('created', DateTime::now());
            $table->saveOrFail($entity);
        }
        Cache::clearAll();
    }

    /**
     * Kopien des Produkts "Artischocke" ohne Varianten (die Testdaten haben zu wenige Produkte für die 12er-Grenze).
     *
     * @return list<int>
     */
    private function createProducts(int $count): array
    {
        $connection = $this->getTableLocator()->get('Products')->getConnection();
        $copyRow = function (string $table, string $primaryKey, array $conditions, array $changes) use ($connection): int {
            $row = $connection->selectQuery('*', $table)->where($conditions)->execute()->fetch('assoc');
            $this->assertIsArray($row, $table);
            unset($row[$primaryKey]);
            $connection->insert($table, array_merge($row, $changes));
            return (int) $connection->getDriver()->lastInsertId();
        };
        $productsTable = $this->getTableLocator()->get('Products')->getTable();
        $stockTable = $this->getTableLocator()->get('StockAvailables')->getTable();
        $categoryProductsTable = $this->getTableLocator()->get('CategoryProducts')->getTable();

        $productIds = [];
        for ($i = 1; $i <= $count; $i++) {
            $productId = $copyRow($productsTable, 'id_product', ['id_product' => ProductsFixture::ID_ARTICHOKE], ['name' => sprintf('Testprodukt %03d', $i)]);
            $copyRow($stockTable, 'id_stock_available', ['id_product' => ProductsFixture::ID_ARTICHOKE, 'id_product_attribute' => 0], ['id_product' => $productId]);
            $connection->insert($categoryProductsTable, ['id_category' => Configure::read('app.categoryAllProducts'), 'id_product' => $productId]);
            $productIds[] = $productId;
        }
        Cache::clearAll();
        return $productIds;
    }

    /**
     * Abschnitte der Seite: Überschrift => Produkt-IDs in der angezeigten Reihenfolge.
     *
     * @return array<string, list<int>>
     */
    private function getShop(): array
    {
        $this->get('/shop');
        $this->assertResponseOk();
        $body = $this->_getBodyAsString();

        // eindeutige HTML-IDs: kein Produkt zweimal
        $productIds = $this->getProductIds($body);
        $this->assertSame(array_values(array_unique($productIds)), $productIds, 'Produkt doppelt auf der Seite');

        $sections = [];
        preg_match_all('`<section class="shop-section"><h2 class="shop-section-heading">(.*?)</h2>(.*?)</section>`s', $body, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $sections[$match[1]] = $this->getProductIds($match[2]);
        }
        return $sections;
    }

    /**
     * @return list<int>
     */
    private function getProductIds(string $html): array
    {
        preg_match_all('`id="pw-(\d+)"`', $html, $matches);
        return array_map('intval', $matches[1]);
    }

    private function getAllProductsCount(): int
    {
        return (int) (new CatalogService())->getProducts(Configure::read('app.categoryAllProducts'), countMode: true);
    }

    private function assertCatalogIsShown(): void
    {
        $this->assertResponseOk();
        $this->assertResponseContains('<span class="left">Alle Produkte</span>');
        $this->assertResponseNotContains('shop-all-products');
    }

    public function testGuest(): void
    {
        $this->setPopular(self::POPULAR);
        // Favoriten anderer Personen sind für Gäste nicht sichtbar
        $this->addFavorites(Configure::read('test.customerId'), [ProductsFixture::ID_ARTICHOKE]);

        $this->assertSame(['Beliebt' => self::POPULAR], $this->getShop());
        $this->assertResponseContains('<span class="left">Shop</span>');
        $this->assertResponseNotContains('Deine Favoriten');
        $this->assertResponseNotContains('favorite-heart');
        $count = $this->getAllProductsCount();
        $this->assertGreaterThan(4, $count);
        $this->assertMatchesRegularExpression(
            '`<a href="' . preg_quote($this->Slug->getAllProducts(), '`') . '" class="btn btn-success"><i class="fas fa-tags"></i> Alle Produkte anzeigen \(' . $count . '\)</a>`',
            $this->_getBodyAsString(),
        );
    }

    public function testGuestWithoutPermissionToSeeProducts(): void
    {
        $this->changeConfiguration('FCS_SHOW_PRODUCTS_FOR_GUESTS', 0);
        $this->setPopular(self::POPULAR);
        foreach (['/shop', '/shop?page=2'] as $url) {
            $this->get($url);
            $this->assertRedirectContains($this->Slug->getLogin());
        }
    }

    public function testLoggedInWithoutFavorites(): void
    {
        $this->setPopular(self::POPULAR);
        $this->loginAsCustomer();
        $this->assertSame(['Beliebt' => self::POPULAR], $this->getShop());
        $this->assertResponseNotContains('Deine Favoriten');
    }

    public function testOrderOfSectionsAndEveryProductOnlyOnce(): void
    {
        $this->setPopular(self::POPULAR);
        $this->setDiscount(ProductsFixture::ID_GARLIC); // Favorit + Aktion + Beliebt
        $this->setDiscount(ProductsFixture::ID_MILK); // Aktion + Beliebt
        $this->setDiscount(ProductsFixture::ID_BEEF); // nur Aktion
        $this->addFavorites(Configure::read('test.customerId'), [ProductsFixture::ID_GARLIC, ProductsFixture::ID_ARTICHOKE]);

        $this->loginAsCustomer();
        $sections = $this->getShop();
        $this->assertSame(['Deine Favoriten', 'Im Angebot', 'Beliebt'], array_keys($sections));
        $this->assertSame([ProductsFixture::ID_ARTICHOKE, ProductsFixture::ID_GARLIC], $sections['Deine Favoriten'], 'Reihenfolge wie auf /favoriten');
        $this->assertEqualsCanonicalizing([ProductsFixture::ID_MILK, ProductsFixture::ID_BEEF], $sections['Im Angebot']);
        $this->assertSame([ProductsFixture::ID_CHARD], $sections['Beliebt']);

        // der Favorit in Aktion trägt bei den Favoriten sein Rabatt-Abzeichen
        preg_match('`id="pw-' . ProductsFixture::ID_GARLIC . '".*?<div class="c2">`s', $this->_getBodyAsString(), $matches);
        $this->assertMatchesRegularExpression('`10\s*(&nbsp;)?%`u', $matches[0] ?? '');

        // gleiche Auswahl wie die eigenen Seiten
        $this->get($this->Slug->getDiscountedProducts());
        $this->assertEqualsCanonicalizing([ProductsFixture::ID_GARLIC, ProductsFixture::ID_MILK, ProductsFixture::ID_BEEF], $this->getProductIds($this->_getBodyAsString()));
        $this->get($this->Slug->getFavorites());
        $this->assertSame($sections['Deine Favoriten'], $this->getProductIds($this->_getBodyAsString()));
    }

    public function testEmptySectionsAreLeftOut(): void
    {
        $this->setPopular(self::POPULAR);
        $this->setDiscount(ProductsFixture::ID_GARLIC);
        $this->addFavorites(Configure::read('test.customerId'), self::POPULAR);
        $this->loginAsCustomer();
        $sections = $this->getShop();
        $this->assertSame(['Deine Favoriten'], array_keys($sections));
        $this->assertEqualsCanonicalizing(self::POPULAR, $sections['Deine Favoriten']);
        $this->assertResponseContains('Alle Produkte anzeigen (');
    }

    public function testExpiredAndPlannedDiscountsAreNotShown(): void
    {
        $this->setPopular(self::POPULAR);
        $this->setDiscount(ProductsFixture::ID_BEEF, null, Date::now()->subDays(1));
        $this->setDiscount(ProductsFixture::ID_TROUT, Date::now()->addDays(1));
        $this->assertSame(['Beliebt' => self::POPULAR], $this->getShop());

        $this->setDiscount(ProductsFixture::ID_TROUT, Date::now(), Date::now());
        $this->assertSame(['Im Angebot' => [ProductsFixture::ID_TROUT], 'Beliebt' => self::POPULAR], $this->getShop());
    }

    public function testOfflineFavoriteIsNotShown(): void
    {
        $this->setPopular(self::POPULAR);
        $this->addFavorites(Configure::read('test.customerId'), [ProductsFixture::ID_BEEF, ProductsFixture::ID_TROUT]);
        $this->getTableLocator()->get('Products')->updateAll(['active' => APP_OFF], ['id_product' => ProductsFixture::ID_BEEF]);
        Cache::clearAll();
        $this->loginAsCustomer();
        $this->assertSame([ProductsFixture::ID_TROUT], $this->getShop()['Deine Favoriten']);
    }

    public function testMoreThan12Favorites(): void
    {
        $this->setPopular(self::POPULAR);
        $productIds = $this->createProducts(13);
        $this->addFavorites(Configure::read('test.customerId'), array_slice($productIds, 0, 12));
        $this->loginAsCustomer();
        $this->assertSame(array_slice($productIds, 0, 12), $this->getShop()['Deine Favoriten']);
        $this->assertResponseNotContains('Alle Favoriten anzeigen');

        $this->addFavorites(Configure::read('test.customerId'), [$productIds[12]]);
        $this->assertSame(array_slice($productIds, 0, 12), $this->getShop()['Deine Favoriten']);
        $this->assertResponseContains('<a href="/favoriten" class="btn btn-outline-light">Alle Favoriten anzeigen (13)</a>');
    }

    public function testMoreThan12Offers(): void
    {
        $productIds = $this->createProducts(14);
        foreach ($productIds as $productId) {
            $this->setDiscount($productId);
        }
        // 13. und 14. Angebot haben oben keinen Platz und dürfen deshalb bei "Beliebt" stehen
        $this->setPopular([$productIds[13], $productIds[0], ProductsFixture::ID_ARTICHOKE]);

        $this->assertSame([
            'Im Angebot' => array_slice($productIds, 0, 12),
            'Beliebt' => [$productIds[13], ProductsFixture::ID_ARTICHOKE],
        ], $this->getShop());
        $this->assertResponseContains('<a href="' . $this->Slug->getDiscountedProducts() . '" class="btn btn-outline-light">Alle Angebote anzeigen (14)</a>');
    }

    public function testFallbackToCatalog(): void
    {
        // 2 Angebote + 2 Beliebte, eines davon doppelt: 3 Produkte, also ganzer Katalog
        $this->setPopular([ProductsFixture::ID_ARTICHOKE, ProductsFixture::ID_GARLIC]);
        $this->setDiscount(ProductsFixture::ID_GARLIC);
        $this->setDiscount(ProductsFixture::ID_BEEF);
        $this->assertSame([], $this->getShop());
        $this->assertCatalogIsShown();
        $count = $this->getAllProductsCount();
        $this->assertCount($count, $this->getProductIds($this->_getBodyAsString()));
        $this->assertResponseContains($count . ' Produkte gefunden');

        // ein viertes Produkt (Angebot): Abschnitte
        $this->setDiscount(ProductsFixture::ID_TROUT);
        $this->assertSame(['Im Angebot', 'Beliebt'], array_keys($this->getShop()));
        $this->assertResponseContains('shop-all-products');
    }

    public function testFallbackCountsProductsBeforeRemovingFavorites(): void
    {
        $this->setPopular(self::POPULAR);
        $this->addFavorites(Configure::read('test.customerId'), [ProductsFixture::ID_ARTICHOKE, ProductsFixture::ID_GARLIC]);
        $this->loginAsCustomer();
        $this->assertSame([ProductsFixture::ID_CHARD, ProductsFixture::ID_MILK], $this->getShop()['Beliebt']);
    }

    public function testFallbackWithFavorites(): void
    {
        $this->loginAsCustomer();
        $this->assertSame([], $this->getShop());
        $this->assertCatalogIsShown();

        $this->addFavorites(Configure::read('test.customerId'), [ProductsFixture::ID_GARLIC, ProductsFixture::ID_ARTICHOKE]);
        $this->assertSame(['Deine Favoriten' => [ProductsFixture::ID_ARTICHOKE, ProductsFixture::ID_GARLIC]], $this->getShop());
        $this->assertCatalogIsShown();
        // Favoriten nur oben, sonst fehlt nichts
        $count = $this->getAllProductsCount();
        $this->assertCount($count, $this->getProductIds($this->_getBodyAsString()));
        $this->assertResponseContains($count . ' Produkte gefunden');
    }

    public function testFallbackPagination(): void
    {
        $this->createProducts(CatalogService::MAX_PRODUCTS_PER_PAGE);
        $this->assertSame([], $this->getShop());
        $this->assertCatalogIsShown();
        $this->assertResponseContains('Seite 1 von 2');
        $this->assertResponseContains('<a href="' . $this->Slug->getAllProducts() . '?page=2"');
        $this->assertResponseContains('<a href="/shop" class="btn btn-outline-light active"');

        $this->get($this->Slug->getAllProducts() . '?page=2');
        $this->assertResponseOk();
        $this->assertResponseContains('Seite 2 von 2');
        $this->assertResponseContains('<a href="' . $this->Slug->getAllProducts() . '" class="btn btn-outline-light"');
    }

    public function testOldPaginationLinks(): void
    {
        $this->createProducts(CatalogService::MAX_PRODUCTS_PER_PAGE);
        $this->setPopular(self::POPULAR);

        $this->get('/shop?page=2');
        $this->assertResponseCode(302);
        $this->assertRedirect($this->Slug->getAllProducts() . '?page=2');
        $this->get($this->Slug->getAllProducts() . '?page=2');
        $this->assertResponseOk();

        // Seite gibt es nicht (mehr): letzte Seite
        $this->get('/shop?page=9');
        $this->assertResponseCode(302);
        $this->assertRedirect($this->Slug->getAllProducts() . '?page=2');

        $this->get('/shop?page=1');
        $this->assertRedirect('/shop');
        $this->get('/shop?page=abc');
        $this->assertResponseOk();
    }

    public function testOldPaginationLinkWithOnlyOnePage(): void
    {
        $this->get('/shop?page=2');
        $this->assertResponseCode(302);
        $this->assertRedirect($this->Slug->getAllProducts());
    }

    public function testFavoritesArePersonal(): void
    {
        $this->setPopular(self::POPULAR);
        $this->addFavorites(Configure::read('test.customerId'), [ProductsFixture::ID_ARTICHOKE]);
        $this->addFavorites(Configure::read('test.adminId'), [ProductsFixture::ID_GARLIC, ProductsFixture::ID_BEEF]);

        // mit aktivem Cache (wie im Betrieb; mit debug = true ist er aus) und ohne ihn zu leeren:
        // erst Kunde, dann Admin, dann wieder Kunde, zuletzt Gast
        $this->cacheWasEnabled = Cache::enabled();
        Cache::enable();
        Cache::clearAll();
        $this->loginAsCustomer();
        $this->assertSame([ProductsFixture::ID_ARTICHOKE], $this->getShop()['Deine Favoriten']);
        $this->loginAsAdmin();
        $this->assertEqualsCanonicalizing([ProductsFixture::ID_GARLIC, ProductsFixture::ID_BEEF], $this->getShop()['Deine Favoriten']);
        $this->loginAsCustomer();
        $this->assertSame([ProductsFixture::ID_ARTICHOKE], $this->getShop()['Deine Favoriten']);
        $this->_session = []; // abgemeldet
        $this->assertSame(['Beliebt' => self::POPULAR], $this->getShop());
    }

    public function testManufacturerHasNoFavorites(): void
    {
        $this->setPopular(self::POPULAR);
        $this->loginAsVegetableManufacturer();
        $this->assertSame(['Beliebt'], array_keys($this->getShop()));
    }

    public function testFilterOnlyProductsForNextWeek(): void
    {
        $this->setPopular(array_merge(self::POPULAR, [ProductsFixture::ID_TROUT]));
        $this->addFavorites(Configure::read('test.customerId'), [ProductsFixture::ID_MILK, ProductsFixture::ID_ARTICHOKE]);
        $this->changeConfiguration('FCS_SHOW_ONLY_PRODUCTS_FOR_NEXT_WEEK_FILTER_ENABLED', 1);
        $this->changeCustomer(Configure::read('test.customerId'), 'show_only_products_for_next_week', 1);
        $this->loginAsSuperadmin();
        $this->changeProductDeliveryRhythm(ProductsFixture::ID_MILK, '1-week', '2100-01-15');
        Cache::clearAll();

        // Filter wirkt in allen Abschnitten
        $this->loginAsCustomer();
        $sections = $this->getShop();
        $this->assertSame([ProductsFixture::ID_ARTICHOKE], $sections['Deine Favoriten']);
        $this->assertSame([ProductsFixture::ID_GARLIC, ProductsFixture::ID_CHARD, ProductsFixture::ID_TROUT], $sections['Beliebt']);

        // mit Filter weniger als 4 Produkte: gefilterter Katalog
        $this->loginAsSuperadmin();
        $this->changeProductDeliveryRhythm(ProductsFixture::ID_TROUT, '1-week', '2100-01-15');
        Cache::clearAll();
        $this->loginAsCustomer();
        $this->assertSame(['Deine Favoriten' => [ProductsFixture::ID_ARTICHOKE]], $this->getShop());
        $this->assertCatalogIsShown();
        $this->assertResponseNotContains('id="pw-' . ProductsFixture::ID_MILK . '"');
        $this->assertResponseContains('12 Produkte gefunden');

        // Filter ausgeschaltet
        $this->changeCustomer(Configure::read('test.customerId'), 'show_only_products_for_next_week', 0);
        $this->loginAsCustomer();
        $sections = $this->getShop();
        $this->assertSame([ProductsFixture::ID_ARTICHOKE, ProductsFixture::ID_MILK], $sections['Deine Favoriten']);
        $this->assertSame([ProductsFixture::ID_GARLIC, ProductsFixture::ID_CHARD, ProductsFixture::ID_TROUT], $sections['Beliebt']);
    }

    public function testInstantOrderHasNoFavorites(): void
    {
        $this->setPopular(self::POPULAR);
        $this->addFavorites(Configure::read('test.customerId'), [ProductsFixture::ID_ARTICHOKE]);
        $this->addFavorites(Configure::read('test.superadminId'), [ProductsFixture::ID_GARLIC]);
        $this->loginAsSuperadmin();
        $this->get($this->Slug->getOrderDetailsList() . '/initInstantOrder/' . Configure::read('test.customerId'));
        $this->loginAsSuperadminAddOrderCustomerToSession($_SESSION);
        $this->assertSame(['Beliebt' => self::POPULAR], $this->getShop());
    }

    public function testInstantOrderWithOnlyStockProducts(): void
    {
        $this->setPopular(self::POPULAR);
        $this->changeConfiguration('FCS_SHOW_NON_STOCK_PRODUCTS_IN_INSTANT_ORDERS', 1);
        $this->loginAsSuperadmin();
        $this->get($this->Slug->getOrderDetailsList() . '/initInstantOrder/' . Configure::read('test.customerId'));
        $this->loginAsSuperadminAddOrderCustomerToSession($_SESSION);
        $this->assertSame([], $this->getShop());
        $this->assertCatalogIsShown();
        $this->assertResponseContains('id="pw-' . ProductsFixture::ID_STOCK_PRODUCT_A . '"');
        $this->assertResponseNotContains('id="pw-' . ProductsFixture::ID_ARTICHOKE . '"');
    }

    public function testBlogPostsAboveProducts(): void
    {
        $this->setPopular(self::POPULAR);
        $this->getTableLocator()->get('BlogPosts')->updateAll(['show_on_start_page_until' => Date::now()->addDays(1)], ['1 = 1']);
        // Einstellung steht nicht in den Testdaten (aus)
        $this->getShop();
        $this->assertResponseNotContains('blog-wrapper');
        $this->getTableLocator()->get('Configurations')->getConnection()->insert('fcs_configuration', [
            'active' => 1,
            'name' => 'FCS_SHOW_BLOG_POSTS_ABOVE_PRODUCTS',
            'value' => 1,
            'type' => 'boolean',
            'position' => 9999,
        ]);
        $this->getTableLocator()->get('Configurations')->loadConfigurations();
        $this->getShop();
        $this->assertResponseContains('blog-wrapper');
    }

    public function testCategoryTilesOnlyContainCategoriesNotSpecialMenuItems(): void
    {
        $menuItems = [
            ['name' => 'Alle Produkte', 'slug' => '/shop/alle', 'options' => ['fa-icon' => 'fa-tags']],
            ['name' => 'Gemüse', 'slug' => '/kategorie/gemuese-1', 'children' => []],
            ['name' => 'Obst', 'slug' => '/kategorie/obst-2', 'children' => [['name' => 'Beeren', 'slug' => '/kategorie/beeren-3', 'children' => []]]],
            ['name' => 'Favoriten', 'slug' => '/favoriten'],
        ];
        $this->assertSame([
            ['name' => 'Gemüse', 'slug' => '/kategorie/gemuese-1'],
            ['name' => 'Obst', 'slug' => '/kategorie/obst-2'],
        ], ShopEntryService::getCategoryTiles($menuItems));
        $this->assertSame([], ShopEntryService::getCategoryTiles([]));
    }

}
