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
 * Online-Zeitraum (zeitgesteuert online/offline): Zeitgrenzen, Katalog (inkl. Cache), Warenkorb, Cronjob,
 * nächster Bestelltag (inkl. Abholtag-Ausnahme, Lieferpause, eigener Versandtag, Individuelles Datum),
 * Admin (einzeln / markierte Produkte), Rechte und REST-API.
 *
 * Testkonfiguration: Abholtag Freitag, Bestelllisten am Mittwoch (Bestellschluss Dienstag).
 */

use App\Command\CronCommandFactory;
use App\Command\DeactivateExpiredProductsCommand;
use App\Model\Entity\Product;
use App\Model\Table\CustomerPermissionsTable as P;
use App\Services\PickupDayExceptionService;
use App\Services\ProductOnlinePeriodService;
use App\Test\Fixture\ProductsFixture;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use App\Test\TestCase\Traits\LoginTrait;
use App\View\Helper\MyTimeHelper;
use Cake\Cache\Cache;
use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\Core\Configure;
use Cake\I18n\DateTime;

class ProductOnlinePeriodTest extends AppCakeTestCase
{

    use AppIntegrationTestTrait;
    use ConsoleIntegrationTestTrait;
    use LoginTrait;

    private const MILK_PRODUCT_ID = 60;

    private function setPeriod(int $productId, ?DateTime $from, ?DateTime $to, bool $clearCache = true): void
    {
        // updateAll: no afterSave, so the catalog cache is not cleared automatically
        $this->getTableLocator()->get('Products')->updateAll(
            ['online_from' => $from?->format('Y-m-d H:i:s'), 'online_to' => $to?->format('Y-m-d H:i:s')],
            ['id_product' => $productId],
        );
        if ($clearCache) {
            Cache::clearAll();
        }
    }

    private function getProduct(int $productId): Product
    {
        return $this->getTableLocator()->get('Products')->get($productId);
    }

    private function getArtichokeDetailUrl(): string
    {
        return $this->Slug->getProductDetail(ProductsFixture::ID_ARTICHOKE, 'Artischocke');
    }

    private function assertArtichokeInSearch(bool $expected): void
    {
        $this->get($this->Slug->getProductSearch('Artischocke'));
        $this->assertResponseOk();
        if ($expected) {
            $this->assertResponseContains($this->getArtichokeDetailUrl());
        } else {
            $this->assertResponseNotContains($this->getArtichokeDetailUrl());
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function newProduct(array $data = []): Product
    {
        return $this->getTableLocator()->get('Products')->newEntity(array_merge([
            'name' => 'Austernseitlinge',
            'delivery_rhythm_type' => 'week',
            'delivery_rhythm_count' => '1',
            'delivery_rhythm_send_order_list_weekday' => MyTimeHelper::WEDNESDAY,
            'is_stock_product' => '0',
            'manufacturer' => ['stock_management_enabled' => '0', 'no_delivery_days' => ''],
        ], $data));
    }

    private function prepareChristmasExceptions(): void
    {
        $this->changeConfiguration(PickupDayExceptionService::CONFIGURATION_NAME, (string) json_encode([
            ['original_pickup_day' => '2026-12-25', 'pickup_day' => '2026-12-24', 'order_possible_until' => '2026-12-21'],
        ]));
    }

    // ---------------------------------------------------------------- time limits

    public function testStatusAndTimeLimits(): void
    {
        $now = new DateTime('2026-12-10 12:00:00');
        $product = $this->newProduct();
        $this->assertSame(ProductOnlinePeriodService::STATUS_NONE, ProductOnlinePeriodService::getStatus($product, $now));

        $product->online_from = new DateTime('2026-12-10 12:00:01');
        $this->assertSame(ProductOnlinePeriodService::STATUS_PLANNED, ProductOnlinePeriodService::getStatus($product, $now));
        $this->assertFalse(ProductOnlinePeriodService::isWithinPeriod($product, $now));

        $product->online_from = new DateTime('2026-12-10 12:00:00'); // "von" is inclusive
        $this->assertSame(ProductOnlinePeriodService::STATUS_STARTED, ProductOnlinePeriodService::getStatus($product, $now));
        $this->assertTrue(ProductOnlinePeriodService::isWithinPeriod($product, $now));

        $product->online_to = new DateTime('2026-12-10 12:00:00'); // "bis" is inclusive
        $this->assertSame(ProductOnlinePeriodService::STATUS_ONLINE_UNTIL, ProductOnlinePeriodService::getStatus($product, $now));
        $this->assertTrue(ProductOnlinePeriodService::isWithinPeriod($product, $now));

        $product->online_to = new DateTime('2026-12-10 11:59:59');
        $this->assertSame(ProductOnlinePeriodService::STATUS_EXPIRED, ProductOnlinePeriodService::getStatus($product, $now));
        $this->assertFalse(ProductOnlinePeriodService::isWithinPeriod($product, $now));
    }

    public function testParse(): void
    {
        $this->assertSame('2026-12-11 18:00:00', ProductOnlinePeriodService::parse('2026-12-11T18:00', false)->format('Y-m-d H:i:s'));
        // the given minute of "bis" still counts
        $this->assertSame('2026-12-11 18:00:59', ProductOnlinePeriodService::parse('2026-12-11T18:00', true)->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-11 00:00:00', ProductOnlinePeriodService::parse('11.12.2026', false)->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-11 23:59:59', ProductOnlinePeriodService::parse('2026-12-11', true)->format('Y-m-d H:i:s'));
        $this->assertNull(ProductOnlinePeriodService::parse('', true));
        $this->assertNull(ProductOnlinePeriodService::parse(null, true));
        // ISO 8601 with time zone is converted to the time zone of the shop
        $expected = (new \DateTime('2026-12-11T17:00:00Z'))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
        $this->assertSame($expected, ProductOnlinePeriodService::parse('2026-12-11T17:00:00Z', true)->format('Y-m-d H:i:s'));

        $this->expectException(\InvalidArgumentException::class);
        ProductOnlinePeriodService::parse('31.02.2026', false);
    }

    public function testValidatePeriod(): void
    {
        $now = new DateTime('2026-12-10 12:00:00');
        ProductOnlinePeriodService::validatePeriod(new DateTime('2026-12-01'), new DateTime('2026-12-11'), $now);
        try {
            ProductOnlinePeriodService::validatePeriod(null, new DateTime('2026-12-10 11:00:00'), $now);
            $this->fail('online_to in the past');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('in der Zukunft', $e->getMessage());
        }
        try {
            ProductOnlinePeriodService::validatePeriod(new DateTime('2026-12-12'), new DateTime('2026-12-11'), $now);
            $this->fail('online_to before online_from');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('nach', $e->getMessage());
        }
    }

    // ---------------------------------------------------------------- catalog

    public function testCatalogRespectsPeriod(): void
    {
        $this->loginAsCustomer();
        $this->assertArtichokeInSearch(true);

        // planned: active = 1, but not visible before "von"
        $this->setPeriod(ProductsFixture::ID_ARTICHOKE, DateTime::now()->addHours(2), null);
        $this->assertArtichokeInSearch(false);
        $this->get($this->getArtichokeDetailUrl());
        $this->assertResponseCode(404);

        // within the period
        $this->setPeriod(ProductsFixture::ID_ARTICHOKE, DateTime::now()->subHours(2), DateTime::now()->addHours(2));
        $this->assertArtichokeInSearch(true);
        $this->get($this->getArtichokeDetailUrl());
        $this->assertResponseOk();

        // expired
        $this->setPeriod(ProductsFixture::ID_ARTICHOKE, null, DateTime::now()->subMinutes(1));
        $this->assertArtichokeInSearch(false);
        $this->get($this->Slug->getAllProducts());
        $this->assertResponseNotContains($this->getArtichokeDetailUrl());
    }

    public function testCatalogCacheIsRenewedWhenPeriodEnds(): void
    {
        $this->loginAsCustomer();
        $this->setPeriod(ProductsFixture::ID_ARTICHOKE, null, DateTime::now()->addHours(2));
        $this->assertArtichokeInSearch(true);
        // the period ends without a save (no cache clearing): the catalog must not show the cached product
        $this->setPeriod(ProductsFixture::ID_ARTICHOKE, null, DateTime::now()->subSeconds(1), false);
        $this->assertArtichokeInSearch(false);
    }

    public function testSearchShowsOfflineProductOnlyToAdminWithAdminLink(): void
    {
        $adminProductUrl = '/admin/products?productId=' . ProductsFixture::ID_ARTICHOKE;

        // planned: not visible in the shop
        $this->setPeriod(ProductsFixture::ID_ARTICHOKE, DateTime::now()->addHours(2), null);

        $this->loginAsCustomer();
        $this->assertArtichokeInSearch(false);
        $this->get($this->Slug->getProductSearch('Artischocke'));
        $this->assertResponseNotContains($adminProductUrl);

        // admin: finds the offline product; the name stays a shop link, only the pencil leads to the product administration
        $this->loginAsAdmin();
        $this->get($this->Slug->getProductSearch('Artischocke'));
        $this->assertResponseOk();
        $this->assertResponseContains($adminProductUrl);
        $this->assertResponseContains($this->getArtichokeDetailUrl());

        // expired product: admin still finds it, customer still does not
        $this->setPeriod(ProductsFixture::ID_ARTICHOKE, null, DateTime::now()->subMinutes(1));
        $this->get($this->Slug->getProductSearch('Artischocke'));
        $this->assertResponseContains($adminProductUrl);

        // inactive product (active = 0): admin finds it as well
        $this->setPeriod(ProductsFixture::ID_ARTICHOKE, null, null);
        $this->getTableLocator()->get('Products')->updateAll(['active' => APP_OFF], ['id_product' => ProductsFixture::ID_ARTICHOKE]);
        Cache::clearAll();
        $this->get($this->Slug->getProductSearch('Artischocke'));
        $this->assertResponseContains($adminProductUrl);

        // customer: the search result is the same as before (no offline products)
        $this->loginAsCustomer();
        $this->assertArtichokeInSearch(false);
    }

    public function testSearchOfflineBadgeOnlyForAdmin(): void
    {
        $this->setPeriod(ProductsFixture::ID_ARTICHOKE, DateTime::now()->addHours(2), null);
        $searchUrl = $this->Slug->getProductSearch('Artischocke');

        // guest and customer: no offline badge
        $this->get($searchUrl);
        $this->assertResponseNotContains('image-badge-offline');

        $this->loginAsCustomer();
        $this->get($searchUrl);
        $this->assertResponseNotContains('image-badge-offline');

        // admin: offline product is shown with the badge
        $this->loginAsAdmin();
        $this->get($searchUrl);
        $this->assertResponseOk();
        $this->assertResponseContains('image-badge-offline');
    }

    // ---------------------------------------------------------------- cart

    public function testAddToCartOutsidePeriodIsRefused(): void
    {
        $this->loginAsCustomer();
        $this->setPeriod(ProductsFixture::ID_ARTICHOKE, DateTime::now()->addDays(1), null);
        $this->addProductToCart(ProductsFixture::ID_ARTICHOKE, 1);
        $this->assertJsonError();
        $this->assertResponseContains('ist leider nicht mehr aktiviert und somit nicht mehr bestellbar');
    }

    public function testPeriodEndsWhileProductIsInCart(): void
    {
        $this->loginAsCustomer();
        $this->setPeriod(ProductsFixture::ID_ARTICHOKE, null, DateTime::now()->addHours(1));
        $this->addProductToCart(ProductsFixture::ID_ARTICHOKE, 1);
        $this->assertJsonOk();

        $this->setPeriod(ProductsFixture::ID_ARTICHOKE, null, DateTime::now()->subMinutes(1));
        $this->finishCart();
        $this->assertResponseContains('ist leider nicht mehr aktiviert und somit nicht mehr bestellbar');
    }

    // ---------------------------------------------------------------- cronjob

    public function testCronjobDeactivatesExpiredProducts(): void
    {
        $this->assertSame(DeactivateExpiredProductsCommand::class, CronCommandFactory::get('DeactivateExpiredProducts'));

        $this->setPeriod(ProductsFixture::ID_ARTICHOKE, DateTime::now()->subDays(3), DateTime::now()->subMinutes(5));
        $this->setPeriod(self::MILK_PRODUCT_ID, DateTime::now()->subHours(1), DateTime::now()->addDays(2));
        $this->setPeriod(ProductsFixture::ID_TROUT, DateTime::now()->addDays(1), null);

        $this->exec('deactivate_expired_products');
        $this->assertExitSuccess();

        $artichoke = $this->getProduct(ProductsFixture::ID_ARTICHOKE);
        $this->assertSame(APP_OFF, $artichoke->active);
        $this->assertNull($artichoke->online_from);
        $this->assertNull($artichoke->online_to);
        $log = $this->getTableLocator()->get('ActionLogs')->find()
            ->where(['type' => 'product_online_period_expired', 'object_id' => ProductsFixture::ID_ARTICHOKE])->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('<b>Artischocke</b>', $log->text);
        $this->assertStringContainsString('Das Produkt wurde deaktiviert.', $log->text);

        // "von" reached: only "von" is cleared, the product stays online until "bis"
        $milk = $this->getProduct(self::MILK_PRODUCT_ID);
        $this->assertSame(APP_ON, $milk->active);
        $this->assertNull($milk->online_from);
        $this->assertNotNull($milk->online_to);

        // planned: unchanged
        $trout = $this->getProduct(ProductsFixture::ID_TROUT);
        $this->assertSame(APP_ON, $trout->active);
        $this->assertNotNull($trout->online_from);
    }

    // ---------------------------------------------------------------- next order day

    public function testNextOrderDeadline(): void
    {
        $service = new ProductOnlinePeriodService();
        $result = $service->getNextOrderDeadline($this->newProduct(), '2026-12-14');
        $this->assertSame('2026-12-18', $result['pickup_day']);
        $this->assertSame('2026-12-15', $result['last_order_day']);
        $this->assertSame('2026-12-15 23:59:59', $result['online_to']->format('Y-m-d H:i:s'));

        // on the order deadline itself
        $result = $service->getNextOrderDeadline($this->newProduct(), '2026-12-15');
        $this->assertSame('2026-12-18', $result['pickup_day']);
    }

    public function testNextOrderDeadlineWithPickupDayException(): void
    {
        $this->prepareChristmasExceptions();
        $service = new ProductOnlinePeriodService();
        // christmas: pickup day moved to thursday, order deadline moved forward to monday
        $result = $service->getNextOrderDeadline($this->newProduct(), '2026-12-16');
        $this->assertSame('2026-12-24', $result['pickup_day']);
        $this->assertSame('2026-12-21 23:59:59', $result['online_to']->format('Y-m-d H:i:s'));

        // product with an own send day of the order list (monday): its earlier order deadline (sunday) is kept
        $result = $service->getNextOrderDeadline($this->newProduct(['delivery_rhythm_send_order_list_weekday' => MyTimeHelper::MONDAY]), '2026-12-20');
        $this->assertSame('2026-12-24', $result['pickup_day']);
        $this->assertSame('2026-12-20', $result['last_order_day']);
    }

    public function testNextOrderDeadlineSkipsDeliveryBreakOfManufacturer(): void
    {
        $this->prepareChristmasExceptions();
        $product = $this->newProduct(['manufacturer' => ['stock_management_enabled' => '0', 'no_delivery_days' => '2026-12-18']]);
        $result = (new ProductOnlinePeriodService())->getNextOrderDeadline($product, '2026-12-14');
        $this->assertSame('2026-12-24', $result['pickup_day']);
        $this->assertSame('2026-12-21', $result['last_order_day']);
    }

    public function testNextOrderDeadlineWithIndividualDate(): void
    {
        $service = new ProductOnlinePeriodService();
        $product = $this->newProduct([
            'delivery_rhythm_type' => 'individual',
            'delivery_rhythm_count' => '0',
            'delivery_rhythm_first_delivery_day' => '2026-12-30',
            'delivery_rhythm_order_possible_until' => '2026-12-23',
        ]);
        $result = $service->getNextOrderDeadline($product, '2026-12-14');
        $this->assertSame('2026-12-30', $result['pickup_day']);
        $this->assertSame('2026-12-23 23:59:59', $result['online_to']->format('Y-m-d H:i:s'));

        $this->expectException(\InvalidArgumentException::class);
        $service->getNextOrderDeadline($product, '2026-12-24');
    }

    public function testNextOrderDeadlineNotAvailableWhenCustomersSelectPickupDay(): void
    {
        $this->changeConfiguration('FCS_CUSTOMER_CAN_SELECT_PICKUP_DAY', 1);
        $this->expectException(\InvalidArgumentException::class);
        (new ProductOnlinePeriodService())->getNextOrderDeadline($this->newProduct(), '2026-12-14');
    }

    // ---------------------------------------------------------------- admin

    public function testAdminSetPeriodForSelectedProducts(): void
    {
        $this->changeProductStatus(self::MILK_PRODUCT_ID, APP_OFF);
        $this->loginAsSuperadmin();
        $from = DateTime::now()->addDays(1)->setTime(8, 0);
        $to = DateTime::now()->addDays(3)->setTime(18, 30);
        $this->ajaxPost('/admin/products/editOnlinePeriod', [
            'productIds' => [ProductsFixture::ID_ARTICHOKE, self::MILK_PRODUCT_ID],
            'mode' => 'period',
            'onlineFrom' => $from->format('Y-m-d\TH:i'),
            'onlineTo' => $to->format('Y-m-d\TH:i'),
        ]);
        $this->assertJsonOk();
        foreach ([ProductsFixture::ID_ARTICHOKE, self::MILK_PRODUCT_ID] as $productId) {
            $product = $this->getProduct($productId);
            $this->assertSame(APP_ON, $product->active, 'setting a period puts the product online');
            $this->assertSame($from->format('Y-m-d H:i:00'), $product->online_from->format('Y-m-d H:i:s'));
            $this->assertSame($to->format('Y-m-d H:i:59'), $product->online_to->format('Y-m-d H:i:s'));
            $this->assertSame(ProductOnlinePeriodService::STATUS_PLANNED, ProductOnlinePeriodService::getStatus($product));
        }
        $logs = $this->getTableLocator()->get('ActionLogs')->find()->where(['type' => 'product_online_period_changed'])->all();
        $this->assertCount(2, $logs);

        // admin list shows the status
        $this->get($this->Slug->getProductAdmin('all'));
        $this->assertResponseOk();
        $this->assertResponseContains('online-period-status-planned');
        $this->assertResponseContains('geplant ab ' . $from->format('d.m.Y H:i'));

        // remove
        $this->ajaxPost('/admin/products/editOnlinePeriod', [
            'productIds' => [ProductsFixture::ID_ARTICHOKE],
            'mode' => 'remove',
        ]);
        $this->assertJsonOk();
        $artichoke = $this->getProduct(ProductsFixture::ID_ARTICHOKE);
        $this->assertNull($artichoke->online_from);
        $this->assertNull($artichoke->online_to);
        $this->assertSame(APP_ON, $artichoke->active);
    }

    public function testAdminNextOrderDayAndValidation(): void
    {
        $this->loginAsAdmin();
        $this->ajaxPost('/admin/products/editOnlinePeriod', [
            'productIds' => [ProductsFixture::ID_ARTICHOKE],
            'mode' => 'next_order_day',
        ]);
        $this->assertJsonOk();
        $artichoke = $this->getProduct(ProductsFixture::ID_ARTICHOKE);
        $expected = (new ProductOnlinePeriodService())->getNextOrderDeadline($artichoke);
        $this->assertSame($expected['online_to']->format('Y-m-d H:i:s'), $artichoke->online_to->format('Y-m-d H:i:s'));
        $this->assertSame('23:59:59', $artichoke->online_to->format('H:i:s'));
        $this->assertNull($artichoke->online_from);

        $this->ajaxPost('/admin/products/editOnlinePeriod', [
            'productIds' => [ProductsFixture::ID_ARTICHOKE],
            'mode' => 'period',
            'onlineTo' => DateTime::now()->subDays(1)->format('Y-m-d\TH:i'),
        ]);
        $this->assertJsonError();
        $this->assertResponseContains('in der Zukunft');

        $this->ajaxPost('/admin/products/editOnlinePeriod', [
            'productIds' => [ProductsFixture::ID_ARTICHOKE],
            'mode' => 'period',
        ]);
        $this->assertJsonError();
    }

    public function testManufacturerCanEditOnlyOwnProducts(): void
    {
        $this->loginAsVegetableManufacturer();
        $this->ajaxPost('/admin/products/editOnlinePeriod', [
            'productIds' => [ProductsFixture::ID_ARTICHOKE],
            'mode' => 'period',
            'onlineTo' => DateTime::now()->addDays(2)->format('Y-m-d\TH:i'),
        ]);
        $this->assertJsonOk();
        $this->assertNotNull($this->getProduct(ProductsFixture::ID_ARTICHOKE)->online_to);

        // milk belongs to another manufacturer: denied, also when mixed with an own product
        $this->ajaxPost('/admin/products/editOnlinePeriod', [
            'productIds' => [ProductsFixture::ID_ARTICHOKE, self::MILK_PRODUCT_ID],
            'mode' => 'remove',
        ]);
        $this->assertResponseNotContains('"status":1');
        $this->assertNotNull($this->getProduct(ProductsFixture::ID_ARTICHOKE)->online_to);
        $this->assertNull($this->getProduct(self::MILK_PRODUCT_ID)->online_to);
    }

    public function testCustomerCannotEditOnlinePeriod(): void
    {
        $this->loginAsCustomer();
        $this->ajaxPost('/admin/products/editOnlinePeriod', [
            'productIds' => [ProductsFixture::ID_ARTICHOKE],
            'mode' => 'period',
            'onlineTo' => DateTime::now()->addDays(2)->format('Y-m-d\TH:i'),
        ]);
        $this->assertResponseNotContains('"status":1');
        $this->assertNull($this->getProduct(ProductsFixture::ID_ARTICHOKE)->online_to);
    }

    public function testDuplicateDoesNotCopyPeriod(): void
    {
        $this->setPeriod(ProductsFixture::ID_ARTICHOKE, null, DateTime::now()->addDays(2));
        $this->loginAsSuperadmin();
        $this->ajaxPost('/admin/products/duplicate', ['productIds' => [ProductsFixture::ID_ARTICHOKE], 'copyAmount' => 1]);
        $this->assertJsonOk();
        $copy = $this->getTableLocator()->get('Products')->find()->orderBy(['id_product' => 'DESC'])->first();
        $this->assertNotEquals(ProductsFixture::ID_ARTICHOKE, $copy->id_product);
        $this->assertNull($copy->online_to);
    }

    // ---------------------------------------------------------------- REST API

    /**
     * @param array<string, mixed> $body
     * @param list<string> $permissions
     * @return array<string, mixed>
     */
    private function api(string $method, string $url, array $body = [], array $permissions = [P::API_PRODUCTS_READ, P::API_PRODUCTS_WRITE]): array
    {
        $customerId = Configure::read('test.customerId');
        $this->getTableLocator()->get('CustomerPermissions')->setForCustomer($customerId, $permissions, null);
        $token = $this->getTableLocator()->get('ApiTokens')->generate($customerId, 'test', null);
        $headers = ['Authorization' => 'Bearer ' . $token];
        $request = ['headers' => $headers];
        if ($body) {
            $request = ['headers' => $headers + ['Content-Type' => 'application/json'], 'input' => json_encode($body)];
        }
        $this->_request = [];
        $this->configRequest($request);
        $this->{$method}($url);
        return (array) json_decode((string) $this->_response->getBody(), true);
    }

    public function testApiReadsAndSetsPeriod(): void
    {
        $product = $this->api('get', '/api/v1/products/' . ProductsFixture::ID_ARTICHOKE);
        $this->assertResponseOk();
        $this->assertNull($product['online_from']);
        $this->assertNull($product['online_to']);
        $this->assertSame('none', $product['online_status']);

        $to = DateTime::now()->addDays(2)->setTime(18, 0, 0);
        $result = $this->api('patch', '/api/v1/products/' . ProductsFixture::ID_ARTICHOKE . '?dry_run=1', ['online_to' => $to->toIso8601String()]);
        $this->assertResponseOk();
        $this->assertTrue($result['dry_run']);
        $this->assertNull($this->getProduct(ProductsFixture::ID_ARTICHOKE)->online_to);

        $result = $this->api('patch', '/api/v1/products/' . ProductsFixture::ID_ARTICHOKE, ['online_to' => $to->toIso8601String()]);
        $this->assertResponseOk();
        $this->assertSame($to->toIso8601String(), $result['product']['online_to']);
        $this->assertSame('online_until', $result['product']['online_status']);
        $log = $this->getTableLocator()->get('ActionLogs')->find()->where(['type' => 'product_changed_via_api'])->orderBy(['id' => 'DESC'])->first();
        $this->assertStringContainsString('online bis: – → ', $log->text);

        // remove
        $result = $this->api('patch', '/api/v1/products/' . ProductsFixture::ID_ARTICHOKE, ['online_to' => null]);
        $this->assertResponseOk();
        $this->assertNull($result['product']['online_to']);
        $this->assertNull($this->getProduct(ProductsFixture::ID_ARTICHOKE)->online_to);
    }

    public function testApiNextOrderDayPutsProductOnline(): void
    {
        $this->changeProductStatus(ProductsFixture::ID_ARTICHOKE, APP_OFF);
        $deadline = $this->api('get', '/api/v1/products/' . ProductsFixture::ID_ARTICHOKE . '/next-order-day');
        $this->assertResponseOk();
        $this->assertArrayHasKey('pickup_day', $deadline);
        $this->assertStringContainsString('T23:59:59', $deadline['online_to']);

        $result = $this->api('patch', '/api/v1/products/' . ProductsFixture::ID_ARTICHOKE, ['online_next_order_day' => true]);
        $this->assertResponseOk();
        $this->assertSame(1, $result['product']['active']);
        $this->assertSame($deadline['online_to'], $result['product']['online_to']);
        $this->assertSame(1, $result['changes']['active']['new']);
    }

    public function testApiValidation(): void
    {
        $id = ProductsFixture::ID_ARTICHOKE;
        $this->api('patch', '/api/v1/products/' . $id, ['online_to' => 'irgendwann']);
        $this->assertResponseCode(422);
        $this->api('patch', '/api/v1/products/' . $id, ['online_to' => DateTime::now()->subDays(1)->toIso8601String()]);
        $this->assertResponseCode(422);
        $this->api('patch', '/api/v1/products/' . $id, ['online_from' => '2027-01-10T08:00', 'online_to' => '2027-01-09T08:00']);
        $this->assertResponseCode(422);
        $this->api('patch', '/api/v1/products/' . $id, ['online_next_order_day' => true, 'online_to' => '2027-01-09T08:00']);
        $this->assertResponseCode(422);
        $this->api('patch', '/api/v1/products/' . $id, ['online_to' => '2027-01-09T08:00', 'active' => 0]);
        $this->assertResponseCode(422);
        $this->assertNull($this->getProduct($id)->online_to);
    }

    public function testApiPermissions(): void
    {
        $id = ProductsFixture::ID_ARTICHOKE;
        $this->api('patch', '/api/v1/products/' . $id, ['online_next_order_day' => true], [P::API_PRODUCTS_READ]);
        $this->assertResponseCode(403);
        $this->api('get', '/api/v1/products/' . $id . '/next-order-day', [], []);
        $this->assertResponseCode(403);
        $this->assertNull($this->getProduct($id)->online_to);
    }

    private function changeProductStatus(int $productId, int $status): void
    {
        $this->getTableLocator()->get('Products')->changeStatus([[$productId => $status]]);
    }

}
