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
 *
 * Shop-Filter der Seitenleiste: "Nur Favoriten" (nur eingeloggte Kunden), "Nur Produkte im Angebot"
 * (aktiver Rabatt inkl. Gültigkeit) und "Nur neue Produkte"; Umschalten, UND-Verknüpfung,
 * Kombination mit Kategorie, Hersteller und Suche.
 */

use App\Services\ShopFilterService;
use App\Test\Fixture\ProductsFixture;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use App\Test\TestCase\Traits\LoginTrait;
use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\I18n\Date;
use Cake\I18n\DateTime;

class ShopFiltersControllerTest extends AppCakeTestCase
{

    use AppIntegrationTestTrait;
    use LoginTrait;

    public function setUp(): void
    {
        parent::setUp();
        // alle Produkte "alt", nur gezielt gesetzte gelten als neu
        $this->getTableLocator()->get('Products')->updateAll(['new' => '2020-01-01'], ['1 = 1']);
        Cache::clearAll();
    }

    private function setNew(int $productId): void
    {
        $this->getTableLocator()->get('Products')->updateAll(['new' => Date::now()->format('Y-m-d')], ['id_product' => $productId]);
        Cache::clearAll();
    }

    private function setDiscount(int $productId, float $percent, ?Date $from = null, ?Date $to = null): void
    {
        $this->getTableLocator()->get('Products')->changeDiscount([$productId], $percent, $from, $to);
        Cache::clearAll();
    }

    private function addFavorite(int $customerId, int $productId): void
    {
        $table = $this->getTableLocator()->get('CustomerFavorites');
        $entity = $table->newEntity([
            'customer_id' => $customerId,
            'product_id' => $productId,
        ]);
        $entity->set('created', DateTime::now());
        $table->saveOrFail($entity);
        Cache::clearAll();
    }

    /**
     * @param list<string> $filters
     */
    private function setFilters(array $filters): void
    {
        $data = [];
        foreach ($filters as $filter) {
            $data[$filter] = true;
        }
        $this->session([ShopFilterService::SESSION_KEY => $data]);
    }

    /**
     * @param list<int> $expected
     * @param list<int> $notExpected
     */
    private function assertProductsShown(array $expected, array $notExpected): void
    {
        $this->assertResponseOk();
        foreach ($expected as $productId) {
            $this->assertResponseContains('id="pw-' . $productId . '"', 'product ' . $productId . ' missing');
        }
        foreach ($notExpected as $productId) {
            $this->assertResponseNotContains('id="pw-' . $productId . '"', 'product ' . $productId . ' should be filtered');
        }
    }

    public function testFiltersInSidebarForCustomer(): void
    {
        $this->loginAsCustomer();
        $this->get($this->Slug->getAllProducts());
        $this->assertResponseOk();
        $this->assertResponseContains('id="filters-menu"');
        $this->assertResponseContains('href="/shop-filter/favorites"');
        $this->assertResponseContains('href="/shop-filter/discounted"');
        $this->assertResponseContains('href="/shop-filter/new"');
        $this->assertResponseContains('Nur Favoriten');
        $this->assertResponseContains('Nur Produkte im Angebot');
        $this->assertResponseContains('Nur neue Produkte');
    }

    public function testFavoritesFilterNotShownForGuests(): void
    {
        $this->changeConfiguration('FCS_SHOW_PRODUCTS_FOR_GUESTS', true);
        $this->get($this->Slug->getAllProducts());
        $this->assertResponseOk();
        $this->assertResponseContains('id="filters-menu"');
        $this->assertResponseNotContains('href="/shop-filter/favorites"');
        $this->assertResponseNotContains('Nur Favoriten');
        $this->assertResponseContains('href="/shop-filter/discounted"');
        $this->assertResponseContains('href="/shop-filter/new"');
    }

    public function testNoFiltersForGuestsIfShopIsNotPublic(): void
    {
        $this->changeConfiguration('FCS_SHOW_PRODUCTS_FOR_GUESTS', false);
        $this->get('/');
        $this->assertResponseNotContains('href="/shop-filter/');
        $this->get('/shop-filter/new');
        $this->assertResponseCode(302);
        $this->assertNull($this->_requestSession->read(ShopFilterService::SESSION_KEY . '.new'));
    }

    public function testToggleStoresInSessionAndRedirectsBackWithoutPage(): void
    {
        $this->loginAsCustomer();
        $this->configRequest(['headers' => ['Referer' => 'http://localhost/suche?keyword=Artischocke&page=2']]);
        $this->get('/shop-filter/discounted');
        $this->assertRedirect('/suche?keyword=Artischocke');
        $this->assertSession(true, ShopFilterService::SESSION_KEY . '.discounted');

        // zweites Umschalten entfernt den Filter wieder
        $this->session([ShopFilterService::SESSION_KEY => ['discounted' => true]]);
        $this->get('/shop-filter/discounted');
        $this->assertSession(null, ShopFilterService::SESSION_KEY . '.discounted');
    }

    public function testToggleWithExternalRefererRedirectsToHome(): void
    {
        $this->loginAsCustomer();
        $this->configRequest(['headers' => ['Referer' => 'https://example.org/evil']]);
        $this->get('/shop-filter/new');
        $this->assertRedirect('/');
    }

    public function testToggleFavoritesAsGuestIsDenied(): void
    {
        $this->changeConfiguration('FCS_SHOW_PRODUCTS_FOR_GUESTS', true);
        $this->get('/shop-filter/favorites');
        $this->assertResponseCode(403);
        $this->assertNull($this->_requestSession->read(ShopFilterService::SESSION_KEY . '.favorites'));
    }

    public function testToggleAsGuest(): void
    {
        $this->changeConfiguration('FCS_SHOW_PRODUCTS_FOR_GUESTS', true);
        $this->get('/shop-filter/new');
        $this->assertResponseCode(302);
        $this->assertSession(true, ShopFilterService::SESSION_KEY . '.new');
    }

    public function testToggleUnknownFilter(): void
    {
        $this->loginAsCustomer();
        $this->get('/shop-filter/unknown');
        $this->assertResponseCode(404);
    }

    public function testCheckboxShowsState(): void
    {
        $this->loginAsCustomer();
        $this->setFilters([ShopFilterService::FILTER_NEW]);
        $this->get($this->Slug->getAllProducts());
        $this->assertMatchesRegularExpression('`href="/shop-filter/new"[^>]*><i class="fas fa-square-check">`', $this->_getBodyAsString());
        $this->assertMatchesRegularExpression('`href="/shop-filter/discounted"[^>]*><i class="far far fa-square">`', $this->_getBodyAsString());
    }

    public function testNewProductsFilter(): void
    {
        $this->setNew(ProductsFixture::ID_ARTICHOKE);
        $this->loginAsCustomer();

        $this->get($this->Slug->getAllProducts());
        $this->assertProductsShown([ProductsFixture::ID_ARTICHOKE, ProductsFixture::ID_GARLIC], []);

        $this->setFilters([ShopFilterService::FILTER_NEW]);
        $this->get($this->Slug->getAllProducts());
        $this->assertProductsShown([ProductsFixture::ID_ARTICHOKE], [ProductsFixture::ID_GARLIC, ProductsFixture::ID_MILK]);
    }

    public function testDiscountedFilterRespectsValidity(): void
    {
        $today = Date::now();
        $this->setDiscount(ProductsFixture::ID_ARTICHOKE, 10, $today, $today); // gilt heute
        $this->setDiscount(ProductsFixture::ID_MILK, 10, null, $today->subDays(1)); // abgelaufen
        $this->setDiscount(ProductsFixture::ID_BEEF, 10, $today->addDays(1)); // beginnt morgen
        $this->loginAsCustomer();
        $this->setFilters([ShopFilterService::FILTER_DISCOUNTED]);
        $this->get($this->Slug->getAllProducts());
        $this->assertProductsShown(
            [ProductsFixture::ID_ARTICHOKE],
            [ProductsFixture::ID_MILK, ProductsFixture::ID_BEEF, ProductsFixture::ID_GARLIC],
        );
        $this->assertResponseContains('1 Produkt gefunden');
    }

    public function testFavoritesFilter(): void
    {
        $customerId = Configure::read('test.customerId');
        $this->addFavorite($customerId, ProductsFixture::ID_ARTICHOKE);
        $this->addFavorite($customerId, ProductsFixture::ID_GARLIC);
        // Favorit eines anderen Kunden zählt nicht
        $this->addFavorite(Configure::read('test.adminId'), ProductsFixture::ID_MILK);

        $this->loginAsCustomer();
        $this->setFilters([ShopFilterService::FILTER_FAVORITES]);
        $this->get($this->Slug->getAllProducts());
        $this->assertProductsShown(
            [ProductsFixture::ID_ARTICHOKE, ProductsFixture::ID_GARLIC],
            [ProductsFixture::ID_MILK, ProductsFixture::ID_BEEF],
        );
    }

    public function testFavoritesFilterWithoutFavoritesShowsEmptyList(): void
    {
        $this->loginAsCustomer();
        $this->setFilters([ShopFilterService::FILTER_FAVORITES]);
        $this->get($this->Slug->getAllProducts());
        $this->assertResponseOk();
        $this->assertResponseContains('0 Produkte gefunden');
        $this->assertResponseNotContains('id="pw-');
    }

    public function testFavoritesFilterInSessionIsIgnoredForGuests(): void
    {
        $this->changeConfiguration('FCS_SHOW_PRODUCTS_FOR_GUESTS', true);
        $this->setFilters([ShopFilterService::FILTER_FAVORITES]);
        $this->get($this->Slug->getAllProducts());
        $this->assertProductsShown([ProductsFixture::ID_ARTICHOKE], []);
    }

    public function testGuestCanUseNewAndDiscountedFilter(): void
    {
        $this->changeConfiguration('FCS_SHOW_PRODUCTS_FOR_GUESTS', true);
        $this->setNew(ProductsFixture::ID_ARTICHOKE);
        $this->setNew(ProductsFixture::ID_GARLIC);
        $this->setDiscount(ProductsFixture::ID_GARLIC, 10);
        $this->setFilters([ShopFilterService::FILTER_NEW, ShopFilterService::FILTER_DISCOUNTED]);
        $this->get($this->Slug->getAllProducts());
        $this->assertProductsShown([ProductsFixture::ID_GARLIC], [ProductsFixture::ID_ARTICHOKE]);
    }

    public function testFiltersAreCombinedWithAnd(): void
    {
        $customerId = Configure::read('test.customerId');
        $this->setNew(ProductsFixture::ID_ARTICHOKE);
        $this->setNew(ProductsFixture::ID_GARLIC);
        $this->setNew(ProductsFixture::ID_CHARD);
        $this->setDiscount(ProductsFixture::ID_ARTICHOKE, 10);
        $this->setDiscount(ProductsFixture::ID_GARLIC, 10);
        $this->setDiscount(ProductsFixture::ID_MILK, 10);
        $this->addFavorite($customerId, ProductsFixture::ID_ARTICHOKE);
        $this->addFavorite($customerId, ProductsFixture::ID_CHARD);
        $this->addFavorite($customerId, ProductsFixture::ID_MILK);

        $this->loginAsCustomer();

        $this->setFilters([ShopFilterService::FILTER_NEW, ShopFilterService::FILTER_DISCOUNTED]);
        $this->get($this->Slug->getAllProducts());
        $this->assertProductsShown(
            [ProductsFixture::ID_ARTICHOKE, ProductsFixture::ID_GARLIC],
            [ProductsFixture::ID_CHARD, ProductsFixture::ID_MILK],
        );

        $this->setFilters([ShopFilterService::FILTER_NEW, ShopFilterService::FILTER_DISCOUNTED, ShopFilterService::FILTER_FAVORITES]);
        $this->get($this->Slug->getAllProducts());
        $this->assertProductsShown(
            [ProductsFixture::ID_ARTICHOKE],
            [ProductsFixture::ID_GARLIC, ProductsFixture::ID_CHARD, ProductsFixture::ID_MILK],
        );
    }

    public function testFiltersCombinedWithSearchCategoryAndManufacturer(): void
    {
        $this->setNew(ProductsFixture::ID_ARTICHOKE);
        $this->setNew(ProductsFixture::ID_MILK);
        $this->loginAsCustomer();
        $this->setFilters([ShopFilterService::FILTER_NEW]);

        // Suche
        $this->get('/suche?keyword=Knoblauch');
        $this->assertProductsShown([], [ProductsFixture::ID_GARLIC]);
        $this->assertResponseContains('0 Produkte gefunden');
        $this->get('/suche?keyword=Artischocke');
        $this->assertProductsShown([ProductsFixture::ID_ARTICHOKE], []);

        // Hersteller (Milch kommt vom Milch-Hersteller, Artischocke nicht)
        $milk = $this->getTableLocator()->get('Products')->get(ProductsFixture::ID_MILK, contain: ['Manufacturers']);
        $this->get($this->Slug->getManufacturerDetail($milk->id_manufacturer, $milk->manufacturer->name));
        $this->assertProductsShown([ProductsFixture::ID_MILK], [ProductsFixture::ID_ARTICHOKE]);

        // Kategorie "Fleischprodukte" (16): nur die neue Forelle, nicht das (nicht neue) Rindfleisch
        $this->setNew(ProductsFixture::ID_TROUT);
        $this->get($this->Slug->getCategoryDetail(16, 'Fleischprodukte'));
        $this->assertProductsShown([ProductsFixture::ID_TROUT], [ProductsFixture::ID_BEEF, ProductsFixture::ID_ARTICHOKE, ProductsFixture::ID_MILK]);
    }

    public function testProductDetailPageIsNotFiltered(): void
    {
        $this->loginAsCustomer();
        $this->setFilters([ShopFilterService::FILTER_NEW, ShopFilterService::FILTER_DISCOUNTED, ShopFilterService::FILTER_FAVORITES]);
        $this->get($this->Slug->getProductDetail(ProductsFixture::ID_GARLIC, 'Knoblauch'));
        $this->assertResponseOk();
        $this->assertResponseContains('id="pw-' . ProductsFixture::ID_GARLIC . '"');
    }

    public function testNewProductsMenuEntryStaysAndCountsAreFiltered(): void
    {
        $this->setNew(ProductsFixture::ID_ARTICHOKE);
        $this->setNew(ProductsFixture::ID_GARLIC);
        $this->setDiscount(ProductsFixture::ID_GARLIC, 10);
        $this->loginAsCustomer();

        $this->get($this->Slug->getAllProducts());
        $this->assertResponseContains('href="' . $this->Slug->getNewProducts() . '"');
        $this->assertMatchesRegularExpression('`Neue Produkte <span class="additional-info"> \(2\)`', $this->_getBodyAsString());

        $this->setFilters([ShopFilterService::FILTER_DISCOUNTED]);
        $this->get($this->Slug->getAllProducts());
        $this->assertResponseContains('href="' . $this->Slug->getNewProducts() . '"');
        $this->assertMatchesRegularExpression('`Neue Produkte <span class="additional-info"> \(1\)`', $this->_getBodyAsString());
    }

}
