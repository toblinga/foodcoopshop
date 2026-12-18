<?php
declare(strict_types=1);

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

use Cake\Core\Configure;

$this->element('addScript', ['script' =>
    Configure::read('app.jsNamespace').".Helper.init();".
    Configure::read('app.jsNamespace').".Helper.addPrevAndNextCategoryLinks();".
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

// Fork: Blog-Beitraege ueber den Produkten nur, wenn in den Einstellungen aktiviert (Produktseite unabhaengig davon)
if (Configure::read('appDb.FCS_SHOW_BLOG_POSTS_ABOVE_PRODUCTS') && !empty($blogPosts) && $blogPosts->count() > 0) {
    echo $this->element('blogPosts', [
    'blogPosts' => $blogPosts
    ]);
}
?>

<?php
// Kachelansicht ist Standard; nur ein explizit gewaehltes Listen-Cookie schaltet zurueck
$isTileView = $this->request->getCookie('fcsProductView') !== 'liste';

// nur auf /shop, wenn dort der ganze Katalog gezeigt wird
if (!empty($favoritesSection)) {
    echo $this->element('catalog/shopSection', [
        'section' => $favoritesSection,
        'isTileView' => $isTileView,
    ]);
}
?>

<h1 class="middle-line">
    <span class="left"><?php echo $title_for_layout; ?></span>
    <span class="middle"></span>
    <span class="right">
        <?php
            echo $this->element('catalog/paginatedProductsHeader', [
                'page' => $page,
                'pagesCount' => $pagesCount,
                'totalProductCount' => $totalProductCount,
                'products' => $products,
                'productsOnPageCount' => $productsOnPageCount ?? null,
            ]);
            echo $this->element('catalog/productViewSwitch', [
                'isTileView' => $isTileView,
            ]);
        ?>
    </span>
</h1>

<?php

if (!empty($category)) {
    $categoryImgSrc = $this->Html->getCategoryImageSrc($category->id_category, 'default');
    if ($categoryImgSrc !== false) {
        echo '<div class="img-wrapper">';
            echo $this->Html->responsiveImage($categoryImgSrc, $this->Html->getResponsiveImageData(\App\Services\ResponsiveImageService::TYPE_CATEGORY, (int) $category->id_category), [
                'sizes' => '(max-width: 767px) 100vw, 717px',
                'alt' => strip_tags((string) $category->name),
            ]);
        echo '</div>';
    }
    if ($category->description != '') {
        echo '<div class="description-wrapper">';
            echo $category->description;
        echo '</div>';
    }
}

echo $this->element('stockProductInListInfo');

$productLinksToAdmin = (bool) ($productLinksToAdmin ?? false); // Suche für Admin/Superadmin: Produktname führt zur Produktverwaltung
echo '<div class="products-wrapper' . ($isTileView ? ' kacheln' : '') . '">';
    foreach ($products as $product) {
        echo $this->element('catalog/product', [
            'product' => $product,
            'showProductDetailLink' => true,
            'showManufacturerDetailLink' => true,
            'showIsNewBadgeAsLink' => true,
            'isTile' => $isTileView,
            'productLinksToAdmin' => $productLinksToAdmin,
        ],
        [
            'cache' => [
                'key' => $this->Html->buildElementProductCacheKey($product, $identity, $this->request) . ($isTileView ? '_tile' : '') . ($productLinksToAdmin ? '_adminlinks' : ''),
            ],
        ]
        );
    }
echo '</div>';

echo $this->element('catalog/pagination', [
    'page' => $page,
    'pagesCount' => $pagesCount,
    'keyword' => $keyword ?? '',
    'paginationUrl' => $paginationUrl ?? null,
]);

?>
