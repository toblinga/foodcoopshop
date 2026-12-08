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
 * Früherer Bestellschluss: the three modes of the manufacturer setting, the exact limits (order deadline and start
 * of the next order round), pickup day exceptions, delivery breaks, individual date, stock products, cart,
 * instant order, REST API and permissions.
 *
 * Test configuration: pickup day Friday, order lists on Wednesday (regular order deadline Tuesday 23:59).
 * The test product "Frankfurter" (meat manufacturer, id 4) gets its order list on Tuesday, so its own order deadline
 * is Monday 23:59. Window: Tuesday 00:00 until Wednesday 00:00 (start of the next order round).
 * Week used: Mon 07.12.2026, Tue 08.12., Wed 09.12., pickup Fri 11.12. / 18.12.
 */

use App\Model\Entity\Product;
use App\Model\Table\CustomerPermissionsTable as P;
use App\Services\EarlyOrderDeadlineService;
use App\Services\PickupDayExceptionService;
use App\Test\Fixture\ProductsFixture;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use App\Test\TestCase\Traits\LoginTrait;
use App\View\Helper\MyTimeHelper;
use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\I18n\DateTime;

class EarlyOrderDeadlineTest extends AppCakeTestCase
{

    use AppIntegrationTestTrait;
    use LoginTrait;

    private const int MEAT_MANUFACTURER_ID = 4;

    // own order deadline Monday 07.12.2026 23:59:59
    private const string BEFORE_DEADLINE = '2026-12-07 23:59:59';
    private const string DEADLINE_OVER = '2026-12-08 00:00:00';
    private const string LAST_SECOND_OF_WINDOW = '2026-12-08 23:59:59';
    private const string NEXT_ROUND = '2026-12-09 00:00:00';

    public function setUp(): void
    {
        parent::setUp();
        $this->getTableLocator()->get('Products')->updateAll(
            ['delivery_rhythm_send_order_list_weekday' => MyTimeHelper::TUESDAY],
            ['id_product' => ProductsFixture::ID_FRANKFURTERS],
        );
        Cache::clearAll();
    }

    public function tearDown(): void
    {
        DateTime::setTestNow(null);
        parent::tearDown();
    }

    private function setNow(string $dateTime): void
    {
        DateTime::setTestNow(new DateTime($dateTime));
    }

    private function setMode(string $mode, int $manufacturerId = self::MEAT_MANUFACTURER_ID): void
    {
        $this->changeManufacturer($manufacturerId, 'early_order_deadline_mode', $mode);
        Cache::clearAll();
    }

    private function getFrankfurters(): Product
    {
        return $this->getTableLocator()->get('Products')->get(ProductsFixture::ID_FRANKFURTERS, contain: ['Manufacturers']);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function newProduct(array $data = []): Product
    {
        return $this->getTableLocator()->get('Products')->newEntity(array_merge([
            'id_manufacturer' => self::MEAT_MANUFACTURER_ID,
            'name' => 'Rindsschnitzel',
            'delivery_rhythm_type' => 'week',
            'delivery_rhythm_count' => '1',
            'delivery_rhythm_send_order_list_weekday' => MyTimeHelper::TUESDAY,
            'is_stock_product' => '0',
            'manufacturer' => [
                'stock_management_enabled' => '0',
                'no_delivery_days' => '',
                'early_order_deadline_mode' => EarlyOrderDeadlineService::MODE_NOT_ORDERABLE,
            ],
        ], $data));
    }

    private function getFrankfurtersDetailUrl(): string
    {
        return $this->Slug->getProductDetail(ProductsFixture::ID_FRANKFURTERS, 'Frankfurter');
    }

    private function searchFrankfurters(): void
    {
        $this->get($this->Slug->getProductSearch('Frankfurter'));
        $this->assertResponseOk();
    }

    // ---------------------------------------------------------------- service: limits

    public function testDeadlineOverExactlyBetweenOwnDeadlineAndNextRound(): void
    {
        $service = new EarlyOrderDeadlineService();
        $product = $this->newProduct();
        $this->assertFalse($service->isDeadlineOver($product, '2026-12-07'), 'Monday: still orderable for Friday 11.12.');
        $this->assertTrue($service->isDeadlineOver($product, '2026-12-08'), 'Tuesday: own deadline over, regular round still runs');
        $this->assertFalse($service->isDeadlineOver($product, '2026-12-09'), 'Wednesday: next order round');
        $this->assertSame('2026-12-09', $service->getOrderableAgainFrom($product, '2026-12-08'));

        // products with the regular order list weekday are never affected
        $regularProduct = $this->newProduct(['delivery_rhythm_send_order_list_weekday' => MyTimeHelper::WEDNESDAY]);
        foreach (['2026-12-07', '2026-12-08', '2026-12-09'] as $day) {
            $this->assertFalse($service->isDeadlineOver($regularProduct, $day));
        }
        // a later order list weekday (thursday) is not an earlier deadline
        $laterProduct = $this->newProduct(['delivery_rhythm_send_order_list_weekday' => MyTimeHelper::THURSDAY]);
        foreach (['2026-12-08', '2026-12-09', '2026-12-10'] as $day) {
            $this->assertFalse($service->isDeadlineOver($laterProduct, $day));
        }
    }

    public function testStateUsesTestTimeAtTheExactLimits(): void
    {
        $service = new EarlyOrderDeadlineService();
        $product = $this->newProduct();
        $this->setNow(self::BEFORE_DEADLINE);
        $this->assertTrue($service->getState($product)['orderable']);
        $this->setNow(self::DEADLINE_OVER);
        $this->assertSame([
            'mode' => EarlyOrderDeadlineService::MODE_NOT_ORDERABLE,
            'deadline_over' => true,
            'orderable' => false,
            'orderable_again_from' => '2026-12-09',
        ], $service->getState($product));
        $this->setNow(self::LAST_SECOND_OF_WINDOW);
        $this->assertFalse($service->getState($product)['orderable']);
        $this->setNow(self::NEXT_ROUND);
        $this->assertTrue($service->getState($product)['orderable']);
    }

    public function testModeNextPickupDayKeepsProductOrderable(): void
    {
        $product = $this->newProduct(['manufacturer' => ['early_order_deadline_mode' => EarlyOrderDeadlineService::MODE_NEXT_PICKUP_DAY]]);
        $state = (new EarlyOrderDeadlineService())->getState($product, '2026-12-08');
        $this->assertTrue($state['deadline_over']);
        $this->assertTrue($state['orderable']);
        $this->assertNull($state['orderable_again_from']);
    }

    public function testInfoText(): void
    {
        $this->assertSame('Bestellschluss vorbei – wieder bestellbar ab Mittwoch, 09.12.', EarlyOrderDeadlineService::getInfoText('2026-12-09'));
        $this->assertSame('Bestellschluss vorbei', EarlyOrderDeadlineService::getInfoText(null));
    }

    // ---------------------------------------------------------------- service: exceptions, delivery breaks, individual date, stock products

    public function testPickupDayExceptionWithEarlierDeadlineForAllProducts(): void
    {
        // christmas: pickup 25.12. moved to thursday 24.12., order deadline for everybody monday 21.12.
        $this->changeConfiguration(PickupDayExceptionService::CONFIGURATION_NAME, (string) json_encode([
            ['original_pickup_day' => '2026-12-25', 'pickup_day' => '2026-12-24', 'order_possible_until' => '2026-12-21'],
        ]));
        $service = new EarlyOrderDeadlineService();
        $product = $this->newProduct();
        $this->assertFalse($service->isDeadlineOver($product, '2026-12-21'));
        // tuesday: the exception closed the round for all products, so the product is not "late"
        $this->assertFalse($service->isDeadlineOver($product, '2026-12-22'));
    }

    public function testPickupDayExceptionKeepsEarlierDeadlineOfProduct(): void
    {
        // exception with deadline tuesday 22.12.: the product keeps its own deadline monday 21.12.
        $this->changeConfiguration(PickupDayExceptionService::CONFIGURATION_NAME, (string) json_encode([
            ['original_pickup_day' => '2026-12-25', 'pickup_day' => '2026-12-24', 'order_possible_until' => '2026-12-22'],
        ]));
        $service = new EarlyOrderDeadlineService();
        $product = $this->newProduct();
        $this->assertFalse($service->isDeadlineOver($product, '2026-12-21'));
        $this->assertTrue($service->isDeadlineOver($product, '2026-12-22'));
        $this->assertFalse($service->isDeadlineOver($product, '2026-12-23'));
        $this->assertSame('2026-12-23', $service->getOrderableAgainFrom($product, '2026-12-22'));
    }

    public function testOrderableAgainFromSkipsDeliveryBreakOfManufacturer(): void
    {
        // the next round (pickup 18.12.) is a delivery break of the manufacturer: orderable again for 25.12.
        $product = $this->newProduct(['manufacturer' => [
            'stock_management_enabled' => '0',
            'no_delivery_days' => '2026-12-18',
            'early_order_deadline_mode' => EarlyOrderDeadlineService::MODE_NOT_ORDERABLE,
        ]]);
        $this->assertSame('2026-12-16', (new EarlyOrderDeadlineService())->getOrderableAgainFrom($product, '2026-12-08'));
    }

    public function testOrderableAgainFromSkipsGlobalDeliveryBreak(): void
    {
        $this->changeConfiguration('FCS_NO_DELIVERY_DAYS_GLOBAL', '2026-12-18');
        $this->assertSame('2026-12-16', (new EarlyOrderDeadlineService())->getOrderableAgainFrom($this->newProduct(), '2026-12-08'));
    }

    public function testIndividualDateAndStockProductsAreNotAffected(): void
    {
        $service = new EarlyOrderDeadlineService();
        $individual = $this->newProduct([
            'delivery_rhythm_type' => 'individual',
            'delivery_rhythm_count' => '0',
            'delivery_rhythm_first_delivery_day' => '2026-12-18',
            'delivery_rhythm_order_possible_until' => '2026-12-07',
        ]);
        $this->assertFalse($service->isDeadlineOver($individual, '2026-12-08'));

        $stockProduct = $this->newProduct([
            'is_stock_product' => '1',
            'manufacturer' => ['stock_management_enabled' => '1', 'no_delivery_days' => '', 'early_order_deadline_mode' => EarlyOrderDeadlineService::MODE_HIDE],
        ]);
        $this->assertFalse($service->isDeadlineOver($stockProduct, '2026-12-08'));
    }

    public function testNotActiveWhenCustomersSelectThePickupDay(): void
    {
        $this->changeConfiguration('FCS_CUSTOMER_CAN_SELECT_PICKUP_DAY', 1);
        $this->assertFalse((new EarlyOrderDeadlineService())->isDeadlineOver($this->newProduct(), '2026-12-08'));
        $this->assertFalse(EarlyOrderDeadlineService::isActiveInCurrentContext());
    }

    // ---------------------------------------------------------------- catalog

    public function testModeHideRemovesProductFromCatalogAndDetailPage(): void
    {
        $this->setMode(EarlyOrderDeadlineService::MODE_HIDE);
        $this->loginAsCustomer();

        $this->setNow(self::BEFORE_DEADLINE);
        $this->searchFrankfurters();
        $this->assertResponseContains($this->getFrankfurtersDetailUrl());

        $this->setNow(self::DEADLINE_OVER);
        $this->searchFrankfurters();
        $this->assertResponseNotContains($this->getFrankfurtersDetailUrl());
        $this->get($this->Slug->getManufacturerDetail(self::MEAT_MANUFACTURER_ID, 'Demo Fleisch-Hersteller'));
        $this->assertResponseNotContains($this->getFrankfurtersDetailUrl());
        // other products of the manufacturer with the regular deadline stay visible
        $this->assertResponseContains($this->Slug->getProductDetail(ProductsFixture::ID_BRATWURST, 'Bratwürstel'));
        $this->get($this->Slug->getAllProducts());
        $this->assertResponseNotContains($this->getFrankfurtersDetailUrl());
        $this->get($this->getFrankfurtersDetailUrl());
        $this->assertResponseCode(404);

        // the catalog cache switches exactly with the start of the next order round
        $this->setNow(self::LAST_SECOND_OF_WINDOW);
        $this->searchFrankfurters();
        $this->assertResponseNotContains($this->getFrankfurtersDetailUrl());
        $this->setNow(self::NEXT_ROUND);
        $this->searchFrankfurters();
        $this->assertResponseContains($this->getFrankfurtersDetailUrl());
    }

    public function testModeNotOrderableShowsProductWithHint(): void
    {
        $this->setMode(EarlyOrderDeadlineService::MODE_NOT_ORDERABLE);
        $this->loginAsCustomer();
        $this->setNow(self::DEADLINE_OVER);
        $this->searchFrankfurters();
        $this->assertResponseContains($this->getFrankfurtersDetailUrl());
        $this->assertResponseContains('early-order-deadline-over');
        $this->assertResponseContains('Bestellschluss vorbei – wieder bestellbar ab Mittwoch, 09.12.');
        $this->assertResponseContains('btn-danger');

        $this->get($this->getFrankfurtersDetailUrl());
        $this->assertResponseOk();
        $this->assertResponseContains('Bestellschluss vorbei – wieder bestellbar ab Mittwoch, 09.12.');

        $this->setNow(self::NEXT_ROUND);
        $this->searchFrankfurters();
        $this->assertResponseNotContains('Bestellschluss vorbei');
    }

    public function testModeNextPickupDayShowsProductAsBefore(): void
    {
        $this->loginAsCustomer();
        $this->setNow(self::DEADLINE_OVER);
        $this->searchFrankfurters();
        $this->assertResponseContains($this->getFrankfurtersDetailUrl());
        $this->assertResponseNotContains('Bestellschluss vorbei');
        $this->addProductToCart(ProductsFixture::ID_FRANKFURTERS, 1);
        $this->assertJsonOk();
    }

    public function testInstantOrderHidesProduct(): void
    {
        $this->setMode(EarlyOrderDeadlineService::MODE_HIDE);
        $this->setNow(self::DEADLINE_OVER);
        $this->loginAsSuperadmin();
        $this->get($this->Slug->getOrderDetailsList() . '/initInstantOrder/' . Configure::read('test.customerId'));
        $this->loginAsSuperadminAddOrderCustomerToSession($_SESSION);
        $this->setNow(self::BEFORE_DEADLINE);
        $this->get($this->Slug->getProductSearch('Frankfurter'));
        $this->assertResponseOk();
        $this->assertResponseContains($this->getFrankfurtersDetailUrl());
        $this->setNow(self::DEADLINE_OVER);
        $this->get($this->Slug->getProductSearch('Frankfurter'));
        $this->assertResponseOk();
        $this->assertResponseNotContains($this->getFrankfurtersDetailUrl());
        $this->addProductToCart(ProductsFixture::ID_FRANKFURTERS, 1);
        $this->assertJsonError();
        $this->assertResponseContains('Bestellschluss');
    }

    // ---------------------------------------------------------------- cart

    public function testAddToCartAfterDeadlineIsRefused(): void
    {
        $this->setMode(EarlyOrderDeadlineService::MODE_NOT_ORDERABLE);
        $this->loginAsCustomer();
        $this->setNow(self::DEADLINE_OVER);
        $response = $this->addProductToCart(ProductsFixture::ID_FRANKFURTERS, 1);
        $this->assertJsonError();
        $this->assertSame('Der Bestellschluss für das Produkt <b>Frankfurter</b> ist vorbei. Es ist ab Mittwoch, 09.12. wieder bestellbar.', $response->msg);
    }

    public function testDeadlineIsReachedWhileProductIsInCart(): void
    {
        $this->setMode(EarlyOrderDeadlineService::MODE_HIDE);
        $this->loginAsCustomer();
        $this->setNow(self::BEFORE_DEADLINE);
        $this->addProductToCart(ProductsFixture::ID_FRANKFURTERS, 1);
        $this->assertJsonOk();
        $this->setNow(self::DEADLINE_OVER);
        $this->finishCart();
        // same handling as other products that cannot be ordered any more: error at the product in the cart
        $cartErrors = $this->viewVariable('cartErrors');
        $this->assertSame([
            'Der Bestellschluss für das Produkt <b>Frankfurter</b> ist vorbei. Es ist ab Mittwoch, 09.12. wieder bestellbar.'
                . ' Bitte lösche das Produkt aus deinem Warenkorb um die Bestellung abzuschließen.',
        ], $cartErrors[ProductsFixture::ID_FRANKFURTERS]);
        $this->assertSame(0, $this->getTableLocator()->get('OrderDetails')->find()
            ->where(['OrderDetails.product_id' => ProductsFixture::ID_FRANKFURTERS, 'OrderDetails.pickup_day' => '2026-12-18'])->count());
    }

    // ---------------------------------------------------------------- admin and permissions

    public function testManufacturerChangesOwnSetting(): void
    {
        $this->loginAsMeatManufacturer();
        $this->get($this->Slug->getManufacturerMyOptions());
        $this->assertResponseOk();
        $this->assertResponseContains('Produkte mit früherem Bestellschluss');
        $this->assertResponseContains('sichtbar, nicht bestellbar');

        $this->post($this->Slug->getManufacturerMyOptions(), [
            'Manufacturers' => ['early_order_deadline_mode' => EarlyOrderDeadlineService::MODE_HIDE],
            'referer' => '/',
        ]);
        $this->assertSame(EarlyOrderDeadlineService::MODE_HIDE, $this->getFrankfurters()->manufacturer->early_order_deadline_mode);

        // invalid value
        $this->post($this->Slug->getManufacturerMyOptions(), [
            'Manufacturers' => ['early_order_deadline_mode' => 'offline'],
            'referer' => '/',
        ]);
        $this->assertResponseContains('Bitte wähle einen gültigen Wert aus.');
        $this->assertSame(EarlyOrderDeadlineService::MODE_HIDE, $this->getFrankfurters()->manufacturer->early_order_deadline_mode);
    }

    public function testAdminChangesSettingOfManufacturer(): void
    {
        $this->loginAsAdmin();
        $this->post($this->Slug->getManufacturerEditOptions(self::MEAT_MANUFACTURER_ID), [
            'Manufacturers' => ['early_order_deadline_mode' => EarlyOrderDeadlineService::MODE_NOT_ORDERABLE],
            'referer' => '/',
        ]);
        $this->assertSame(EarlyOrderDeadlineService::MODE_NOT_ORDERABLE, $this->getFrankfurters()->manufacturer->early_order_deadline_mode);
    }

    public function testOtherManufacturerAndCustomerCannotChangeSetting(): void
    {
        $this->loginAsVegetableManufacturer();
        $this->post($this->Slug->getManufacturerEditOptions(self::MEAT_MANUFACTURER_ID), [
            'Manufacturers' => ['early_order_deadline_mode' => EarlyOrderDeadlineService::MODE_HIDE],
            'referer' => '/',
        ]);
        $this->assertSame(EarlyOrderDeadlineService::MODE_NEXT_PICKUP_DAY, $this->getFrankfurters()->manufacturer->early_order_deadline_mode);
        $this->loginAsCustomer();
        $this->post($this->Slug->getManufacturerEditOptions(self::MEAT_MANUFACTURER_ID), [
            'Manufacturers' => ['early_order_deadline_mode' => EarlyOrderDeadlineService::MODE_HIDE],
            'referer' => '/',
        ]);
        $this->assertSame(EarlyOrderDeadlineService::MODE_NEXT_PICKUP_DAY, $this->getFrankfurters()->manufacturer->early_order_deadline_mode);
    }

    // ---------------------------------------------------------------- REST API

    /**
     * @param list<string> $permissions
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function api(string $method, string $url, array $permissions, array $body = []): array
    {
        $userId = (int) Configure::read('test.superadminId');
        $this->getTableLocator()->get('CustomerPermissions')->setForCustomer($userId, $permissions, null);
        $token = $this->getTableLocator()->get('ApiTokens')->generate($userId, 'test', null);
        $this->_request = [];
        $this->configRequest(['headers' => ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json']]);
        if ($method == 'get') {
            $this->get($url);
        } else {
            $this->{$method}($url, (string) json_encode($body));
        }
        return (array) json_decode((string) $this->_response->getBody(), true);
    }

    public function testApiProductsContainOrderDeadlineState(): void
    {
        $this->setMode(EarlyOrderDeadlineService::MODE_NOT_ORDERABLE);
        $this->setNow(self::DEADLINE_OVER);
        $product = $this->api('get', '/api/v1/products/' . ProductsFixture::ID_FRANKFURTERS, [P::API_PRODUCTS_READ]);
        $this->assertResponseOk();
        $this->assertSame([
            'mode' => 'not_orderable',
            'deadline_over' => true,
            'orderable' => false,
            'orderable_again_from' => '2026-12-09',
        ], $product['early_order_deadline']);

        $list = $this->api('get', '/api/v1/products?manufacturer_id=' . self::MEAT_MANUFACTURER_ID, [P::API_PRODUCTS_READ]);
        $bratwurst = array_values(array_filter($list['products'], fn($p) => $p['id'] == ProductsFixture::ID_BRATWURST))[0];
        $this->assertFalse($bratwurst['early_order_deadline']['deadline_over']);
        $this->assertTrue($bratwurst['early_order_deadline']['orderable']);

        $this->setNow(self::NEXT_ROUND);
        $product = $this->api('get', '/api/v1/products/' . ProductsFixture::ID_FRANKFURTERS, [P::API_PRODUCTS_READ]);
        $this->assertTrue($product['early_order_deadline']['orderable']);
    }

    public function testApiReadsAndWritesManufacturerSetting(): void
    {
        $manufacturer = $this->api('get', '/api/v1/manufacturers/' . self::MEAT_MANUFACTURER_ID, [P::API_MANUFACTURERS_READ]);
        $this->assertSame('next_pickup_day', $manufacturer['early_order_deadline_mode']);
        $manufacturer = $this->api('patch', '/api/v1/manufacturers/' . self::MEAT_MANUFACTURER_ID, [P::API_MANUFACTURERS_WRITE], ['early_order_deadline_mode' => 'hide']);
        $this->assertResponseOk();
        $this->assertSame('hide', $manufacturer['early_order_deadline_mode']);
        $this->api('patch', '/api/v1/manufacturers/' . self::MEAT_MANUFACTURER_ID, [P::API_MANUFACTURERS_WRITE], ['early_order_deadline_mode' => 'offline']);
        $this->assertResponseCode(422);
        $this->assertSame('hide', $this->getFrankfurters()->manufacturer->early_order_deadline_mode);
    }

    public function testApiInstantOrderAfterDeadlineIsRefused(): void
    {
        $this->setMode(EarlyOrderDeadlineService::MODE_HIDE);
        $this->setNow(self::DEADLINE_OVER);
        $result = $this->api('post', '/api/v1/orders', [P::API_ORDERS_WRITE], [
            'customer_id' => Configure::read('test.customerId'),
            'pickup_day' => '2026-12-18',
            'items' => [['product_id' => ProductsFixture::ID_FRANKFURTERS, 'amount' => 1]],
        ]);
        $this->assertResponseCode(422);
        $this->assertStringContainsString('Bestellschluss', $result['error']['details']['items'][0]['message']);
        $this->assertSame(0, $this->getTableLocator()->get('OrderDetails')->find()
            ->where(['OrderDetails.product_id' => ProductsFixture::ID_FRANKFURTERS])->count());

        // with the default mode the API order works as before
        $this->setMode(EarlyOrderDeadlineService::MODE_NEXT_PICKUP_DAY);
        $this->api('post', '/api/v1/orders', [P::API_ORDERS_WRITE], [
            'customer_id' => Configure::read('test.customerId'),
            'pickup_day' => '2026-12-18',
            'items' => [['product_id' => ProductsFixture::ID_FRANKFURTERS, 'amount' => 1]],
        ]);
        $this->assertResponseOk();
    }

}
