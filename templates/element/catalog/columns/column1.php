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

use App\Services\OrderCustomerService;
use App\Services\ProductOnlinePeriodService;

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
// Admin/Superadmin sehen in der Suche auch offline Produkte: Abzeichen "offline" (Kunden und Gäste unverändert)
$showOfflineBadge = $identity !== null
    && ($identity->isAdmin() || $identity->isSuperadmin())
    && ProductOnlinePeriodService::getEffectiveActive($product) !== APP_ON;
echo $this->element('catalog/imageBadges', [
    'product' => $product,
    'showIsNewBadgeAsLink' => $showIsNewBadgeAsLink,
    'showOfflineBadge' => $showOfflineBadge,
]);

echo $this->element('catalog/favoriteHeart', [
    'productId' => $product->id_product,
]);

// Bearbeiten-Stift unten rechts im Bild (Herz oben rechts, Abzeichen oben links)
if (!OrderCustomerService::isOrderForDifferentCustomerMode() && $identity !== null) {
    $showAdminEditInSearch = !empty($productLinksToAdmin) && $identity->isAdmin();
    if ($identity->isSuperadmin() || $showAdminEditInSearch || ($identity->isManufacturer() && $product->id_manufacturer == $identity->getManufacturerId())) {
        echo $this->Html->link(
            '<i class="fas fa-pencil-alt"></i>',
            $this->Slug->getProductAdmin(($identity->isSuperadmin() ? $product->id_manufacturer : null), $product->id_product),
            [
                'class' => 'btn btn-outline-light edit-shortcut-button product-image-edit-button',
                'title' => __('Edit'),
                'escape' => false
            ]
        );
    }
}
