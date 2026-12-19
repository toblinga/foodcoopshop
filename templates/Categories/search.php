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

use Cake\Core\Configure;

/**
 * Suchergebnisse: Hersteller, Produkte, Rezepte, Blogeinträge. Leere Abschnitte entfallen.
 * Geblättert werden nur die Produkte, auf den Folgeseiten sind die anderen Listen leer (CategoriesController::search).
 */

$this->element('addScript', ['script' =>
    Configure::read('app.jsNamespace').".Helper.init();".
    Configure::read('app.jsNamespace').".Helper.initTooltip('.ew .price, .c3 .is-stock-product');".
    Configure::read('app.jsNamespace').".ModalImage.addLightboxToWysiwygEditorImages('.pw .toggle-content.description img');".
    Configure::read('app.jsNamespace').".ModalImage.init('.pw a.open-with-modal');".
    Configure::read('app.jsNamespace').".Helper.bindToggleLinks();".
    Configure::read('app.jsNamespace').".Helper.initAmountSwitcher();".
    Configure::read('app.jsNamespace').".Helper.initProductAttributesButtons();".
    Configure::read('app.jsNamespace').".Cart.initAddToCartButton();".
    Configure::read('app.jsNamespace').".Cart.initRemoveFromCartLinks();"
]);

if ($identity !== null) {
    $this->element('addScript', ['script' =>
        Configure::read('app.jsNamespace').".Helper.setFutureOrderDetails('".addslashes(json_encode($identity->getFutureOrderDetails()))."');"
    ]);
}

if (Configure::read('app.showOrderedProductsTotalAmountInCatalog')) {
    $this->element('addScript', ['script' =>
        Configure::read('app.jsNamespace') . ".Helper.initTooltip('.ordered-products-total-amount');"
    ]);
}

// Kachelansicht ist Standard; nur ein explizit gewaehltes Listen-Cookie schaltet zurueck
$isTileView = $this->request->getCookie('fcsProductView') !== 'liste';

$sections = array_filter([
    'manufacturers' => ['title' => __('Manufacturers'), 'count' => count($manufacturers), 'items' => $manufacturers, 'limit' => null],
    'products' => ['title' => __('Products'), 'count' => $totalProductCount, 'items' => $products, 'limit' => null],
    'recipes' => ['title' => __('Recipes'), 'count' => count($recipes), 'items' => $recipes, 'limit' => null],
    'blog-posts' => ['title' => __('Search_blog_posts'), 'count' => count($blogPosts), 'items' => $blogPosts, 'limit' => null],
], fn ($section) => $section['count'] > 0);

echo '<div class="search-results">';

echo '<h1>' . $title_for_layout . '</h1>';

if ($sections === []) {
    echo '<p class="search-no-results">' . __('Search_nothing_found_for_{0}', [h($searchTerm)]) . '</p>';
}

if (count($sections) > 1) {
    echo '<nav class="search-section-links" aria-label="' . h(__('Search_jump_to_section')) . '">';
    foreach ($sections as $id => $section) {
        echo '<a class="btn btn-outline-light" href="#search-' . $id . '">' . h($section['title']) . ' (' . $section['count'] . ')</a>';
    }
    echo '</nav>';
}

// Nur Admin/Superadmin: offline Produkte in der Suche ein- und ausblenden
if ($productLinksToAdmin) {
    $toggleParams = ['keyword' => $searchTerm] + ($onlyOnline ? [] : ['nurOnline' => '1']);
    $toggleLabel = $onlyOnline ? 'Offline-Produkte wieder anzeigen' : 'Nur online Produkte anzeigen';
    echo '<p class="search-online-filter"><a class="btn btn-outline-light" href="/' . h(__('route_search')) . '?' . h(http_build_query($toggleParams)) . '">' . h($toggleLabel) . '</a></p>';
}

foreach ($sections as $id => $section) {

    $heading = '<h2 class="shop-section-heading">' . h($section['title']) . ' (' . $section['count'] . ')</h2>';

    echo '<section class="shop-section" id="search-' . $id . '">';

    if ($id != 'products') {
        echo $heading;
        echo $this->element('searchResultList', [
            'type' => $id,
            'items' => $section['items'],
            'limit' => $section['limit'],
        ]);
        echo '</section>';
        continue;
    }

    echo '<div class="search-products-heading">' . $heading;
        echo '<span>';
            if ($pagesCount > 1) {
                echo __('Page_{0}_of_{1}', [$page, $pagesCount]);
            }
            echo $this->element('catalog/productViewSwitch', [
                'isTileView' => $isTileView,
            ]);
        echo '</span>';
    echo '</div>';

    echo $this->element('stockProductInListInfo');

    echo '<div class="products-wrapper' . ($isTileView ? ' kacheln' : '') . '">';
        foreach ($products as $product) {
            echo $this->element('catalog/product', [
                'product' => $product,
                'showProductDetailLink' => true,
                'showManufacturerDetailLink' => true,
                'showIsNewBadgeAsLink' => true,
                'isTile' => $isTileView,
            ],
            [
                'cache' => [
                    'key' => $this->Html->buildElementProductCacheKey($product, $identity, $this->request) . ($isTileView ? '_tile' : ''),
                ],
            ]
            );
        }
    echo '</div>';

    echo $this->element('catalog/pagination', [
        'page' => $page,
        'pagesCount' => $pagesCount,
        'keyword' => '',
        'paginationQuery' => ['keyword' => $searchTerm] + ($onlyOnline ? ['nurOnline' => '1'] : []),
    ]);
    echo '</section>';
}

echo '</div>';
