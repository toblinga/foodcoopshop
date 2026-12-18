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

use App\Test\Fixture\ProductsFixture;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use Cake\Cache\Cache;

/**
 * Bildnachweis (Credit) eines Produktfotos: nur auf der Produktdetailseite, nicht in Suche und Listen.
 */
class ProductImageCreditTest extends AppCakeTestCase
{

    use AppIntegrationTestTrait;

    public function setUp(): void
    {
        parent::setUp();
        $this->changeConfiguration('FCS_SHOW_PRODUCTS_FOR_GUESTS', true);
        Cache::clearAll();
    }

    private const MILK_IMAGE_ID = 154;
    private const CREDIT = 'Foto: A & B Fotografie';

    private function ensureCreditColumn(): void
    {
        $connection = $this->getTableLocator()->get('Images')->getConnection();
        $columns = $connection->getSchemaCollection()->describe('fcs_images')->columns();
        if (!in_array('credit', $columns, true)) {
            $connection->execute('ALTER TABLE fcs_images ADD COLUMN credit VARCHAR(255) NULL');
            Cache::clearAll();
        }
    }

    private function setCredit(?string $credit): void
    {
        $this->getTableLocator()->get('Images')->updateAll(
            ['credit' => $credit],
            ['id_image' => self::MILK_IMAGE_ID],
        );
        Cache::clearAll();
    }

    private function getMilkName(): string
    {
        return $this->getTableLocator()->get('Products')->get(ProductsFixture::ID_MILK)->name;
    }

    public function testCreditIsShownOnProductDetailPage(): void
    {
        $this->ensureCreditColumn();
        $this->setCredit(self::CREDIT);

        $this->get($this->Slug->getProductDetail(ProductsFixture::ID_MILK, $this->getMilkName()));
        $this->assertResponseOk();
        $this->assertResponseContains('<p class="product-image-credit">Foto: A &amp; B Fotografie</p>');
    }

    public function testCreditIsNotShownInSearchOrCatalogLists(): void
    {
        $this->ensureCreditColumn();
        $this->setCredit(self::CREDIT);

        $this->get($this->Slug->getProductSearch($this->getMilkName()));
        $this->assertResponseOk();
        $this->assertResponseContains($this->getMilkName());
        $this->assertResponseNotContains('product-image-credit');

        $this->get($this->Slug->getAllProducts());
        $this->assertResponseOk();
        $this->assertResponseNotContains('product-image-credit');
    }

    public function testNoCreditMeansNoParagraphOnDetailPage(): void
    {
        $this->ensureCreditColumn();
        $this->setCredit(null);

        $this->get($this->Slug->getProductDetail(ProductsFixture::ID_MILK, $this->getMilkName()));
        $this->assertResponseOk();
        $this->assertResponseNotContains('product-image-credit');
    }
}
