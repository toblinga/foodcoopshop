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
 */

use Cake\Core\Configure;

/**
 * Seite "Favoriten": Favoriten des Kunden, die gerade online und bestellbar sind,
 * in derselben Darstellung wie eine Produktliste (siehe Categories/detail).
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
?>

<h1 class="middle-line">
    <span class="left"><?php echo $title_for_layout; ?></span>
    <span class="middle"></span>
    <span class="right">
        <?php
            if (!empty($products)) {
                echo $this->element('catalog/paginatedProductsHeader', [
                    'page' => $page,
                    'pagesCount' => $pagesCount,
                    'totalProductCount' => $totalProductCount,
                    'products' => $products,
                ]);
                echo $this->element('catalog/productViewSwitch', [
                    'isTileView' => $isTileView,
                ]);
            }
        ?>
    </span>
</h1>

<?php

if (empty($products)) {
    echo '<p class="favorites-empty">';
        echo __('Favorites_empty_hint_{0}', ['<i class="far fa-heart favorites-empty-heart" aria-hidden="true"></i>']);
    echo '</p>';
    return;
}

echo '<div class="description-wrapper favorites-intro">' . __('Favorites_intro') . '</div>';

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
]);
