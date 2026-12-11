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
 * Aktion mit Rabatt in Prozent: Warenkorb, Bestellung, Bestellpositionen nachträglich ändern,
 * Admin (einzeln / markierte Produkte), Shop-Seite "Im Angebot" (/aktionen) und REST-API.
 */

use App\Model\Entity\Customer;
use App\Model\Entity\OrderDetail;
use App\Model\Table\CustomerPermissionsTable as P;
use App\Test\Fixture\ProductsFixture;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use App\Test\TestCase\Traits\LoginTrait;
use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\I18n\Date;
use Cake\TestSuite\EmailTrait;

class ProductDiscountTest extends AppCakeTestCase
{

    use AppIntegrationTestTrait;
    use EmailTrait;
    use LoginTrait;

    private const MILK_PRODUCT_ID = 60;
    private const BEEF_PRODUCT_ID = 348;

    private function setDiscount(int $productId, ?float $percent, ?Date $from = null, ?Date $to = null): void
    {
        $this->getTableLocator()->get('Products')->changeDiscount([$productId], $percent, $from, $to);
        Cache::clearAll();
    }

    /**
     * @return array<int, OrderDetail>
     */
    private function orderAndGetOrderDetails(): array
    {
        $this->finishCart();
        $cartId = Configure::read('app.htmlHelper')->getCartIdFromCartFinishedUrl($this->_response->getHeaderLine('Location'));
        $orderDetails = $this->getTableLocator()->get('OrderDetails')->find('all',
            conditions: [
                'OrderDetails.id_cart_product IN' => $this->getTableLocator()->get('CartProducts')->find()->select(['id_cart_product'])->where(['id_cart' => $cartId]),
            ],
            contain: [
                'OrderDetailUnits',
                'OrderDetailDiscounts',
            ],
        )->toArray();
        $result = [];
        foreach ($orderDetails as $orderDetail) {
            $result[(int) $orderDetail->product_id] = $orderDetail;
        }
        return $result;
    }

    private function getOrderDetail(int $orderDetailId): OrderDetail
    {
        return $this->getTableLocator()->get('OrderDetails')->get($orderDetailId, contain: ['OrderDetailUnits', 'OrderDetailDiscounts']);
    }

    private function assertOrderDetailPrices(OrderDetail $orderDetail, float $totalIncl, float $totalExcl, float $taxUnit, float $taxTotal, float $deposit): void
    {
        $this->assertEqualsWithDelta($totalIncl, (float) $orderDetail->total_price_tax_incl, 0.000001, 'total_price_tax_incl');
        $this->assertEqualsWithDelta($totalExcl, (float) $orderDetail->total_price_tax_excl, 0.000001, 'total_price_tax_excl');
        $this->assertEqualsWithDelta($taxUnit, (float) $orderDetail->tax_unit_amount, 0.000001, 'tax_unit_amount');
        $this->assertEqualsWithDelta($taxTotal, (float) $orderDetail->tax_total_amount, 0.000001, 'tax_total_amount');
        $this->assertEqualsWithDelta($deposit, (float) $orderDetail->deposit, 0.000001, 'deposit');
    }

    public function testOrderStoresDiscountedPriceAndOriginalPrice(): void
    {
        $this->setDiscount(ProductsFixture::ID_ARTICHOKE, 10);
        $this->setDiscount(self::MILK_PRODUCT_ID, 10); // gilt für alle Varianten
        $this->loginAsSuperadmin();
        $this->addProductToCart(ProductsFixture::ID_ARTICHOKE, 2);
        $this->addProductToCart(ProductsFixture::ID_MILK_0_5L, 3);

        // Warenkorb rechnet mit dem Aktionspreis
        $this->get($this->Slug->getCartDetail());
        $this->assertResponseOk();
        // Warenkorb-Daten für cart.js: Artischocke 2 x 1,64 €, Milch 3 x 0,56 €
        $this->assertResponseContains('\"price\":3.28,');
        $this->assertResponseContains('\"discountPercent\":10,\"originalPrice\":3.64,');
        $this->assertResponseContains('\"price\":1.68');

        $orderDetails = $this->orderAndGetOrderDetails();

        // Artischocke: 1,82 € -> 1,64 € je Stück, Pfand 0,50 € je Stück bleibt
        $artichoke = $orderDetails[ProductsFixture::ID_ARTICHOKE];
        $this->assertOrderDetailPrices($artichoke, 3.28, 2.98, 0.15, 0.30, 1.0);
        $this->assertNotNull($artichoke->order_detail_discount);
        $this->assertEqualsWithDelta(10, (float) $artichoke->order_detail_discount->discount_percent, 0.000001);
        $this->assertEqualsWithDelta(1.82, (float) $artichoke->order_detail_discount->original_unit_price_tax_incl, 0.000001);
        $this->assertEqualsWithDelta(3.64, (float) $artichoke->order_detail_discount->original_total_price_tax_incl, 0.000001);
        $this->assertEqualsWithDelta(3.30, (float) $artichoke->order_detail_discount->original_total_price_tax_excl, 0.000001);
        $this->assertNull($artichoke->order_detail_discount->original_price_incl_per_unit);

        // Milch 0,5 l (Variante): 0,62 € -> 0,56 € je Stück, 13 %
        $milk = $orderDetails[self::MILK_PRODUCT_ID];
        $this->assertOrderDetailPrices($milk, 1.68, 1.50, 0.06, 0.18, 1.5);
        $this->assertEqualsWithDelta(0.62, (float) $milk->order_detail_discount->original_unit_price_tax_incl, 0.000001);
        $this->assertEqualsWithDelta(1.86, (float) $milk->order_detail_discount->original_total_price_tax_incl, 0.000001);

        $this->assertMailContainsHtmlAt(0, "3,28\u{a0}€");
    }

    public function testOrderWithPricePerUnitProducts(): void
    {
        $this->setDiscount(self::BEEF_PRODUCT_ID, 10);
        $this->setDiscount(ProductsFixture::ID_TROUT, 20);
        $this->loginAsSuperadmin();
        $this->addProductToCart(ProductsFixture::ID_TROUT, 2);
        $this->addProductToCart(ProductsFixture::ID_BEEF_0_5KG, 3);
        $orderDetails = $this->orderAndGetOrderDetails();

        // Rindfleisch 0,5 kg: Grundpreis 20 €/kg -> 18 €/kg, 3 Stück = 27 €
        $beef = $orderDetails[self::BEEF_PRODUCT_ID];
        $this->assertOrderDetailPrices($beef, 27, 24.54, 0.82, 2.46, 0);
        $this->assertEqualsWithDelta(18, (float) $beef->order_detail_unit->price_incl_per_unit, 0.000001);
        $this->assertEqualsWithDelta(20, (float) $beef->order_detail_discount->original_price_incl_per_unit, 0.000001);
        $this->assertEqualsWithDelta(30, (float) $beef->order_detail_discount->original_total_price_tax_incl, 0.000001);
        $this->assertEqualsWithDelta(27.27, (float) $beef->order_detail_discount->original_total_price_tax_excl, 0.000001);

        // Forelle: 1,50 € / 100 g -> 1,20 € / 100 g, 2 x 350 g = 8,40 €
        $trout = $orderDetails[ProductsFixture::ID_TROUT];
        $this->assertEqualsWithDelta(8.4, (float) $trout->total_price_tax_incl, 0.000001);
        $this->assertEqualsWithDelta(1.2, (float) $trout->order_detail_unit->price_incl_per_unit, 0.000001);
        $this->assertEqualsWithDelta(1.5, (float) $trout->order_detail_discount->original_price_incl_per_unit, 0.000001);
        $this->assertEqualsWithDelta(10.5, (float) $trout->order_detail_discount->original_total_price_tax_incl, 0.000001);
    }

    public function testPeriodBoundaries(): void
    {
        $today = Date::now();
        $this->setDiscount(ProductsFixture::ID_ARTICHOKE, 10, $today, $today); // nur heute: gilt
        $this->setDiscount(self::MILK_PRODUCT_ID, 10, null, $today->subDays(1)); // gestern abgelaufen
        $this->setDiscount(self::BEEF_PRODUCT_ID, 10, $today->addDays(1), null); // beginnt morgen
        $this->loginAsSuperadmin();
        $this->addProductToCart(ProductsFixture::ID_ARTICHOKE, 2);
        $this->addProductToCart(ProductsFixture::ID_MILK_0_5L, 3);
        $this->addProductToCart(ProductsFixture::ID_BEEF_0_5KG, 3);
        $orderDetails = $this->orderAndGetOrderDetails();

        $this->assertEqualsWithDelta(3.28, (float) $orderDetails[ProductsFixture::ID_ARTICHOKE]->total_price_tax_incl, 0.000001);
        $this->assertNotNull($orderDetails[ProductsFixture::ID_ARTICHOKE]->order_detail_discount);
        $this->assertEqualsWithDelta(1.86, (float) $orderDetails[self::MILK_PRODUCT_ID]->total_price_tax_incl, 0.000001);
        $this->assertNull($orderDetails[self::MILK_PRODUCT_ID]->order_detail_discount);
        $this->assertEqualsWithDelta(30, (float) $orderDetails[self::BEEF_PRODUCT_ID]->total_price_tax_incl, 0.000001);
        $this->assertNull($orderDetails[self::BEEF_PRODUCT_ID]->order_detail_discount);
    }

    public function testDiscountEndedWhileProductIsInCartUsesPriceAtOrderTime(): void
    {
        $this->setDiscount(ProductsFixture::ID_ARTICHOKE, 10);
        $this->loginAsSuperadmin();
        $this->addProductToCart(ProductsFixture::ID_ARTICHOKE, 2);
        $this->setDiscount(ProductsFixture::ID_ARTICHOKE, null);
        $orderDetails = $this->orderAndGetOrderDetails();
        $this->assertOrderDetailPrices($orderDetails[ProductsFixture::ID_ARTICHOKE], 3.64, 3.30, 0.17, 0.34, 1.0);
        $this->assertNull($orderDetails[ProductsFixture::ID_ARTICHOKE]->order_detail_discount);
    }

    public function testNoDiscountForZeroPriceCustomer(): void
    {
        $this->setDiscount(ProductsFixture::ID_ARTICHOKE, 10);
        $this->changeCustomer(Configure::read('test.superadminId'), 'shopping_price', Customer::ZERO_PRICE);
        $this->loginAsSuperadmin();
        $this->addProductToCart(ProductsFixture::ID_ARTICHOKE, 2);
        $orderDetails = $this->orderAndGetOrderDetails();
        $this->assertEqualsWithDelta(0, (float) $orderDetails[ProductsFixture::ID_ARTICHOKE]->total_price_tax_incl, 0.000001);
        $this->assertNull($orderDetails[ProductsFixture::ID_ARTICHOKE]->order_detail_discount);
    }

    public function testEditOrderDetailAmountKeepsOriginalPriceInSync(): void
    {
        $this->setDiscount(ProductsFixture::ID_ARTICHOKE, 10);
        $this->loginAsSuperadmin();
        $this->addProductToCart(ProductsFixture::ID_ARTICHOKE, 2);
        $orderDetailId = $this->orderAndGetOrderDetails()[ProductsFixture::ID_ARTICHOKE]->id_order_detail;

        $this->ajaxPost('/admin/order-details/editProductAmount/', [
            'orderDetailId' => $orderDetailId,
            'productAmount' => 1,
            'editAmountReason' => '',
        ]);
        $orderDetail = $this->getOrderDetail($orderDetailId);
        $this->assertEqualsWithDelta(1.64, (float) $orderDetail->total_price_tax_incl, 0.000001);
        $this->assertEqualsWithDelta(1.82, (float) $orderDetail->order_detail_discount->original_total_price_tax_incl, 0.000001);
        $this->assertEqualsWithDelta(1.65, (float) $orderDetail->order_detail_discount->original_total_price_tax_excl, 0.000001);
    }

    public function testEditOrderDetailQuantityKeepsOriginalPriceInSync(): void
    {
        $this->setDiscount(self::BEEF_PRODUCT_ID, 10);
        $this->loginAsSuperadmin();
        $this->addProductToCart(ProductsFixture::ID_BEEF_0_5KG, 3);
        $orderDetailId = $this->orderAndGetOrderDetails()[self::BEEF_PRODUCT_ID]->id_order_detail;

        $this->ajaxPost('/admin/order-details/editProductQuantity/', [
            'orderDetailId' => $orderDetailId,
            'productQuantity' => 2,
        ]);
        $this->runAndAssertQueue();
        $orderDetail = $this->getOrderDetail($orderDetailId);
        $this->assertEqualsWithDelta(36, (float) $orderDetail->total_price_tax_incl, 0.000001);
        $this->assertEqualsWithDelta(40, (float) $orderDetail->order_detail_discount->original_total_price_tax_incl, 0.000001);
    }

    public function testEditOrderDetailPriceManuallyRemovesDiscount(): void
    {
        $this->setDiscount(ProductsFixture::ID_ARTICHOKE, 10);
        $this->loginAsSuperadmin();
        $this->addProductToCart(ProductsFixture::ID_ARTICHOKE, 2);
        $orderDetailId = $this->orderAndGetOrderDetails()[ProductsFixture::ID_ARTICHOKE]->id_order_detail;

        $this->post('/admin/order-details/editProductPrice/', [
            'orderDetailId' => $orderDetailId,
            'productPrice' => '3,00',
            'editPriceReason' => '',
            'sendEmailToCustomer' => false,
        ]);
        $orderDetail = $this->getOrderDetail($orderDetailId);
        $this->assertEqualsWithDelta(3.0, (float) $orderDetail->total_price_tax_incl, 0.000001);
        $this->assertNull($orderDetail->order_detail_discount);
    }

    public function testChangeSellingPriceForOpenOrderDetailsKeepsDiscount(): void
    {
        $this->setDiscount(ProductsFixture::ID_ARTICHOKE, 10);
        $this->loginAsSuperadmin();
        $this->addProductToCart(ProductsFixture::ID_ARTICHOKE, 2);
        $orderDetailId = $this->orderAndGetOrderDetails()[ProductsFixture::ID_ARTICHOKE]->id_order_detail;

        $this->changeProductPrice(ProductsFixture::ID_ARTICHOKE, '2,00', changeOpenOrderDetails: true);
        $this->runAndAssertQueue();
        $orderDetail = $this->getOrderDetail($orderDetailId);
        $this->assertEqualsWithDelta(3.6, (float) $orderDetail->total_price_tax_incl, 0.000001);
        $this->assertEqualsWithDelta(2.0, (float) $orderDetail->order_detail_discount->original_unit_price_tax_incl, 0.000001);
        $this->assertEqualsWithDelta(4.0, (float) $orderDetail->order_detail_discount->original_total_price_tax_incl, 0.000001);
    }

    public function testEditDiscountForSelectedProducts(): void
    {
        $this->loginAsAdmin();
        $this->ajaxPost('/admin/products/editDiscount/', [
            'productIds' => [ProductsFixture::ID_ARTICHOKE, ProductsFixture::ID_TROUT],
            'discountPercent' => '12,5',
            'discountFrom' => '2026-12-10',
            'discountTo' => '24.12.2026',
        ]);
        $this->assertJsonOk();

        $productsTable = $this->getTableLocator()->get('Products');
        foreach ([ProductsFixture::ID_ARTICHOKE, ProductsFixture::ID_TROUT] as $productId) {
            $product = $productsTable->get($productId);
            $this->assertEqualsWithDelta(12.5, (float) $product->discount_percent, 0.000001);
            $this->assertSame('2026-12-10', $product->discount_from->format('Y-m-d'));
            $this->assertSame('2026-12-24', $product->discount_to->format('Y-m-d'));
        }

        $actionLog = $this->getTableLocator()->get('ActionLogs')->find()->where(['type' => 'product_discount_changed'])->orderBy(['id' => 'DESC'])->first();
        $this->assertNotNull($actionLog);
        $this->assertStringContainsString('−12,5 %', $actionLog->text);
        $this->assertStringContainsString('2 Produkte', $actionLog->text);
        $this->assertStringContainsString('Artischocke', $actionLog->text);

        // beenden
        $this->ajaxPost('/admin/products/editDiscount/', [
            'productIds' => [ProductsFixture::ID_TROUT],
            'end' => 1,
        ]);
        $this->assertJsonOk();
        $trout = $productsTable->get(ProductsFixture::ID_TROUT);
        $this->assertNull($trout->discount_percent);
        $this->assertNull($trout->discount_from);
        $this->assertNull($trout->discount_to);
        $this->assertEqualsWithDelta(12.5, (float) $productsTable->get(ProductsFixture::ID_ARTICHOKE)->discount_percent, 0.000001);
        $actionLog = $this->getTableLocator()->get('ActionLogs')->find()->where(['type' => 'product_discount_ended'])->first();
        $this->assertNotNull($actionLog);
        $this->assertSame(ProductsFixture::ID_TROUT, (int) $actionLog->object_id);
    }

    public function testEditDiscountValidation(): void
    {
        $this->loginAsSuperadmin();
        foreach ([
            ['discountPercent' => '0', 'discountFrom' => '', 'discountTo' => ''],
            ['discountPercent' => '100', 'discountFrom' => '', 'discountTo' => ''],
            ['discountPercent' => 'abc', 'discountFrom' => '', 'discountTo' => ''],
            ['discountPercent' => '10', 'discountFrom' => '2026-12-20', 'discountTo' => '2026-12-10'],
            ['discountPercent' => '10', 'discountFrom' => '31.02.2026', 'discountTo' => ''],
        ] as $data) {
            $this->ajaxPost('/admin/products/editDiscount/', ['productIds' => [ProductsFixture::ID_ARTICHOKE]] + $data);
            $this->assertJsonError();
        }
        $this->ajaxPost('/admin/products/editDiscount/', ['productIds' => [999999], 'discountPercent' => '10']);
        $this->assertJsonError();
        $this->assertNull($this->getTableLocator()->get('Products')->get(ProductsFixture::ID_ARTICHOKE)->discount_percent);
    }

    public function testEditDiscountNotAllowedForManufacturer(): void
    {
        $this->loginAsVegetableManufacturer();
        $this->ajaxPost('/admin/products/editDiscount/', [
            'productIds' => [ProductsFixture::ID_ARTICHOKE],
            'discountPercent' => '10',
        ]);
        $this->assertAccessDeniedFlashMessage();
        $this->assertNull($this->getTableLocator()->get('Products')->get(ProductsFixture::ID_ARTICHOKE)->discount_percent);
    }

    public function testAdminProductListShowsDiscountColumn(): void
    {
        $this->setDiscount(ProductsFixture::ID_ARTICHOKE, 10);
        $this->loginAsSuperadmin();
        $this->get('/admin/products/index?manufacturerId=all');
        $this->assertResponseOk();
        $this->assertResponseContains('product-discount-edit-button');
        $this->assertResponseContains('editDiscountForSelectedProducts');
        $this->assertResponseContains('−10 %');
    }

    public function testDiscountedProductsPageAndMenuItem(): void
    {
        $this->loginAsCustomer();
        $this->get('/');
        $this->assertResponseNotContains('href="/aktionen"');
        $this->get('/aktionen');
        $this->assertResponseOk();
        $this->assertResponseNotContains('id="pw-' . ProductsFixture::ID_ARTICHOKE . '"');

        $this->setDiscount(ProductsFixture::ID_ARTICHOKE, 10);
        $this->setDiscount(self::MILK_PRODUCT_ID, 10, Date::now()->addDays(1)); // geplant: nicht anzeigen

        $this->get('/');
        $this->assertResponseContains('href="/aktionen"');
        $this->get('/aktionen');
        $this->assertResponseOk();
        $this->assertResponseContains('Im Angebot');
        $this->assertResponseContains('id="pw-' . ProductsFixture::ID_ARTICHOKE . '"');
        $this->assertResponseNotContains('id="pw-' . self::MILK_PRODUCT_ID . '"');
        $this->assertResponseContains('discount-badge');
        $this->assertResponseContains('−10 %');
        $this->assertResponseContains('price-before-discount');
        $this->assertResponseContains("1,82\u{a0}€");
        $this->assertResponseContains("1,64\u{a0}€");
    }

    public function testDiscountShownForVariantsAndPricePerUnit(): void
    {
        $this->setDiscount(self::BEEF_PRODUCT_ID, 10);
        $this->setDiscount(self::MILK_PRODUCT_ID, 10);
        $this->loginAsCustomer();
        $this->cookie('fcsProductView', 'liste');
        $this->get('/aktionen');
        $this->assertResponseOk();
        $this->assertResponseContains('Rindfleisch');
        $this->assertResponseContains('Milch');
        $this->assertResponseContains('price-before-discount-per-unit');
        $this->assertResponseContains("20,00\u{a0}€ / kg</del>");
        $this->assertResponseContains("0,56\u{a0}€");
        $this->assertResponseContains("0,62\u{a0}€");
    }

    /**
     * @return array<string, mixed>
     */
    private function api(string $url, string $token): array
    {
        $this->_request = [];
        $this->configRequest(['headers' => ['Authorization' => 'Bearer ' . $token]]);
        $this->get($url);
        return (array) json_decode((string) $this->_response->getBody(), true);
    }

    private function getApiToken(): string
    {
        $customerId = Configure::read('test.customerId');
        $this->getTableLocator()->get('CustomerPermissions')->setForCustomer($customerId, [P::API_PRODUCTS_READ, P::API_ORDERS_READ], null);
        return $this->getTableLocator()->get('ApiTokens')->generate($customerId, 'test', null);
    }

    public function testApiProducts(): void
    {
        $this->setDiscount(ProductsFixture::ID_ARTICHOKE, 10, null, new Date('2099-12-31'));
        $this->setDiscount(self::MILK_PRODUCT_ID, 15);
        $this->setDiscount(ProductsFixture::ID_TROUT, 20, null, Date::now()->subDays(1));
        $token = $this->getApiToken();

        $product = $this->api('/api/v1/products/' . ProductsFixture::ID_ARTICHOKE, $token);
        $this->assertResponseOk();
        $this->assertSame(10.0, (float) $product['discount']['percent']);
        $this->assertNull($product['discount']['from']);
        $this->assertSame('2099-12-31', $product['discount']['to']);
        $this->assertSame('active', $product['discount']['status']);
        $this->assertTrue($product['discount']['active']);
        $this->assertEqualsWithDelta(1.64, $product['discounted_gross_price'], 0.000001);

        $milk = $this->api('/api/v1/products/' . self::MILK_PRODUCT_ID, $token);
        foreach ($milk['attributes'] as $attribute) {
            $this->assertArrayHasKey('discounted_gross_price', $attribute);
            $this->assertNotNull($attribute['discounted_gross_price']);
        }

        $trout = $this->api('/api/v1/products/' . ProductsFixture::ID_TROUT, $token);
        $this->assertSame('expired', $trout['discount']['status']);
        $this->assertFalse($trout['discount']['active']);
        $this->assertNull($trout['discounted_gross_price']);

        $list = $this->api('/api/v1/products?discount_active=1', $token);
        $this->assertResponseOk();
        $ids = array_values(array_unique(array_column($list['products'], 'id')));
        sort($ids);
        $this->assertSame([self::MILK_PRODUCT_ID, ProductsFixture::ID_ARTICHOKE], $ids);
    }

    public function testApiOrders(): void
    {
        $this->setDiscount(ProductsFixture::ID_ARTICHOKE, 10);
        $this->loginAsSuperadmin();
        $this->addProductToCart(ProductsFixture::ID_ARTICHOKE, 2);
        $this->addProductToCart(ProductsFixture::ID_MILK_0_5L, 1);
        $orderDetails = $this->orderAndGetOrderDetails();
        $this->logout();
        $day = $orderDetails[ProductsFixture::ID_ARTICHOKE]->pickup_day->format('Y-m-d');

        $token = $this->getApiToken();
        $result = $this->api('/api/v1/orders?pickup_day_from=' . $day . '&pickup_day_to=' . $day, $token);
        $this->assertResponseOk();
        $rows = [];
        foreach ($result['orders'] as $row) {
            $rows[$row['id']] = $row;
        }
        $row = $rows[$orderDetails[ProductsFixture::ID_ARTICHOKE]->id_order_detail];
        $this->assertSame(10.0, (float) $row['discount_percent']);
        $this->assertEqualsWithDelta(1.82, $row['original_unit_price_tax_incl'], 0.000001);
        $this->assertEqualsWithDelta(3.64, $row['original_total_price_tax_incl'], 0.000001);
        $this->assertEqualsWithDelta(3.30, $row['original_total_price_tax_excl'], 0.000001);
        $this->assertEqualsWithDelta(0.36, $row['discount_amount_tax_incl'], 0.000001);
        $this->assertEqualsWithDelta(3.28, $row['total_price_tax_incl'], 0.000001);

        $row = $rows[$orderDetails[self::MILK_PRODUCT_ID]->id_order_detail];
        $this->assertNull($row['discount_percent']);
        $this->assertNull($row['original_total_price_tax_incl']);
    }

}
