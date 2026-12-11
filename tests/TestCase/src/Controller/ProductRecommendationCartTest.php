<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Model\Entity\OrderDetail;
use App\Services\ProductRecommendation\ProductRecommendationService as Service;
use App\Test\Fixture\ProductsFixture;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use App\Test\TestCase\Traits\LoginTrait;
use Cake\Cache\Cache;
use Cake\I18n\DateTime;

/**
 * Slider "Das könnte dir auch schmecken" über dem Warenkorb. Eingeloggt ist das Demo-Mitglied (Konto 87).
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class ProductRecommendationCartTest extends AppCakeTestCase
{

    use AppIntegrationTestTrait;
    use LoginTrait;

    private const MILK = ProductsFixture::ID_MILK;
    private const CHARD = ProductsFixture::ID_CHARD;
    private const GARLIC = ProductsFixture::ID_GARLIC;
    private const TROUT = ProductsFixture::ID_TROUT;

    private function addOrderDetail(int $customerId, int $productId, string $pickupDay, DateTime $created): void
    {
        $this->getTableLocator()->get('OrderDetails')->getConnection()->insert('fcs_order_detail', [
            'product_id' => $productId,
            'product_attribute_id' => 0,
            'product_name' => 'Testprodukt',
            'product_amount' => 1,
            'total_price_tax_incl' => 1.00,
            'total_price_tax_excl' => 0.91,
            'tax_unit_amount' => 0.09,
            'tax_total_amount' => 0.09,
            'tax_rate' => 10.00,
            'deposit' => 0.00,
            'id_customer' => $customerId,
            'id_cart_product' => 0,
            'order_state' => OrderDetail::STATE_OPEN,
            'pickup_day' => $pickupDay,
            'shopping_price' => 'SP',
            'created' => $created->format('Y-m-d H:i:s'),
            'modified' => $created->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * 88, 89, 90 haben CHARD zusammen mit GARLIC und TROUT bestellt; alle drei sind damit auch "gerade beliebt".
     * Die Fixture-Bestellungen von Konto 87 werden entfernt, damit keine eigene Historie mitspielt.
     */
    private function prepareData(): void
    {
        $this->getTableLocator()->get('OrderDetails')->deleteAll(['id_customer' => 87]);
        foreach ([88, 89, 90] as $customerId) {
            foreach ([self::CHARD, self::GARLIC, self::TROUT] as $productId) {
                $this->addOrderDetail($customerId, $productId, '2026-12-18', DateTime::now()->subDays(2));
            }
        }
        (new Service())->rebuild();
    }

    private function getCardLink(int $productId): string
    {
        $name = $this->getTableLocator()->get('Products')->get($productId)->name;
        return '<a class="product-slider-name" href="' . $this->Slug->getProductDetail($productId, $name) . '"';
    }

    public function testNoSuggestionsWithoutProductsInCart(): void
    {
        $this->changeConfiguration(Service::SETTING_ENABLED, 1);
        $this->prepareData();
        $this->loginAsCustomer();

        // Auswertung liefert beliebte Produkte, aber ohne Warenkorb-Produkte gibt es keine Basis für Vorschläge
        $this->assertSame([], (new Service())->getCartSuggestions(87, []));

        $this->get($this->Slug->getCartDetail());

        $this->assertResponseOk();
        $this->assertResponseNotContains('cart-recommendations');
    }

    public function testSuggestionsAboveCartBasedOnCartProducts(): void
    {
        $this->changeConfiguration(Service::SETTING_ENABLED, 1);
        $this->prepareData();
        $this->loginAsCustomer();
        $this->addProductToCart(self::CHARD, 1);

        $this->get($this->Slug->getCartDetail());

        $this->assertResponseOk();
        $this->assertResponseContains('cart-recommendations');
        $this->assertResponseContains('Das könnte dir auch schmecken');
        $this->assertResponseContains($this->getCardLink(self::GARLIC));
        $this->assertResponseContains($this->getCardLink(self::TROUT));
        // Produkte im Warenkorb werden nicht vorgeschlagen
        $this->assertResponseNotContains($this->getCardLink(self::CHARD));
        // Slider steht über der Überschrift "Dein Warenkorb"
        $body = (string) $this->_response->getBody();
        $this->assertLessThan(strpos($body, '<h1>Dein Warenkorb</h1>'), strpos($body, 'cart-recommendations'));
        // ohne Rabatt keine Abzeichen am Bild, auch nicht "Beliebt" (GARLIC und TROUT sind gerade beliebt)
        $this->assertDoesNotMatchRegularExpression('/product-slider-card.*?image-badges/s', $body);
    }

    public function testSliderShowsOnlyDiscountBadge(): void
    {
        $this->changeConfiguration(Service::SETTING_ENABLED, 1);
        $this->prepareData();
        $this->getTableLocator()->get('Products')->updateAll(
            ['new' => DateTime::now()->format('Y-m-d H:i:s')],
            ['id_product IN' => [self::GARLIC, self::TROUT]],
        );
        $this->getTableLocator()->get('Products')->changeDiscount([self::GARLIC], 20, null, null);
        Cache::clearAll();
        $this->loginAsCustomer();
        $this->addProductToCart(self::CHARD, 1);

        $this->get($this->Slug->getCartDetail());

        $this->assertResponseOk();
        $body = (string) $this->_response->getBody();
        $sliderStart = strpos($body, 'cart-recommendations');
        $this->assertNotFalse($sliderStart);
        $slider = substr($body, $sliderStart, strpos($body, '<h1>Dein Warenkorb</h1>') - $sliderStart);
        // Rabatt-Abzeichen links oben am Bild von GARLIC, wie in den Produktlisten
        $this->assertMatchesRegularExpression('/<div class="image-badges"><span class="image-badge discount-badge"[^>]*>−20 %<\/span><\/div>/u', $slider);
        $this->assertSame(1, substr_count($slider, 'image-badges'));
        // "Beliebt" und "Neu" bleiben im Warenkorb-Slider aus, obwohl beide Produkte beliebt und neu sind
        $this->assertStringNotContainsString('image-badge-popular', $slider);
        $this->assertStringNotContainsString('image-badge-new', $slider);
    }

    public function testSliderIsHiddenBelowMinimumSuggestions(): void
    {
        $this->changeConfiguration(Service::SETTING_ENABLED, 1);
        $this->changeConfiguration(Service::SETTING_MIN_SUGGESTIONS, 4);
        $this->prepareData();
        $this->loginAsCustomer();
        $this->addProductToCart(self::CHARD, 1);

        // nur GARLIC und TROUT übrig: weniger als die eingestellte Mindestanzahl
        $this->get($this->Slug->getCartDetail());

        $this->assertResponseOk();
        $this->assertResponseNotContains('cart-recommendations');
    }

}
