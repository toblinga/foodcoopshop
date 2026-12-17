<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 3.5.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @author        Mario Rothauer <office@foodcoopshop.com>
 * @copyright     Copyright (c) Mario Rothauer, https://www.rothauer-it.com
 * @link          https://www.foodcoopshop.com
 */

$productImageData = $this->Html->getProductImageSrcWithManufacturerImageFallback(
    !empty($product->image) ? $product->image->id_image : 0,
    $product->id_manufacturer,
);

// Bildnachweis auch in der großen Ansicht (Lightbox), nur Produktdetailseite
$modalCreditAttribute = '';
if (!empty($showImageCredit) && trim((string) ($product->image->credit ?? '')) !== '') {
    $modalCreditAttribute = ' data-modal-credit="' . h(trim((string) $product->image->credit)) . '"';
}

if ($productImageData['productImageLargeExists']) {
    echo '<a class="open-with-modal" href=javascript:void(0); data-modal-title="' . h($product->name . ', ' . $product->manufacturer->name, false) . '" data-modal-image="'.$productImageData['productImageLargeSrc'].'"' . $this->Html->getModalImageSrcsetAttributes($productImageData['srcsetData']) . $modalCreditAttribute . '>';
}

// Liste 150 px, Kacheln ganze Kachelbreite, Handy anteilig: sizes=auto (lazysizes misst die echte Breite)
echo $this->Html->responsiveImage($productImageData['productImageSrc'], $productImageData['srcsetData'], [
    'lazy' => 'lazysizes',
    'sizes' => !empty($showImageCredit) ? '(min-width: 992px) 800px, 100vw' : 'auto',
    'alt' => html_entity_decode((string) $product->name),
]);

if ($productImageData['productImageLargeExists']) {
    echo '</a>';
}

// Bildnachweis klein unter dem Foto (nur Produktdetailseite)
if (!empty($showImageCredit)) {
    $imageCredit = trim((string) ($product->image->credit ?? ''));
    if ($imageCredit !== '') {
        echo '<p class="product-image-credit">' . h($imageCredit) . '</p>';
    }
}

// Abzeichen Beliebt, Neu und Rabatt links oben untereinander, das Favoriten-Herz rechts oben
echo $this->element('catalog/imageBadges', [
    'product' => $product,
    'showIsNewBadgeAsLink' => $showIsNewBadgeAsLink,
]);

echo $this->element('catalog/favoriteHeart', [
    'productId' => $product->id_product,
]);
