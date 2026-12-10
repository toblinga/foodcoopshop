<?php
declare(strict_types=1);

namespace App\Controller;

use App\Controller\Traits\PaginatedProductsTrait;
use App\Services\CatalogService;
use App\Services\FavoriteService;
use Cake\Core\Configure;
use Cake\Event\EventInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Response;
use Cake\View\JsonView;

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
 */

/**
 * Favoriten der Kunden: Herz auf dem Produktbild (ajaxToggle) und Seite "Favoriten" (index).
 */
class FavoritesController extends FrontendController
{

    use PaginatedProductsTrait;

    public function initialize(): void
    {
        parent::initialize();
        $this->addViewClasses([JsonView::class]);
    }

    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);
        // Gäste bekommen eine JSON-Fehlermeldung statt einer Weiterleitung auf die Login-Seite
        $this->Authentication->allowUnauthenticated([
            'ajaxToggle',
        ]);
    }

    public function index(): ?Response
    {
        if (!FavoriteService::isAvailableForIdentity($this->identity)) {
            throw new ForbiddenException('favorites are not available');
        }

        $result = $this->redirectIfPageIsSetTo1();
        if ($result !== null) {
            return $result;
        }
        $page = (int) $this->getRequest()->getQuery('page', 1);

        $productIds = FavoriteService::getProductIdsForCustomer($this->identity->getId());

        // nur Produkte, die gerade online und bestellbar sind
        $catalogService = new CatalogService();
        $products = $catalogService->getProducts(
            Configure::read('app.categoryAllProducts'),
            page: $page,
            filterByProductIds: $productIds,
            onlyOrderableProducts: true,
        );
        $totalProductCount = $catalogService->getProducts(
            Configure::read('app.categoryAllProducts'),
            countMode: true,
            filterByProductIds: $productIds,
            onlyOrderableProducts: true,
        );
        $products = $catalogService->prepareProducts($products);

        $this->throw404IfNoProductsOnPaginatedPageFound($products, $page);

        $this->set('products', $products);
        $this->set('totalProductCount', $totalProductCount);
        $this->set('pagesCount', $catalogService->getPagesCount($totalProductCount));
        $this->set('page', $page);
        $this->set('title_for_layout', __('Favorites'));
        return null;
    }

    public function ajaxToggle(): ?Response
    {
        $this->request = $this->request->withParam('_ext', 'json');

        try {
            if ($this->identity === null) {
                throw new ForbiddenException(__('Favorites_please_sign_in'));
            }
            if (!FavoriteService::isAvailableForIdentity($this->identity)) {
                throw new ForbiddenException(__('Favorites_not_available'));
            }
            $this->getRequest()->allowMethod(['post']);

            $productId = (int) $this->getRequest()->getData('productId');
            $productsTable = $this->getTableLocator()->get('Products');
            $productExists = $productsTable->exists([
                'id_product' => $productId,
                'active >' => APP_DEL,
            ]);
            if ($productId <= 0 || !$productExists) {
                throw new ForbiddenException(__('Favorites_product_not_found'));
            }

            /** @var \App\Model\Table\CustomerFavoritesTable $customerFavoritesTable */
            $customerFavoritesTable = $this->getTableLocator()->get('CustomerFavorites');
            $customerId = $this->identity->getId();

            // gewünschter Zustand kommt vom Client (Doppelklick schaltet nicht zweimal um), sonst umschalten
            $favorite = $this->getRequest()->getData('favorite');
            if ($favorite === null || $favorite === '') {
                $favorite = !$customerFavoritesTable->isFavorite($customerId, $productId);
            } else {
                $favorite = (bool) (int) $favorite;
            }

            if ($favorite) {
                $customerFavoritesTable->add($customerId, $productId);
            } else {
                $customerFavoritesTable->remove($customerId, $productId);
            }
        } catch (\Exception $e) {
            return $this->sendAjaxError($e);
        }

        $result = [
            'status' => 1,
            'msg' => 'ok',
            'productId' => $productId,
            'isFavorite' => $customerFavoritesTable->isFavorite($customerId, $productId),
        ];
        $this->set($result);
        $this->viewBuilder()->setOption('serialize', array_keys($result));
        return null;
    }

}
