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

use App\Services\CatalogService;
use App\Test\Fixture\ProductsFixture;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use App\Test\TestCase\Traits\LoginTrait;
use Cake\Cache\Cache;
use Cake\Core\Configure;

class ShopSearchTest extends AppCakeTestCase
{

    use AppIntegrationTestTrait;
    use LoginTrait;

    private const int MANUFACTURER_MEAT = 4;
    private const int MANUFACTURER_VEGETABLES = 5;
    private const int MANUFACTURER_MILK = 15;

    public function setUp(): void
    {
        parent::setUp();
        $this->changeConfiguration('FCS_SHOW_PRODUCTS_FOR_GUESTS', true);
        Cache::clearAll();
    }

    public function tearDown(): void
    {
        Cache::clearAll();
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function updateManufacturer(int $manufacturerId, array $fields): void
    {
        $this->getTableLocator()->get('Manufacturers')->updateAll($fields, ['id_manufacturer' => $manufacturerId]);
        Cache::clearAll();
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function updateProduct(int $productId, array $fields): void
    {
        $this->getTableLocator()->get('Products')->updateAll($fields, ['id_product' => $productId]);
        Cache::clearAll();
    }

    /**
     * Direkt in die Tabelle, damit der Inhalt genau so gespeichert ist wie angegeben.
     *
     * @param array<string, mixed> $fields
     */
    private function addBlogPost(string $title, string $content, array $fields = []): int
    {
        $connection = $this->getTableLocator()->get('BlogPosts')->getConnection();
        $connection->insert('fcs_blog_posts', array_merge([
            'title' => $title,
            'short_description' => '',
            'content' => $content,
            'id_customer' => 88,
            'id_manufacturer' => 0,
            'is_private' => 0,
            'active' => 1,
            'created' => '2026-01-01 10:00:00',
            'modified' => '2026-01-01 10:00:00',
        ], $fields));
        return (int) $connection->getDriver()->lastInsertId();
    }

    private function getSearchUrl(string $keyword, ?int $page = null): string
    {
        return '/suche?' . http_build_query(['keyword' => $keyword] + ($page !== null ? ['page' => $page] : []));
    }

    /**
     * @return array<string, list<int>> Abschnitt => IDs in der angezeigten Reihenfolge
     */
    private function search(string $keyword, ?int $page = null): array
    {
        $this->get($this->getSearchUrl($keyword, $page));
        $this->assertResponseOk();
        $patterns = [
            'manufacturers' => '`<h4><a href="/hersteller/(\d+)-`',
            'products' => '`id="pw-(\d+)"`',
            'recipes' => '`<h3>\s*<a href="/aktuelles/(\d+)-`',
            'blog-posts' => '`<a class="blog-post-wrapper swiper-slide" href="/aktuelles/(\d+)-`',
        ];
        $sections = [];
        preg_match_all('`<section class="shop-section" id="search-([a-z-]+)">(.*?)</section>`s', $this->_getBodyAsString(), $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            preg_match_all($patterns[$match[1]], $match[2], $ids);
            $sections[$match[1]] = array_map('intval', $ids[1]);
        }
        return $sections;
    }

    /**
     * @return array<string, int>
     */
    private function createSunTestData(): array
    {
        $this->updateManufacturer(self::MANUFACTURER_VEGETABLES, ['name' => 'Biohof Sonnerer']);
        $this->updateManufacturer(self::MANUFACTURER_MILK, ['name' => 'Sonnentor']);
        $this->updateProduct(ProductsFixture::ID_FRANKFURTERS, ['description' => '<p>An der <b>Sonne</b> getrocknet</p>']);
        $this->updateProduct(ProductsFixture::ID_TROUT, ['description_short' => 'mit Sonnenblumen']);
        $this->updateProduct(ProductsFixture::ID_BRATWURST, ['name' => 'Wurst Morgensonne']);
        $this->updateProduct(ProductsFixture::ID_GARLIC, ['name' => 'Sonnenknoblauch']);
        $this->getTableLocator()->get('Attributes')->updateAll(['name' => 'Sonnengelb'], ['id_attribute' => 33]); // Milch
        Cache::clearAll();
        return [
            'recipeContent' => $this->addBlogPost('Kuchen', '<h2>Zutaten</h2><p>Sonnenblumenkerne</p>', ['modified' => '2026-03-01 10:00:00']),
            'recipeTitle' => $this->addBlogPost('Sonnenbrot', '<h2>Zutaten</h2><p>Mehl</p>'),
            'blogContent' => $this->addBlogPost('Sommer', '<p>Viel Sonne am Feld</p>', ['modified' => '2026-03-01 10:00:00']),
            'blogShort' => $this->addBlogPost('Herbst', '<p>Regen</p>', ['short_description' => 'Letzte Sonnentage', 'modified' => '2026-02-01 10:00:00']),
            'blogTitle' => $this->addBlogPost('Sonne satt', '<p>Text</p>'),
        ];
    }

    public function testSectionsAndOrder(): void
    {
        $ids = $this->createSunTestData();
        $expected = [
            'manufacturers' => [self::MANUFACTURER_MILK, self::MANUFACTURER_VEGETABLES],
            // Name beginnt mit, Name enthält, Variante, Text (nach Name)
            'products' => [ProductsFixture::ID_GARLIC, ProductsFixture::ID_BRATWURST, ProductsFixture::ID_MILK, ProductsFixture::ID_TROUT, ProductsFixture::ID_FRANKFURTERS],
            'recipes' => [$ids['recipeTitle'], $ids['recipeContent']],
            'blog-posts' => [$ids['blogTitle'], $ids['blogContent'], $ids['blogShort']],
        ];
        $this->assertSame($expected, $this->search('Sonne'));
        foreach (['manufacturers' => 'Hersteller (2)', 'products' => 'Produkte (5)', 'recipes' => 'Rezepte (2)', 'blog-posts' => 'Blogeinträge (3)'] as $id => $label) {
            $this->assertResponseContains('<h2 class="shop-section-heading">' . $label . '</h2>');
            $this->assertResponseContains('href="#search-' . $id . '">' . $label . '</a>');
        }

        $this->assertSame($expected, $this->search(' sONNE '), 'Groß-/Kleinschreibung und Leerzeichen');

        $this->loginAsCustomer();
        $this->assertSame($expected, $this->search('Sonne'));
    }

    public function testProductsOfMatchingManufacturerAreNotProductHits(): void
    {
        $this->updateManufacturer(self::MANUFACTURER_VEGETABLES, ['name' => 'Sonnenhof']);
        $this->assertSame(['manufacturers' => [self::MANUFACTURER_VEGETABLES]], $this->search('Sonnenhof'));
        $this->assertResponseNotContains('search-section-links');
        $this->assertResponseNotContains('0 Produkt');
        $this->assertResponseNotContains('wurde nichts gefunden');
    }

    public function testOnlyOneSection(): void
    {
        $recipeId = $this->addBlogPost('Sonnenbrot', '<p>Zutaten: Mehl</p>');
        $this->assertSame(['recipes' => [$recipeId]], $this->search('Sonnenbrot'));
        $blogPostId = $this->addBlogPost('Sonnenfest', '<p>Text</p>');
        $this->assertSame(['blog-posts' => [$blogPostId]], $this->search('Sonnenfest'));
        $this->assertSame(['products' => [ProductsFixture::ID_ARTICHOKE]], $this->search('artischocke'));
        $this->assertResponseNotContains('search-section-links');
    }

    public function testNothingFound(): void
    {
        $this->assertSame([], $this->search('gibtesnicht'));
        $this->assertResponseContains('Zu „gibtesnicht“ wurde nichts gefunden.');
        $this->assertResponseNotContains('0 Produkt');
        $this->assertResponseNotContains('search-section-links');

        $this->get('/suche?keyword=');
        $this->assertResponseCode(404);
        $this->get('/suche?keyword[]=x');
        $this->assertResponseCode(404);
    }

    public function testVisibilityOfManufacturersAndProducts(): void
    {
        $this->updateManufacturer(self::MANUFACTURER_MEAT, ['name' => 'Sonne inaktiv', 'active' => 0]);
        $this->updateManufacturer(self::MANUFACTURER_MILK, ['name' => 'Sonne privat', 'is_private' => 1]);
        $this->updateProduct(ProductsFixture::ID_BEEF, ['name' => 'Sonnenrind']); // Hersteller inaktiv
        $this->updateProduct(ProductsFixture::ID_MILK, ['name' => 'Sonnenmilch']); // Hersteller privat
        $this->updateProduct(ProductsFixture::ID_GARLIC, ['name' => 'Sonnenknoblauch', 'active' => 0]);

        $this->assertSame([], $this->search('Sonne'));
        $this->loginAsCustomer();
        $this->assertSame(['manufacturers' => [self::MANUFACTURER_MILK], 'products' => [ProductsFixture::ID_MILK]], $this->search('Sonne'));
    }

    public function testVisibilityOfRecipesAndBlogPosts(): void
    {
        $this->updateManufacturer(self::MANUFACTURER_MILK, ['is_private' => 1]);
        foreach (['<p>Text</p>', '<p>Zutaten</p>'] as $content) {
            $this->addBlogPost('Sonne inaktiv', $content, ['active' => 0]);
            $private[] = $this->addBlogPost('Sonne privat', $content, ['is_private' => 1, 'modified' => '2026-02-01 10:00:00']);
            $private[] = $this->addBlogPost('Sonne privater Hersteller', $content, ['id_manufacturer' => self::MANUFACTURER_MILK]);
        }
        $this->assertSame([], $this->search('Sonne'));
        $this->loginAsCustomer();
        $this->assertSame(['recipes' => [$private[2], $private[3]], 'blog-posts' => [$private[0], $private[1]]], $this->search('Sonne'));
    }

    public function testGuestWithoutPermissionToSeeProducts(): void
    {
        $this->changeConfiguration('FCS_SHOW_PRODUCTS_FOR_GUESTS', 0);
        $this->get($this->getSearchUrl('Sonne'));
        $this->assertRedirectContains($this->Slug->getLogin());
    }

    public function testHtmlIsNotSearched(): void
    {
        $html = '<p class="sonne"><!-- sonne --><a href="https://example.com/sonne"><img src="/files/sonne.jpg" alt="a > b sonne" /></a>Text</p>';
        $this->addBlogPost('Beitrag', $html);
        $this->addBlogPost('Rezept', $html . '<p>Zutaten</p>');
        $this->updateProduct(ProductsFixture::ID_GARLIC, ['description' => $html, 'description_short' => $html]);
        $this->assertSame([], $this->search('Sonne'));
        $this->assertSame([], $this->search('href'));

        // Auszeichnung im Wort, Wörter in getrennten Blöcken
        $id = $this->addBlogPost('Fest', '<p>Son<b>nen</b>wende</p><p>Feuer</p>');
        $this->assertSame(['blog-posts' => [$id]], $this->search('Sonnenwende Feuer'));
        $this->assertSame([], $this->search('SonnenwendeFeuer'));
    }

    public function testUmlauts(): void
    {
        $encoded = $this->addBlogPost('A', '<p>frisches Gem&uuml;sebeet</p>', ['modified' => '2026-03-01 10:00:00']);
        $raw = $this->addBlogPost('B', '<p>GEMÜSEBEET</p>');
        $this->updateProduct(ProductsFixture::ID_GARLIC, ['name' => 'Gemüsebeet-Set']);
        $expected = ['products' => [ProductsFixture::ID_GARLIC], 'blog-posts' => [$encoded, $raw]];
        $this->assertSame($expected, $this->search('gemüsebeet'));
        // zerlegte Schreibweise (macOS): u + Trema
        $this->assertSame($expected, $this->search("gemu\u{0308}sebeet"));
        $this->assertSame([], $this->search('gemusebeet'));
    }

    public function testComparisonIsTheSameAsInDatabase(): void
    {
        $connection = $this->getTableLocator()->get('BlogPosts')->getConnection();
        $words = ['Käse', 'KÄSE', 'Kase', 'Kaese', 'Straße', 'Strasse', 'Café', 'cafe', 'Öl', 'Ol', 'Crème', 'creme'];
        foreach ($words as $haystack) {
            foreach ($words as $term) {
                $row = $connection->execute(
                    'SELECT CONVERT(:haystack USING utf8mb4) COLLATE utf8mb4_german2_ci LIKE CONVERT(:term USING utf8mb4) COLLATE utf8mb4_german2_ci AS matches',
                    ['haystack' => $haystack, 'term' => '%' . $term . '%'],
                )->fetch('assoc');
                $this->assertSame((bool) $row['matches'], (new \App\Services\Search\SearchTextMatcher($term))->contains($haystack), $haystack . ' / ' . $term);
            }
        }
    }

    public function testLikeWildcardsAreLiteral(): void
    {
        $this->assertSame([], $this->search('%'));
        $this->assertSame([], $this->search('_'));
        $this->updateProduct(ProductsFixture::ID_GARLIC, ['description_short' => '70% Kakao']);
        $id = $this->addBlogPost('Datei', '<p>mein_text</p>');
        $this->assertSame(['products' => [ProductsFixture::ID_GARLIC]], $this->search('70%'));
        $this->assertSame(['blog-posts' => [$id]], $this->search('n_t'));
    }

    public function testAmpersandAndEncoding(): void
    {
        // in der Datenbank stehen beide Schreibweisen
        $this->updateManufacturer(self::MANUFACTURER_VEGETABLES, ['name' => 'Salz &amp; Korn']);
        $this->updateProduct(ProductsFixture::ID_GARLIC, ['name' => 'Salz & Korn Mix']);
        $this->updateProduct(ProductsFixture::ID_TROUT, ['name' => 'Salz &amp; Korn Würze']);
        $recipeId = $this->addBlogPost('Salz &amp; Korn Brot', '<p>Zutaten</p>');
        $blogPostId = $this->addBlogPost('Markt', '<p>Salz &amp; Korn</p>');
        $this->assertSame([
            'manufacturers' => [self::MANUFACTURER_VEGETABLES],
            'products' => [ProductsFixture::ID_GARLIC, ProductsFixture::ID_TROUT],
            'recipes' => [$recipeId],
            'blog-posts' => [$blogPostId],
        ], $this->search('Salz & Korn'));
        $this->assertResponseContains('<h1>Suche "Salz &amp; Korn"</h1>');
        $this->assertResponseContains('value="Salz &amp; Korn"');
        // nur der Ergebnisbereich: der Tooltip im Hersteller-Menue links kodiert Namen auf allen Seiten doppelt
        $results = strstr((string) $this->_response->getBody(), '<div class="search-results">');
        $this->assertIsString($results);
        $this->assertStringNotContainsString('&amp;amp;', $results);
        // der Teil einer Entity ist kein Treffer
        $this->assertSame([], $this->search('amp;'));
    }

    public function testXss(): void
    {
        $this->assertSame([], $this->search('"><script>alert(1)</script>'));
        $this->assertResponseNotContains('<script>alert(1)');
        $this->assertResponseContains('Zu „&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;“ wurde nichts gefunden.');
        $this->assertResponseNotContains('&amp;lt;');
        $this->assertSame([], $this->search("\xFF"));
    }

    public function testManyHitsAreExpandable(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            $this->addBlogPost('Sonnentag ' . $i, '<p>Text</p>');
        }
        $this->assertCount(12, $this->search('Sonnentag')['blog-posts']);
        $this->assertResponseContains('Blogeinträge (12)');
        $this->assertResponseContains('4 weitere anzeigen');
        [$visible, $hidden] = explode('<details class="search-more">', $this->_getBodyAsString());
        $this->assertSame(8, substr_count($visible, '<a class="blog-post-wrapper'));
        $this->assertSame(4, substr_count($hidden, '<a class="blog-post-wrapper'));
    }

    public function testPagination(): void
    {
        $connection = $this->getTableLocator()->get('Products')->getConnection();
        $product = $connection->selectQuery('*', 'fcs_product')->where(['id_product' => ProductsFixture::ID_ARTICHOKE])->execute()->fetch('assoc');
        $stock = $connection->selectQuery('*', 'fcs_stock_available')->where(['id_product' => ProductsFixture::ID_ARTICHOKE, 'id_product_attribute' => 0])->execute()->fetch('assoc');
        unset($product['id_product'], $stock['id_stock_available']);
        $count = CatalogService::MAX_PRODUCTS_PER_PAGE + 3;
        for ($i = 1; $i <= $count; $i++) {
            // die letzten drei haben den Treffer nur im Text und stehen trotz ihres Namens am Schluss
            $isTextHit = $i > CatalogService::MAX_PRODUCTS_PER_PAGE;
            $connection->insert('fcs_product', array_merge($product, [
                'name' => $isTextHit ? 'AAA ' . $i : sprintf('Salz & Korn %03d', $i),
                'description' => $isTextHit ? '<p>Salz &amp; Korn</p>' : '',
            ]));
            $productId = (int) $connection->getDriver()->lastInsertId();
            $productIds[] = $productId;
            $connection->insert('fcs_stock_available', array_merge($stock, ['id_product' => $productId]));
            $connection->insert('fcs_category_product', ['id_category' => Configure::read('app.categoryAllProducts'), 'id_product' => $productId]);
        }
        $blogPostId = $this->addBlogPost('Salz &amp; Korn', '<p>Text</p>');
        Cache::clearAll();

        $sections = $this->search('Salz & Korn');
        $this->assertSame(['products', 'blog-posts'], array_keys($sections));
        $this->assertSame(array_slice($productIds, 0, 100), $sections['products']);
        $this->assertSame([$blogPostId], $sections['blog-posts']);
        $this->assertResponseContains('Produkte (103)');
        $this->assertResponseContains('Seite 1 von 2');
        $this->assertResponseContains('href="/suche?page=2&amp;keyword=Salz+%26+Korn"');

        $sections = $this->search('Salz & Korn', 2);
        $this->assertSame(['products' => array_slice($productIds, 100)], $sections);
        $this->assertResponseContains('Produkte (103)');
        $this->assertResponseContains('Seite 2 von 2');
        $this->assertResponseNotContains('search-section-links');
        // zurück auf Seite 1 mit Suchbegriff
        $this->assertResponseContains('href="/suche?keyword=Salz+%26+Korn"');

        $this->get($this->getSearchUrl('Salz & Korn', 1));
        $this->assertRedirect('/suche?keyword=Salz+%26+Korn');
        $this->get($this->getSearchUrl('Salz & Korn', 3));
        $this->assertResponseCode(404);
    }

    public function testProductIdAndBarcode(): void
    {
        $this->assertSame(['products' => [ProductsFixture::ID_ARTICHOKE]], $this->search((string) ProductsFixture::ID_ARTICHOKE));
        $this->assertSame([], $this->search(ProductsFixture::ID_ARTICHOKE . ' Stück'));

        $barcodes = $this->getTableLocator()->get('BarcodeProducts')->find('all')->disableHydration()->orderBy(['id' => 'ASC'])->toArray();
        $this->assertSame([], $this->search($barcodes[0]['barcode']));
        $this->changeConfiguration('FCS_SELF_SERVICE_MODE_FOR_STOCK_PRODUCTS_ENABLED', 1);
        $this->assertSame(['products' => [ProductsFixture::ID_STOCK_PRODUCT_A]], $this->search($barcodes[0]['barcode']));
        $this->assertSame(['products' => [ProductsFixture::ID_STOCK_PRODUCT_WITH_ATTRIBUTES]], $this->search($barcodes[1]['barcode']));
    }

    public function testSelfServiceSearchIsUnchanged(): void
    {
        $this->createSunTestData();
        $this->changeConfiguration('FCS_SELF_SERVICE_MODE_FOR_STOCK_PRODUCTS_ENABLED', 1);
        Configure::write('app.selfServiceModeShowOnlyStockProducts', false);
        $this->loginAsSuperadmin();
        $this->get($this->Slug->getSelfService('Sonne'));
        $this->assertResponseOk();
        preg_match_all('`id="pw-(\d+)"`', $this->_getBodyAsString(), $matches);
        // ohne Treffer nur in der langen Beschreibung (Frankfurter), keine Abschnitte
        $this->assertSame(
            [ProductsFixture::ID_GARLIC, ProductsFixture::ID_BRATWURST, ProductsFixture::ID_MILK, ProductsFixture::ID_TROUT],
            array_map('intval', $matches[1]),
        );
        $this->assertResponseNotContains('search-results');
        $this->assertResponseNotContains('Sonnenbrot');
    }

}
