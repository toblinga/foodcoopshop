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
 * Shop-Menü (Seitenleiste "Kategorien" und Hauptmenü "Shop"): Links "Im Angebot (x)" und "Favoriten (x)".
 */

use App\Test\Fixture\ProductsFixture;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use App\Test\TestCase\Traits\LoginTrait;
use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\I18n\Date;
use Cake\I18n\DateTime;

class ShopMenuLinksTest extends AppCakeTestCase
{

    use AppIntegrationTestTrait;
    use LoginTrait;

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
    }

    private function getSidebarCategoriesMenu(): string
    {
        $body = $this->_getBodyAsString();
        $found = preg_match('`<ul id="categories-menu".*?</ul>`s', $body, $matches);
        $this->assertSame(1, $found, 'categories menu not found');
        return $matches[0];
    }

    private function getMenuItemRegex(string $href, string $label, int $count): string
    {
        return '`<a href="' . preg_quote($href, '`') . '"[^>]*><i class="fas [^"]*"></i><span class="menu-item-label">'
            . preg_quote($label, '`') . ' <span class="additional-info"> \(' . $count . '\)</span></span></a>`';
    }

    public function testDiscountedLinkOnlyWithValidDiscount(): void
    {
        $today = Date::now();
        $this->setDiscount(ProductsFixture::ID_MILK, 10, null, $today->subDays(1)); // abgelaufen
        $this->setDiscount(ProductsFixture::ID_BEEF, 10, $today->addDays(1)); // beginnt morgen
        $this->loginAsCustomer();

        $this->get($this->Slug->getAllProducts());
        $this->assertResponseOk();
        $this->assertStringNotContainsString('href="' . $this->Slug->getDiscountedProducts() . '"', $this->getSidebarCategoriesMenu());

        $this->setDiscount(ProductsFixture::ID_ARTICHOKE, 10, $today, $today); // gilt nur heute
        $this->setDiscount(ProductsFixture::ID_GARLIC, 15);
        $this->get($this->Slug->getAllProducts());
        $this->assertMatchesRegularExpression(
            $this->getMenuItemRegex($this->Slug->getDiscountedProducts(), 'Im Angebot', 2),
            $this->getSidebarCategoriesMenu(),
        );
    }

    public function testDiscountedPageLooksLikeNewProductsPage(): void
    {
        $today = Date::now();
        $this->setDiscount(ProductsFixture::ID_ARTICHOKE, 10);
        $this->setDiscount(ProductsFixture::ID_MILK, 10, null, $today->subDays(1));
        $this->loginAsCustomer();

        $this->get($this->Slug->getDiscountedProducts());
        $this->assertResponseOk();
        $this->assertResponseContains('<title>Im Angebot - ');
        $this->assertResponseContains('<span class="left">Im Angebot</span>');
        $this->assertResponseContains('1 Produkt gefunden');
        $this->assertResponseContains('class="products-wrapper kacheln"');
        $this->assertResponseContains('id="pw-' . ProductsFixture::ID_ARTICHOKE . '"');
        $this->assertResponseNotContains('id="pw-' . ProductsFixture::ID_MILK . '"');
    }

    public function testGuestSeesDiscountedButNoFavoritesLink(): void
    {
        $this->changeConfiguration('FCS_SHOW_PRODUCTS_FOR_GUESTS', true);
        $this->setDiscount(ProductsFixture::ID_ARTICHOKE, 10);

        $this->get($this->Slug->getAllProducts());
        $this->assertResponseOk();
        $menu = $this->getSidebarCategoriesMenu();
        $this->assertMatchesRegularExpression($this->getMenuItemRegex($this->Slug->getDiscountedProducts(), 'Im Angebot', 1), $menu);
        $this->assertStringNotContainsString('href="' . $this->Slug->getFavorites() . '"', $menu);
        $this->assertResponseNotContains('href="' . $this->Slug->getFavorites() . '"');
    }

    public function testFavoritesLinkWithZeroFavorites(): void
    {
        $this->loginAsCustomer();
        $this->get($this->Slug->getAllProducts());
        $this->assertResponseOk();
        $this->assertMatchesRegularExpression(
            $this->getMenuItemRegex($this->Slug->getFavorites(), 'Favoriten', 0),
            $this->getSidebarCategoriesMenu(),
        );
    }

    public function testFavoritesLinkCountsOnlyOnlineAndOrderableFavorites(): void
    {
        $customerId = Configure::read('test.customerId');
        $this->addFavorite($customerId, ProductsFixture::ID_ARTICHOKE);
        $this->addFavorite($customerId, ProductsFixture::ID_GARLIC);
        $this->addFavorite($customerId, ProductsFixture::ID_CHARD);
        // offline: zählt nicht
        $this->getTableLocator()->get('Products')->updateAll(['active' => APP_OFF], ['id_product' => ProductsFixture::ID_CHARD]);
        // Favorit eines anderen Kunden zählt nicht
        $this->addFavorite(Configure::read('test.adminId'), ProductsFixture::ID_MILK);
        Cache::clearAll();

        $this->loginAsCustomer();
        $this->get($this->Slug->getAllProducts());
        $menu = $this->getSidebarCategoriesMenu();
        $favoritesRegex = $this->getMenuItemRegex($this->Slug->getFavorites(), 'Favoriten', 2);
        $this->assertMatchesRegularExpression($favoritesRegex, $menu);
        // auch im Hauptmenü unter "Shop"
        $this->assertSame(2, preg_match_all($favoritesRegex, $this->_getBodyAsString()));

        // Reihenfolge: Alle Produkte, Neue Produkte, Favoriten, Bunt gemischt
        $this->assertMatchesRegularExpression(
            '`href="' . preg_quote($this->Slug->getNewProducts(), '`') . '".*href="/favoriten".*href="' . preg_quote($this->Slug->getRandomProducts(), '`') . '"`s',
            $menu,
        );

        // Seite /favoriten zeigt dieselben Produkte
        $this->get($this->Slug->getFavorites());
        $this->assertResponseOk();
        $this->assertResponseContains('2 Produkte gefunden');
    }

    public function testFavoritesCountIsPerCustomer(): void
    {
        $this->addFavorite(Configure::read('test.customerId'), ProductsFixture::ID_ARTICHOKE);
        $this->addFavorite(Configure::read('test.adminId'), ProductsFixture::ID_ARTICHOKE);
        $this->addFavorite(Configure::read('test.adminId'), ProductsFixture::ID_GARLIC);
        Cache::clearAll();

        $this->loginAsCustomer();
        $this->get($this->Slug->getAllProducts());
        $this->assertMatchesRegularExpression($this->getMenuItemRegex($this->Slug->getFavorites(), 'Favoriten', 1), $this->getSidebarCategoriesMenu());

        // Menü-Cache darf die Anzahl des vorigen Kunden nicht wiederverwenden
        $this->loginAsAdmin();
        $this->get($this->Slug->getAllProducts());
        $this->assertMatchesRegularExpression($this->getMenuItemRegex($this->Slug->getFavorites(), 'Favoriten', 2), $this->getSidebarCategoriesMenu());
    }

    public function testNoFavoritesLinkForManufacturer(): void
    {
        $this->loginAsVegetableManufacturer();
        $this->get($this->Slug->getAllProducts());
        $this->assertResponseOk();
        $this->assertResponseNotContains('href="' . $this->Slug->getFavorites() . '"');
    }

    public function testFilterBlockHasNoShopFilters(): void
    {
        $this->loginAsCustomer();
        $this->get($this->Slug->getAllProducts());
        $this->assertResponseNotContains('shop-filter');
        $this->assertResponseNotContains('Nur Favoriten');
        $this->assertResponseNotContains('Nur Produkte im Angebot');
        $this->assertResponseNotContains('Nur neue Produkte');
        // "Neue Produkte" bleibt unverändert
        $this->assertMatchesRegularExpression($this->getMenuItemRegex($this->Slug->getNewProducts(), 'Neue Produkte', 0), $this->getSidebarCategoriesMenu());
    }

}
