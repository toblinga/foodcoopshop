<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Model\Entity\OrderDetail;
use App\Services\ProductRecommendation\ProductRecommendationService as Service;
use App\Test\Fixture\ProductsFixture;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use App\Test\TestCase\Traits\LoginTrait;
use Cake\I18n\DateTime;

/**
 * Block "Das könnte dir auch schmecken" auf der Produktdetailseite: Sichtbarkeit, Gast gegen eingeloggt, Warenkorb.
 * Eingeloggt ist das Demo-Mitglied (Konto 87).
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class ProductRecommendationDetailTest extends AppCakeTestCase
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
     * 88, 89, 90 haben MILK zusammen mit CHARD und GARLIC bestellt (je 3 Kund:innen),
     * Konto 87 hat TROUT zweimal in verschiedenen Abholungen bestellt.
     */
    private function prepareData(): void
    {
        foreach ([88, 89, 90] as $customerId) {
            $this->addOrderDetail($customerId, self::MILK, '2026-12-18', DateTime::now()->subDays(2));
            $this->addOrderDetail($customerId, self::CHARD, '2026-12-18', DateTime::now()->subDays(2));
            $this->addOrderDetail($customerId, self::GARLIC, '2026-12-18', DateTime::now()->subDays(2));
        }
        $this->addOrderDetail(87, self::TROUT, '2025-03-03', DateTime::now()->subYears(1));
        $this->addOrderDetail(87, self::TROUT, '2025-03-10', DateTime::now()->subYears(1));
        $this->runRebuild();
    }

    private function runRebuild(): void
    {
        (new Service())->rebuild();
    }

    private function getMilkDetailUrl(): string
    {
        return $this->getProductUrl(self::MILK);
    }

    private function getCardLink(int $productId): string
    {
        return '<a class="product-slider-name" href="' . $this->getProductUrl($productId) . '"';
    }

    private function getProductUrl(int $productId): string
    {
        $name = $this->getTableLocator()->get('Products')->get($productId)->name;
        return $this->Slug->getProductDetail($productId, $name);
    }

    public function testBlockIsHiddenWhenSwitchedOff(): void
    {
        $this->prepareData();
        $this->loginAsCustomer();

        $this->get($this->getMilkDetailUrl());

        $this->assertResponseOk();
        $this->assertResponseNotContains('product-recommendations');
    }

    public function testBlockShowsSuggestionsForLoggedInCustomer(): void
    {
        $this->changeConfiguration(Service::SETTING_ENABLED, 1);
        $this->prepareData();
        $this->loginAsCustomer();

        $this->get($this->getMilkDetailUrl());

        $this->assertResponseOk();
        $this->assertResponseContains('product-recommendations');
        $this->assertResponseContains('Das könnte dir auch schmecken');
        $this->assertResponseContains($this->getCardLink(self::CHARD));
        $this->assertResponseContains($this->getCardLink(self::TROUT));
        // Begründungen werden nicht mehr angezeigt
        $this->assertResponseNotContains('Oft zusammen gekauft');
        $this->assertResponseNotContains('Oft bei dir');
        $this->assertResponseNotContains('Dazu passt');
        // Karte mit Preis und In-den-Warenkorb
        $this->assertResponseContains('class="btn btn-slider-cart"');
        $this->assertResponseContains('class="product-slider-price"');
        // das aktuelle Produkt erscheint nie im Block
        $this->assertResponseNotContains($this->getCardLink(self::MILK));
    }

    public function testGuestSeesNoPersonalSuggestion(): void
    {
        $this->changeConfiguration(Service::SETTING_ENABLED, 1);
        $this->changeConfiguration('FCS_SHOW_PRODUCTS_FOR_GUESTS', 1);
        $this->prepareData();

        $this->get($this->getMilkDetailUrl());

        $this->assertResponseOk();
        $this->assertResponseContains('product-recommendations');
        $this->assertResponseContains($this->getCardLink(self::CHARD));
        $this->assertResponseNotContains($this->getCardLink(self::TROUT));
        // Gäste können nicht direkt in den Warenkorb legen, der Knopf führt zur Produktseite
        $this->assertResponseContains('btn-slider-cart-link');
    }

    public function testBlockIsHiddenWithLessThanTwoSuggestions(): void
    {
        $this->changeConfiguration(Service::SETTING_ENABLED, 1);
        $this->loginAsCustomer();
        foreach ([88, 89, 90] as $customerId) {
            $this->addOrderDetail($customerId, self::MILK, '2026-12-18', DateTime::now()->subDays(2));
            $this->addOrderDetail($customerId, self::CHARD, '2026-12-18', DateTime::now()->subDays(2));
        }
        $this->runRebuild();

        // nur CHARD als Vorschlag: Block wird ausgeblendet
        $this->get($this->getMilkDetailUrl());

        $this->assertResponseOk();
        $this->assertResponseNotContains('product-recommendations');
    }

    public function testProductsInCartAreNotSuggested(): void
    {
        $this->changeConfiguration(Service::SETTING_ENABLED, 1);
        $this->prepareData();
        $this->loginAsCustomer();
        $this->addProductToCart(self::CHARD, 1);

        $this->get($this->getMilkDetailUrl());

        $this->assertResponseOk();
        $this->assertResponseNotContains($this->getCardLink(self::CHARD));
        $this->assertResponseContains($this->getCardLink(self::GARLIC));
    }

}
