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
 *
 * Favoriten: Herz setzen/entfernen (nur eingeloggte Kunden, nur eigene Favoriten),
 * Seite "Favoriten" (nur online und bestellbare Produkte), Löschen von Kunde/Produkt.
 */

use App\Services\CustomerDeletionService;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use App\Test\TestCase\Traits\LoginTrait;
use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\I18n\DateTime;

class FavoritesControllerTest extends AppCakeTestCase
{

    use AppIntegrationTestTrait;
    use LoginTrait;

    private const ARTICHOKE_ID = 346;
    private const POTATO_ID = 339;
    private const GARLIC_ID = 344;
    private const CHARD_ID = 163;

    private function toggle(int $productId, ?int $favorite = null): void
    {
        $data = ['productId' => $productId];
        if ($favorite !== null) {
            $data['favorite'] = $favorite;
        }
        $this->ajaxPost($this->Slug->getFavoritesToggle(), $data);
    }

    /**
     * @return list<int>
     */
    private function getFavoriteProductIds(int $customerId): array
    {
        $favorites = $this->getTableLocator()->get('CustomerFavorites')->find('all',
            conditions: ['customer_id' => $customerId],
            order: ['product_id' => 'ASC'],
        )->all();
        $result = [];
        foreach ($favorites as $favorite) {
            $result[] = (int) $favorite->product_id;
        }
        return $result;
    }

    private function addFavoriteDirectly(int $customerId, int $productId): void
    {
        $table = $this->getTableLocator()->get('CustomerFavorites');
        $entity = $table->newEntity([
            'customer_id' => $customerId,
            'product_id' => $productId,
        ]);
        $entity->set('created', DateTime::now());
        $table->saveOrFail($entity);
    }

    public function testToggleAsGuestIsDenied(): void
    {
        $this->toggle(self::ARTICHOKE_ID, 1);
        $this->assertJsonError();
        $this->assertResponseContains('Bitte melde dich an');
        $this->assertEquals(0, $this->getTableLocator()->get('CustomerFavorites')->find()->count());
    }

    public function testToggleAsManufacturerIsDenied(): void
    {
        $this->loginAsVegetableManufacturer();
        $this->toggle(self::ARTICHOKE_ID, 1);
        $this->assertJsonError();
        $this->assertEquals(0, $this->getTableLocator()->get('CustomerFavorites')->find()->count());
    }

    public function testAddAndRemoveFavorite(): void
    {
        $customerId = Configure::read('test.customerId');
        $this->loginAsCustomer();

        $this->toggle(self::ARTICHOKE_ID, 1);
        $this->assertJsonOk();
        $this->assertTrue($this->getJsonDecodedResponse()->isFavorite);
        $this->assertEquals([self::ARTICHOKE_ID], $this->getFavoriteProductIds($customerId));

        // zweimal setzen ergibt keinen zweiten Eintrag
        $this->toggle(self::ARTICHOKE_ID, 1);
        $this->assertJsonOk();
        $this->assertEquals([self::ARTICHOKE_ID], $this->getFavoriteProductIds($customerId));

        $this->toggle(self::ARTICHOKE_ID, 0);
        $this->assertJsonOk();
        $this->assertFalse($this->getJsonDecodedResponse()->isFavorite);
        $this->assertEquals([], $this->getFavoriteProductIds($customerId));
    }

    public function testToggleWithoutStateSwitches(): void
    {
        $customerId = Configure::read('test.customerId');
        $this->loginAsCustomer();
        $this->toggle(self::POTATO_ID);
        $this->assertTrue($this->getJsonDecodedResponse()->isFavorite);
        $this->toggle(self::POTATO_ID);
        $this->assertFalse($this->getJsonDecodedResponse()->isFavorite);
        $this->assertEquals([], $this->getFavoriteProductIds($customerId));
    }

    public function testToggleUnknownProductIsDenied(): void
    {
        $this->loginAsCustomer();
        $this->toggle(999999, 1);
        $this->assertJsonError();
        $this->assertEquals(0, $this->getTableLocator()->get('CustomerFavorites')->find()->count());
    }

    public function testOnlyOwnFavoritesAreChanged(): void
    {
        $customerId = Configure::read('test.customerId');
        $adminId = Configure::read('test.adminId');
        $this->addFavoriteDirectly($customerId, self::ARTICHOKE_ID);

        // ein anderer Kunde entfernt "seinen" Favoriten: der Favorit des ersten Kunden bleibt
        $this->loginAsAdmin();
        $this->toggle(self::ARTICHOKE_ID, 0);
        $this->assertJsonOk();
        $this->assertEquals([self::ARTICHOKE_ID], $this->getFavoriteProductIds($customerId));

        // ... und sieht die Favoriten des ersten Kunden nicht
        $this->get($this->Slug->getFavorites());
        $this->assertResponseOk();
        $this->assertResponseNotContains('id="pw-' . self::ARTICHOKE_ID . '"');

        // eine mitgeschickte customerId wird ignoriert
        $this->ajaxPost($this->Slug->getFavoritesToggle(), [
            'productId' => self::POTATO_ID,
            'favorite' => 1,
            'customerId' => $customerId,
        ]);
        $this->assertJsonOk();
        $this->assertEquals([self::ARTICHOKE_ID], $this->getFavoriteProductIds($customerId));
        $this->assertEquals([self::POTATO_ID], $this->getFavoriteProductIds($adminId));
    }

    public function testFavoritesPageAsGuestIsDenied(): void
    {
        $this->get($this->Slug->getFavorites());
        $this->assertResponseCode(302);
        $this->assertAccessDeniedFlashMessage();
    }

    public function testFavoritesPageEmpty(): void
    {
        $this->loginAsCustomer();
        $this->get($this->Slug->getFavorites());
        $this->assertResponseOk();
        $this->assertResponseContains('class="favorites-empty"');
        $this->assertResponseContains('Du hast noch keine Favoriten');
        $this->assertResponseNotContains('class="pw ');
    }

    public function testFavoritesPageShowsOnlyOnlineAndOrderableProducts(): void
    {
        $customerId = Configure::read('test.customerId');
        foreach ([self::ARTICHOKE_ID, self::POTATO_ID, self::GARLIC_ID, self::CHARD_ID] as $productId) {
            $this->addFavoriteDirectly($customerId, $productId);
        }

        // Knoblauch: ausverkauft (nicht immer verfügbar, Menge 0)
        $this->getTableLocator()->get('StockAvailables')->updateAll(
            ['quantity' => 0],
            ['id_product' => self::GARLIC_ID, 'id_product_attribute' => 0],
        );
        // Mangold: offline
        $this->getTableLocator()->get('Products')->updateAll(['active' => APP_OFF], ['id_product' => self::CHARD_ID]);
        Cache::clearAll();

        $this->loginAsCustomer();
        $this->get($this->Slug->getFavorites());
        $this->assertResponseOk();
        $this->assertResponseContains('id="pw-' . self::ARTICHOKE_ID . '"');
        $this->assertResponseContains('id="pw-' . self::POTATO_ID . '"');
        $this->assertResponseNotContains('id="pw-' . self::GARLIC_ID . '"');
        $this->assertResponseNotContains('id="pw-' . self::CHARD_ID . '"');
        $this->assertResponseNotContains('class="favorites-empty"');
        // Herz ist voll, In-den-Warenkorb vorhanden
        $this->assertResponseContains('class="favorite-heart is-favorite" data-product-id="' . self::ARTICHOKE_ID . '"');
        $this->assertResponseContains('id="btn-cart-' . self::ARTICHOKE_ID . '"');
    }

    public function testHeartIsHiddenForGuestsAndShownForCustomers(): void
    {
        $customerId = Configure::read('test.customerId');
        $productDetailUrl = $this->Slug->getProductDetail(self::ARTICHOKE_ID, 'Artischocke');
        $this->changeConfiguration('FCS_SHOW_PRODUCTS_FOR_GUESTS', true);

        $this->get($productDetailUrl);
        $this->assertResponseOk();
        $this->assertResponseNotContains('favorite-heart');
        $this->assertResponseNotContains('name="fcsFavorites"');

        $this->loginAsCustomer();
        $this->get($productDetailUrl);
        $this->assertResponseOk();
        $this->assertResponseContains('class="favorite-heart" data-product-id="' . self::ARTICHOKE_ID . '"');
        // Link auf die Favoritenseite steht im Shop-Menü ("Favoriten (x)"), nicht mehr im Benutzermenü
        $this->assertResponseNotContains('favorites-menu-item');
        $this->assertResponseContains('href="' . $this->Slug->getFavorites() . '"');

        // nach dem Setzen ist das Herz voll (gecachtes Produkt-Element berücksichtigt den Favoriten)
        $this->addFavoriteDirectly($customerId, self::ARTICHOKE_ID);
        $this->get($productDetailUrl);
        $this->assertResponseContains('class="favorite-heart is-favorite" data-product-id="' . self::ARTICHOKE_ID . '"');
        $this->assertResponseContains('name="fcsFavorites" data-url="' . $this->Slug->getFavoritesToggle() . '" content="' . self::ARTICHOKE_ID . '"');
    }

    public function testFavoritesAreDeletedWithCustomer(): void
    {
        $customerId = Configure::read('test.customerId');
        $adminId = Configure::read('test.adminId');
        $this->addFavoriteDirectly($customerId, self::ARTICHOKE_ID);
        $this->addFavoriteDirectly($adminId, self::ARTICHOKE_ID);

        $customer = $this->getTableLocator()->get('Customers')->get($customerId);
        (new CustomerDeletionService())->delete($customer);

        $this->assertEquals([], $this->getFavoriteProductIds($customerId));
        $this->assertEquals([self::ARTICHOKE_ID], $this->getFavoriteProductIds($adminId));
    }

    public function testFavoritesAreDeletedWithProduct(): void
    {
        $customerId = Configure::read('test.customerId');
        $this->addFavoriteDirectly($customerId, self::ARTICHOKE_ID);
        $this->addFavoriteDirectly($customerId, self::POTATO_ID);

        $this->loginAsSuperadmin();
        $this->ajaxPost('/admin/products/delete', [
            'productIds' => [self::ARTICHOKE_ID],
        ]);
        $this->assertJsonOk();
        $product = $this->getTableLocator()->get('Products')->get(self::ARTICHOKE_ID);
        $this->assertEquals(APP_DEL, $product->active);

        $this->assertEquals([self::POTATO_ID], $this->getFavoriteProductIds($customerId));
    }

}
