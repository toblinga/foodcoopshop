<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Test\Fixture\ProductsFixture;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use App\Test\TestCase\Traits\LoginTrait;
use Cake\Cache\Cache;
use Cake\I18n\DateTime;

/**
 * Abzeichen "Beliebt" am Produktbild: in Listen und auf der Detailseite, links oben zusammen mit Neu und Rabatt.
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class PopularBadgeTest extends AppCakeTestCase
{

    use AppIntegrationTestTrait;
    use LoginTrait;

    private const ARTICHOKE = ProductsFixture::ID_ARTICHOKE;

    private const POPULAR_BADGE = '<span class="image-badge image-badge-popular">Beliebt</span>';

    /**
     * @param array<string, mixed> $fields
     */
    private function setProduct(int $productId, array $fields): void
    {
        $this->getTableLocator()->get('Products')->updateAll($fields, ['id_product' => $productId]);
        Cache::clearAll();
    }

    private function getDetailUrl(int $productId): string
    {
        $name = $this->getTableLocator()->get('Products')->get($productId)->name;
        return $this->Slug->getProductDetail($productId, $name);
    }

    public function testBadgeInListAndOnDetailPage(): void
    {
        $this->setProduct(self::ARTICHOKE, ['popular_manual' => true]);
        $this->loginAsCustomer();

        $this->get($this->Slug->getAllProducts());
        $this->assertResponseOk();
        $this->assertResponseContains(self::POPULAR_BADGE);

        $this->get($this->getDetailUrl(self::ARTICHOKE));
        $this->assertResponseOk();
        $this->assertResponseContains(self::POPULAR_BADGE);
    }

    public function testNoBadgeOutsidePeriod(): void
    {
        $this->setProduct(self::ARTICHOKE, ['popular_manual' => true, 'popular_from' => '2020-01-01', 'popular_to' => '2020-01-31']);
        $this->getTableLocator()->get('ProductPopularity')->getConnection()->execute('DELETE FROM fcs_product_popularity');
        $this->loginAsCustomer();

        $this->get($this->getDetailUrl(self::ARTICHOKE));
        $this->assertResponseOk();
        $this->assertResponseNotContains('image-badge-popular');
    }

    public function testBadgesAreStackedPopularNewDiscount(): void
    {
        $this->setProduct(self::ARTICHOKE, [
            'popular_manual' => true,
            'new' => DateTime::now()->format('Y-m-d H:i:s'),
            'discount_percent' => 10,
        ]);
        $this->loginAsCustomer();

        $this->get($this->getDetailUrl(self::ARTICHOKE));
        $this->assertResponseOk();
        $this->assertResponseContains('<div class="image-badges">' . self::POPULAR_BADGE);
        $body = (string) $this->_response->getBody();
        $popular = strpos($body, 'image-badge-popular');
        $new = strpos($body, 'image-badge-new');
        $discount = strpos($body, 'image-badge discount-badge');
        $this->assertNotFalse($new);
        $this->assertNotFalse($discount);
        $this->assertLessThan($new, $popular);
        $this->assertLessThan($discount, $new);
        // kein Icon an den Abzeichen "Beliebt" und "Neu"
        $this->assertStringNotContainsString('<i ', substr($body, $popular, $discount - $popular));
        // Detailseite: "Neu" ist ein Link auf die neuen Produkte, ohne Button-Klassen
        $this->assertResponseContains('<a href="' . $this->Slug->getNewProducts() . '" class="image-badge image-badge-new" title="Neu">Neu</a>');
    }

}
