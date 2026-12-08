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
 */

use App\Model\Entity\Product;
use App\Services\ProductDiscountService;
use App\Test\TestCase\AppCakeTestCase;
use Cake\I18n\Date;

class ProductDiscountServiceTest extends AppCakeTestCase
{

    public function testIsActiveWithoutPercent(): void
    {
        $this->assertFalse(ProductDiscountService::isActive(null, null, null));
        $this->assertFalse(ProductDiscountService::isActive('', null, null));
        $this->assertFalse(ProductDiscountService::isActive(0, null, null));
        $this->assertFalse(ProductDiscountService::isActive('0.00', null, null));
    }

    public function testIsActiveWithoutPeriodIsUnlimited(): void
    {
        $this->assertTrue(ProductDiscountService::isActive(10, null, null));
        $this->assertTrue(ProductDiscountService::isActive('10.00', null, null, new Date('2030-01-01')));
    }

    public function testIsActivePeriodBoundariesAreInclusive(): void
    {
        $from = new Date('2026-12-10');
        $to = new Date('2026-12-20');
        $this->assertFalse(ProductDiscountService::isActive(10, $from, $to, new Date('2026-12-09')));
        $this->assertTrue(ProductDiscountService::isActive(10, $from, $to, new Date('2026-12-10')));
        $this->assertTrue(ProductDiscountService::isActive(10, $from, $to, new Date('2026-12-15')));
        $this->assertTrue(ProductDiscountService::isActive(10, $from, $to, new Date('2026-12-20')));
        $this->assertFalse(ProductDiscountService::isActive(10, $from, $to, new Date('2026-12-21')));
    }

    public function testIsActiveWithOnlyFromOrOnlyTo(): void
    {
        $day = new Date('2026-12-15');
        $this->assertTrue(ProductDiscountService::isActive(10, new Date('2026-12-15'), null, $day));
        $this->assertFalse(ProductDiscountService::isActive(10, new Date('2026-12-16'), null, $day));
        $this->assertTrue(ProductDiscountService::isActive(10, null, new Date('2026-12-15'), $day));
        $this->assertFalse(ProductDiscountService::isActive(10, null, new Date('2026-12-14'), $day));
    }

    public function testIsActiveUsesToday(): void
    {
        $this->assertTrue(ProductDiscountService::isActive(10, Date::now(), Date::now()));
        $this->assertFalse(ProductDiscountService::isActive(10, null, Date::now()->subDays(1)));
        $this->assertFalse(ProductDiscountService::isActive(10, Date::now()->addDays(1), null));
    }

    public function testGetStatus(): void
    {
        $product = new Product(['discount_percent' => null, 'discount_from' => null, 'discount_to' => null]);
        $this->assertSame('none', ProductDiscountService::getStatus($product));
        $product = new Product(['discount_percent' => '15.00', 'discount_from' => null, 'discount_to' => null]);
        $this->assertSame('active', ProductDiscountService::getStatus($product));
        $this->assertSame(15.0, ProductDiscountService::getActivePercent($product));
        $product = new Product(['discount_percent' => '15.00', 'discount_from' => Date::now()->addDays(2), 'discount_to' => null]);
        $this->assertSame('planned', ProductDiscountService::getStatus($product));
        $this->assertNull(ProductDiscountService::getActivePercent($product));
        $product = new Product(['discount_percent' => '15.00', 'discount_from' => null, 'discount_to' => Date::now()->subDays(1)]);
        $this->assertSame('expired', ProductDiscountService::getStatus($product));
        $this->assertFalse($product->is_discount_active);
    }

    public function testApplyToGrossPriceRoundsToCents(): void
    {
        $this->assertSame(1.64, ProductDiscountService::applyToGrossPrice(1.82, 10)); // 1.638
        $this->assertSame(2.97, ProductDiscountService::applyToGrossPrice(3.30, 10));
        $this->assertSame(0.83, ProductDiscountService::applyToGrossPrice(0.99, 16.5)); // 0.82665
        $this->assertSame(0.0, ProductDiscountService::applyToGrossPrice(0, 50));
    }

    public function testApplyToPricePerUnitKeepsFourDecimals(): void
    {
        $this->assertSame(81.207, ProductDiscountService::applyToPricePerUnit(90.23, 10));
        $this->assertSame(0.0812, ProductDiscountService::applyToPricePerUnit(0.0902, 10)); // price per gram
        $this->assertSame(18.0, ProductDiscountService::applyToPricePerUnit(20, 10));
    }

    public function testDiscountedNetPriceGivesExactGrossPrice(): void
    {
        $productsTable = $this->getTableLocator()->get('Products');
        foreach ([[1.652893, 10, 10, 1.64], [0.548673, 13, 10, 0.56], [2.5, 20, 25, 2.25], [0.833333, 20, 33.33, 0.67]] as [$net, $taxRate, $percent, $expectedGross]) {
            $discountedNet = ProductDiscountService::getDiscountedNetPrice($net, $taxRate, $percent);
            $this->assertSame($expectedGross, $productsTable->getGrossPrice($discountedNet, $taxRate), 'net ' . $net);
        }
    }

    public function testSplitGrossTotalLikeOrderDetails(): void
    {
        // 2 x 1,64 € incl. 10 %: tax per piece 0,15 (rounded per piece like FCS does)
        $split = ProductDiscountService::splitGrossTotal(3.28, 2, 10);
        $this->assertEqualsWithDelta(0.15, $split['tax_unit'], 0.000001);
        $this->assertEqualsWithDelta(0.30, $split['tax_total'], 0.000001);
        $this->assertEqualsWithDelta(2.98, $split['net'], 0.000001);
    }

    public function testFormatPercentLabel(): void
    {
        $this->assertSame('−10 %', ProductDiscountService::formatPercentLabel(10));
        $this->assertSame('−12,5 %', ProductDiscountService::formatPercentLabel('12.50'));
        $this->assertSame('−33,33 %', ProductDiscountService::formatPercentLabel(33.33));
    }

}
