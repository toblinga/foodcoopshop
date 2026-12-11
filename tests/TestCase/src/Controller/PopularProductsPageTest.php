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
 * Shop-Menü "Beliebt (x)" und Seite "Beliebt": manuell markierte Produkte (mit Zeitraum) zuerst, dann die Auswertung,
 * ohne Auffüllen mit Zufallsprodukten; Link nur mit mindestens einem beliebten Produkt.
 */

use App\Test\Fixture\ProductsFixture;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use App\Test\TestCase\Traits\LoginTrait;
use Cake\Cache\Cache;
use Cake\I18n\Date;

class PopularProductsPageTest extends AppCakeTestCase
{

    use AppIntegrationTestTrait;
    use LoginTrait;

    public function setUp(): void
    {
        parent::setUp();
        $this->getTableLocator()->get('ProductPopularity')->getConnection()->execute('DELETE FROM fcs_product_popularity');
        $this->getTableLocator()->get('Products')->updateAll(['popular_manual' => false, 'popular_from' => null, 'popular_to' => null], ['1 = 1']);
        Cache::clearAll();
    }

    private function markPopular(int $productId, ?Date $from = null, ?Date $to = null): void
    {
        $this->getTableLocator()->get('Products')->updateAll(
            ['popular_manual' => true, 'popular_from' => $from, 'popular_to' => $to],
            ['id_product' => $productId],
        );
        Cache::clearAll();
    }

    /**
     * @param array<int, int> $customerCountByProductId
     */
    private function setAnalysis(array $customerCountByProductId): void
    {
        $connection = $this->getTableLocator()->get('ProductPopularity')->getConnection();
        $connection->execute('DELETE FROM fcs_product_popularity');
        foreach ($customerCountByProductId as $productId => $customerCount) {
            $connection->insert('fcs_product_popularity', ['id_product' => $productId, 'customer_count' => $customerCount]);
        }
        Cache::clearAll();
    }

    private function getMenuItemRegex(int $count): string
    {
        return '`<a href="/beliebt"[^>]*><i class="fas fa-fire"></i><span class="menu-item-label">Beliebt <span class="additional-info"> \(' . $count . '\)</span></span></a>`';
    }

    public function testNoLinkWithoutPopularProducts(): void
    {
        // manuell markiert, aber erst ab morgen: zählt nicht
        $this->markPopular(ProductsFixture::ID_ARTICHOKE, Date::now()->addDays(1));
        $this->loginAsCustomer();
        $this->get($this->Slug->getAllProducts());
        $this->assertResponseOk();
        $this->assertResponseNotContains('href="/beliebt"');

        // Seite selbst: leer, keine Zufallsprodukte
        $this->get('/beliebt');
        $this->assertResponseOk();
        $this->assertResponseContains('0 Produkte gefunden');
        $this->assertResponseNotContains('id="pw-');
    }

    public function testManualFirstThenAnalysisWithoutRandomProducts(): void
    {
        $this->markPopular(ProductsFixture::ID_GARLIC, Date::now()->subDays(1), Date::now()->addDays(1));
        $this->markPopular(ProductsFixture::ID_MILK, null, Date::now()->subDays(1)); // abgelaufen
        $this->setAnalysis([ProductsFixture::ID_ARTICHOKE => 5, ProductsFixture::ID_GARLIC => 3]);

        $this->loginAsCustomer();
        $this->get($this->Slug->getAllProducts());
        $this->assertResponseOk();
        $this->assertMatchesRegularExpression($this->getMenuItemRegex(2), $this->_getBodyAsString());
        // Reihenfolge im Menü: Neue Produkte, Beliebt, Bunt gemischt
        $this->assertMatchesRegularExpression(
            '`<ul id="categories-menu".*href="' . preg_quote($this->Slug->getNewProducts(), '`') . '".*href="/beliebt".*href="' . preg_quote($this->Slug->getRandomProducts(), '`') . '"`s',
            $this->_getBodyAsString(),
        );

        $this->get('/beliebt');
        $this->assertResponseOk();
        $this->assertResponseContains('<span class="left">Beliebt</span>');
        $this->assertResponseContains('2 Produkte gefunden');
        $this->assertResponseContains('class="products-wrapper kacheln"');
        $body = $this->_getBodyAsString();
        $garlicPos = strpos($body, 'id="pw-' . ProductsFixture::ID_GARLIC . '"');
        $artichokePos = strpos($body, 'id="pw-' . ProductsFixture::ID_ARTICHOKE . '"');
        $this->assertNotFalse($garlicPos);
        $this->assertNotFalse($artichokePos);
        $this->assertLessThan($artichokePos, $garlicPos, 'manuell markierte Produkte zuerst');
        $this->assertResponseNotContains('id="pw-' . ProductsFixture::ID_MILK . '"');
        $this->assertSame(2, substr_count($body, 'class="pw '));
    }

    public function testOfflineProductsAreNotShown(): void
    {
        $this->setAnalysis([ProductsFixture::ID_ARTICHOKE => 5, ProductsFixture::ID_CHARD => 4]);
        $this->getTableLocator()->get('Products')->updateAll(['active' => APP_OFF], ['id_product' => ProductsFixture::ID_CHARD]);
        Cache::clearAll();

        $this->changeConfiguration('FCS_SHOW_PRODUCTS_FOR_GUESTS', true);
        $this->get($this->Slug->getAllProducts());
        $this->assertMatchesRegularExpression($this->getMenuItemRegex(1), $this->_getBodyAsString());
        $this->get('/beliebt');
        $this->assertResponseOk();
        $this->assertResponseContains('id="pw-' . ProductsFixture::ID_ARTICHOKE . '"');
        $this->assertResponseNotContains('id="pw-' . ProductsFixture::ID_CHARD . '"');
    }

    public function testMenuFollowsAnalysisWithoutProductSave(): void
    {
        $this->loginAsCustomer();
        $this->get($this->Slug->getAllProducts());
        $this->assertResponseNotContains('href="/beliebt"');

        // Cronjob schreibt die Auswertung neu (ohne Cache leeren)
        $connection = $this->getTableLocator()->get('ProductPopularity')->getConnection();
        $connection->insert('fcs_product_popularity', ['id_product' => ProductsFixture::ID_ARTICHOKE, 'customer_count' => 2]);
        $this->get($this->Slug->getAllProducts());
        $this->assertMatchesRegularExpression($this->getMenuItemRegex(1), $this->_getBodyAsString());
    }

}
