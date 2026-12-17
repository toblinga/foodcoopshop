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

use App\Services\ShopEntryService;
use Cake\Core\Configure;

/**
 * Einstieg in den Shop (/shop): Abschnitte "Deine Favoriten", "Im Angebot" und "Beliebt", darunter der Knopf
 * "Alle Produkte anzeigen". Produktkarten wie in Categories/detail.
 *
 * @var list<array{title: string, products: list<\App\Model\Entity\Product>, showAllLabel: string|null, showAllUrl: string|null}> $sections
 * @var int $allProductsCount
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

if (Configure::read('appDb.FCS_SHOW_BLOG_POSTS_ABOVE_PRODUCTS') && !empty($blogPosts) && $blogPosts->count() > 0) {
    echo $this->element('blogPosts', [
        'blogPosts' => $blogPosts,
    ]);
}

// Kachelansicht ist Standard; nur ein explizit gewaehltes Listen-Cookie schaltet zurueck
$isTileView = $this->request->getCookie('fcsProductView') !== 'liste';
?>

<h1 class="middle-line">
    <span class="left"><?php echo $title_for_layout; ?></span>
    <span class="middle"></span>
    <span class="right">
        <?php
            echo $this->element('catalog/productViewSwitch', [
                'isTileView' => $isTileView,
            ]);
        ?>
    </span>
</h1>

<?php

echo $this->element('stockProductInListInfo');

foreach ($sections as $section) {
    echo $this->element('catalog/shopSection', [
        'section' => $section,
        'isTileView' => $isTileView,
    ]);
}

// Nur Handy (CSS): Kategorien als Kacheln oberhalb von "Alle Produkte"
$categoryTiles = ShopEntryService::getCategoryTiles($categoriesForMenu ?? []);
if ($categoryTiles !== []) {
    echo '<section class="shop-categories">';
        echo '<h2 class="shop-section-heading">' . __('Categories') . '</h2>';
        echo '<ul class="shop-category-tiles">';
        foreach ($categoryTiles as $categoryTile) {
            echo '<li>' . $this->Html->link(h($categoryTile['name']), $categoryTile['slug'], ['escape' => false]) . '</li>';
        }
        echo '</ul>';
    echo '</section>';
}

echo '<div class="shop-all-products">';
    echo $this->Html->link(
        '<i class="fas fa-tags"></i> ' . __('Show_all_products_{0}', [$allProductsCount]),
        $this->Slug->getAllProducts(),
        [
            'class' => 'btn btn-success',
            'escape' => false,
        ],
    );
echo '</div>';
