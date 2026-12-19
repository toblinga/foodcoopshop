<?php
declare(strict_types=1);

namespace App\Controller;

use App\Controller\Component\StringComponent;
use App\Controller\Traits\PaginatedProductsTrait;
use Cake\Datasource\Exception\RecordNotFoundException;
use Cake\Core\Configure;
use App\Services\CatalogService;
use App\Services\HomeProductBlockService;
use App\Services\Search\ShopSearchService;
use App\Services\ShopEntryService;
use Cake\Event\EventInterface;
use Cake\Http\Response;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 1.0.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @author        Mario Rothauer <office@foodcoopshop.com>
 * @copyright     Copyright (c) Mario Rothauer, https://www.rothauer-it.com
 * @link          https://www.foodcoopshop.com
 */
class CategoriesController extends FrontendController
{

    use PaginatedProductsTrait;

    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);
        $this->Authentication->allowUnauthenticated([
            'newProducts',
            'discountedProducts',
            'popularProducts',
            'randomProducts',
            'search',
            'detail',
        ]);
    }

    public function newProducts(): Response
    {
        $result = $this->redirectIfPageIsSetTo1();
        if ($result !== null) {
            return $result;
        }
        $page = (int) $this->getRequest()->getQuery('page', 1);

        $blogPostsTable = $this->getTableLocator()->get('BlogPosts');
        $blogPosts = $blogPostsTable->findBlogPosts(null, true);
        $this->set('blogPosts', $blogPosts);

        $catalogService = new CatalogService();
        $products = $catalogService->getProducts(Configure::read('app.categoryAllProducts'), true, page: $page);
        $totalProductCount = $catalogService->getProducts(Configure::read('app.categoryAllProducts'), true, countMode: true);
        $pagesCount = $catalogService->getPagesCount($totalProductCount);
        $products = $catalogService->prepareProducts($products);
        $this->set('products', $products);

        $this->throw404IfNoProductsOnPaginatedPageFound($products, $page);
        
        $this->set('totalProductCount', $totalProductCount);
        $this->set('products', $products);
        $this->set('pagesCount', $pagesCount);
        $this->set('page', $page);

        $this->set('title_for_layout', __('New_products'));

        return $this->render('detail');
    }

    /**
     * Seite "Aktionen": alle Produkte mit einer Aktion (Rabatt in Prozent), die heute gilt.
     */
    public function discountedProducts(): Response
    {
        $result = $this->redirectIfPageIsSetTo1();
        if ($result !== null) {
            return $result;
        }
        $page = (int) $this->getRequest()->getQuery('page', 1);

        $blogPostsTable = $this->getTableLocator()->get('BlogPosts');
        $blogPosts = $blogPostsTable->findBlogPosts(null, true);
        $this->set('blogPosts', $blogPosts);

        $catalogService = new CatalogService();
        $products = $catalogService->getProducts(Configure::read('app.categoryAllProducts'), page: $page, filterByDiscountedProducts: true);
        $totalProductCount = $catalogService->getProducts(Configure::read('app.categoryAllProducts'), countMode: true, filterByDiscountedProducts: true);
        $pagesCount = $catalogService->getPagesCount($totalProductCount);
        $products = $catalogService->prepareProducts($products);

        $this->throw404IfNoProductsOnPaginatedPageFound($products, $page);

        $this->set('totalProductCount', $totalProductCount);
        $this->set('products', $products);
        $this->set('pagesCount', $pagesCount);
        $this->set('page', $page);

        $this->set('title_for_layout', __('Discounted_products'));

        return $this->render('detail');
    }

    /**
     * Seite "Beliebt": wie der Startseiten-Block "Beliebt" (ohne Zufallsprodukte), Darstellung wie "Neue Produkte".
     */
    public function popularProducts(): Response
    {
        $result = $this->redirectIfPageIsSetTo1();
        if ($result !== null) {
            return $result;
        }
        $page = (int) $this->getRequest()->getQuery('page', 1);

        $blogPostsTable = $this->getTableLocator()->get('BlogPosts');
        $blogPosts = $blogPostsTable->findBlogPosts(null, true);
        $this->set('blogPosts', $blogPosts);

        $catalogService = new CatalogService();
        $allProducts = (new HomeProductBlockService($catalogService))->getPopularProductsForPage();
        $totalProductCount = count($allProducts);
        $pagesCount = $catalogService->getPagesCount($totalProductCount);
        $products = array_slice($allProducts, ($page - 1) * CatalogService::MAX_PRODUCTS_PER_PAGE, CatalogService::MAX_PRODUCTS_PER_PAGE);
        $products = $catalogService->prepareProducts($products);

        $this->throw404IfNoProductsOnPaginatedPageFound($products, $page);

        $this->set('totalProductCount', $totalProductCount);
        $this->set('products', $products);
        $this->set('pagesCount', $pagesCount);
        $this->set('page', $page);

        $this->set('title_for_layout', __('Popular_products'));

        return $this->render('detail');
    }

    public function randomProducts(): ?Response
    {
        $result = $this->redirectIfPageIsSetTo1();
        if ($result !== null) {
            return $result;
        }
        $page = (int) $this->getRequest()->getQuery('page', 1);

        $blogPostsTable = $this->getTableLocator()->get('BlogPosts');
        $blogPosts = $blogPostsTable->findBlogPosts(null, true);
        $this->set('blogPosts', $blogPosts);

        $catalogService = new CatalogService();
        $products = $catalogService->getProducts(Configure::read('app.categoryAllProducts'), filterByNewProducts: false, randomize: true);
        shuffle($products); // shuffle again due to caching
        $totalProductCount = $catalogService->getProducts(Configure::read('app.categoryAllProducts'), false, countMode: true, page: $page);
        $pagesCount = $catalogService->getPagesCount($totalProductCount);
        $products = $catalogService->prepareProducts($products);
        $this->set('products', $products);

        $this->throw404IfNoProductsOnPaginatedPageFound($products, $page);
        
        $this->set('totalProductCount', $totalProductCount);
        $this->set('products', $products);
        $this->set('pagesCount', $pagesCount);
        $this->set('page', $page);

        $category = $this->getTableLocator()->get('Categories')->newEmptyEntity();
        $category->id_category = 0; // fake id
        $category->description = __('Here you can find randomly selected products.');
        $this->set('category', $category);

        $this->set('title_for_layout', __('Random_products'));

        return $this->render('detail');
    }
    
    /**
     * Suche, gegliedert in Hersteller, Produkte, Rezepte und Blogeinträge (ShopSearchService).
     * Geblättert werden nur die Produkte, auf den Folgeseiten stehen deshalb nur sie.
     */
    public function search(): Response
    {
        $keyword = $this->getRequest()->getQuery('keyword', '');
        $keyword = is_string($keyword) ? trim(mb_scrub($keyword, 'UTF-8')) : '';
        if ($keyword == '') {
            throw new RecordNotFoundException('no keyword');
        }

        $catalogService = new CatalogService();
        // Nur fuer Admin/Superadmin: offline Produkte ausblenden (Schalter in der Suche)
        $onlyOnline = $catalogService->isAdminIdentity() && $this->getRequest()->getQuery('nurOnline') === '1';
        $searchParams = ['keyword' => $keyword] + ($onlyOnline ? ['nurOnline' => '1'] : []);

        $page = $this->getRequest()->getQuery('page');
        if ($page == 1) {
            return $this->redirect('/' . __('route_search') . '?' . http_build_query($searchParams));
        }
        $page = max(1, (int) $page);

        $shopSearchService = new ShopSearchService($keyword, $this->identity);
        // Admin/Superadmin finden auch offline Produkte und landen direkt in der Produktverwaltung
        $productIds = $shopSearchService->getProductIds();
        $getProducts = fn (bool $countMode) => $catalogService->getProducts(
            Configure::read('app.categoryAllProducts'),
            countMode: $countMode,
            page: $page,
            filterByProductIds: $productIds,
            keepOrderOfProductIds: true,
            includeOfflineProductsForAdmin: !$onlyOnline,
        );
        $products = $catalogService->prepareProducts($getProducts(false));
        $totalProductCount = $getProducts(true);
        $this->throw404IfNoProductsOnPaginatedPageFound($products, $page);

        $manufacturers = [];
        $recipesAndBlogPosts = ['recipes' => [], 'blogPosts' => []];
        if ($page == 1) {
            $manufacturers = $shopSearchService->getManufacturers();
            foreach ($manufacturers as $manufacturer) {
                $manufacturer->product_count = $catalogService->getProductsByManufacturerId($manufacturer->id_manufacturer, true);
            }
            $recipesAndBlogPosts = $shopSearchService->getRecipesAndBlogPosts();
        }

        $this->set('manufacturers', $manufacturers);
        $this->set('products', $products);
        $this->set('totalProductCount', $totalProductCount);
        $this->set('pagesCount', $catalogService->getPagesCount($totalProductCount));
        $this->set('page', $page);
        $this->set('recipes', $recipesAndBlogPosts['recipes']);
        $this->set('blogPosts', $recipesAndBlogPosts['blogPosts']);
        $this->set('productLinksToAdmin', $catalogService->isAdminIdentity());
        $this->set('onlyOnline', $onlyOnline);

        // "keyword" ist wie in der Selbstbedienung schon HTML-kodiert (Element productSearch), "searchTerm" nicht
        $this->set('keyword', h($keyword));
        $this->set('searchTerm', $keyword);
        $this->set('title_for_layout', __('Search') . ' "' . h($keyword) . '"');

        return $this->render('search');
    }

    public function detail(): ?Response
    {
        $result = $this->redirectIfPageIsSetTo1();
        if ($result !== null) {
            return $result;
        }
        $page = (int) $this->getRequest()->getQuery('page', 1);
        $categoryId = (int) $this->getRequest()->getParam('idAndSlug');

        $categoriesTable = $this->getTableLocator()->get('Categories');
        $category = $categoriesTable->find('all', conditions: [
            'Categories.id_category' => $categoryId,
            'Categories.active' => APP_ON,
        ])->first();

        if (empty($category)) {
            throw new RecordNotFoundException('category not found');
        }

        $correctSlug = StringComponent::slugify($category->name);
        $givenSlug = StringComponent::removeIdFromSlug($this->getRequest()->getParam('idAndSlug'));
        // /shop bleibt als Adresse bestehen (kein Redirect auf /kategorie/...)
        $isShopEntry = (bool) $this->getRequest()->getParam('shop');
        if ($isShopEntry && $page > 1) {
            return $this->redirectShopPageToAllProducts($page);
        }
        if ($correctSlug != $givenSlug && !$isShopEntry) {
            return $this->redirect(Configure::read('app.slugHelper')->getCategoryDetail($categoryId, $category->name));
        }

        $blogPostsTable = $this->getTableLocator()->get('BlogPosts');
        $blogPosts = $blogPostsTable->findBlogPosts(null, true);
        $this->set('blogPosts', $blogPosts);

        $catalogService = new CatalogService();
        $shopEntryService = null;
        if ($isShopEntry) {
            $page = 1;
            $shopEntryService = new ShopEntryService($this->identity, $catalogService);
            $sections = $shopEntryService->getSections();
            if ($sections !== null) {
                $this->set('sections', $sections);
                $this->set('categoryTiles', $shopEntryService->getCategoryTiles());
                $this->set('allProductsCount', $catalogService->getProducts($categoryId, false, '', 0, true));
                $this->set('title_for_layout', __('Shop'));
                return $this->render('shop');
            }
            // Rückfall: zu wenige Angebote und beliebte Produkte, /shop zeigt den ganzen Katalog.
            // Weiterblättern geht auf "Alle Produkte"
            $this->set('paginationUrl', Configure::read('app.slugHelper')->getAllProducts());
        }

        $products = $catalogService->getProducts(
            categoryId: $categoryId,
            page: $page,
        );
        $products = $catalogService->prepareProducts($products);
        $totalProductCount = $catalogService->getProducts($categoryId, false, '', 0, true);
        $pagesCount = $catalogService->getPagesCount($totalProductCount);

        $this->throw404IfNoProductsOnPaginatedPageFound($products, $page);

        if ($shopEntryService !== null) {
            // Favoriten stehen über dem Katalog und dann nicht noch einmal darin (eindeutige HTML-IDs)
            $favoritesSection = $shopEntryService->getFavoritesSection();
            if ($favoritesSection !== null) {
                $remainingProducts = $shopEntryService->withoutProductIds($products, $shopEntryService->getProductIds($favoritesSection['products']));
                if ($remainingProducts !== []) {
                    $this->set('favoritesSection', $favoritesSection);
                    $this->set('productsOnPageCount', count($products));
                    $products = $remainingProducts;
                }
            }
        }

        $this->set('totalProductCount', $totalProductCount);
        $this->set('products', $products);
        $this->set('pagesCount', $pagesCount);
        $this->set('page', $page);

        $this->set('category', $category);

        $this->set('title_for_layout', $category->name);
        return null;
    }

    /**
     * Alte Links /shop?page=x: gleiche Seite von "Alle Produkte" (höchstens die letzte vorhandene).
     */
    private function redirectShopPageToAllProducts(int $page): ?Response
    {
        $catalogService = new CatalogService();
        $totalProductCount = (int) $catalogService->getProducts(Configure::read('app.categoryAllProducts'), countMode: true);
        $page = min($page, $catalogService->getPagesCount($totalProductCount));
        return $this->redirect(Configure::read('app.slugHelper')->getAllProducts() . ($page > 1 ? '?page=' . $page : ''));
    }
}
