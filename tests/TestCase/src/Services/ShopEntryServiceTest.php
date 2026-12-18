<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services;

use App\Services\ShopEntryService;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;

class ShopEntryServiceTest extends AppCakeTestCase
{

    use AppIntegrationTestTrait;

    public function setUp(): void
    {
        parent::setUp();
        // CatalogService liest die Identität aus dem Request
        $this->setDummyRequest();
    }

    public function testRemoveSortNumber(): void
    {
        $this->assertSame('Gemüse', ShopEntryService::removeSortNumber('02. Gemüse'));
        $this->assertSame('Brot und Backwaren', ShopEntryService::removeSortNumber('10. Brot und Backwaren'));
        $this->assertSame('Milch', ShopEntryService::removeSortNumber('Milch'));
    }

    public function testCategoryTilesHaveNoSortNumberAndLinkToCategory(): void
    {
        $tiles = (new ShopEntryService(null))->getCategoryTiles();
        foreach ($tiles as $tile) {
            $this->assertDoesNotMatchRegularExpression('/^\d+\.\s/', $tile['name']);
            $this->assertMatchesRegularExpression('/^\/[^\/]+\/\d+-/', $tile['url']);
        }
    }
}
