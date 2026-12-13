<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Eine Produktkarte im Produkt-Slider: Bild, Name, Preis und In-den-Warenkorb.
 * Das Produkt muss mit CatalogService::prepareProducts() aufbereitet sein.
 *
 * Direkt in den Warenkorb legen geht nur für eingeloggte Mitglieder und Produkte ohne Varianten, die gerade bestellbar
 * sind. Sonst führt der Knopf zur Produktseite. Die versteckten Felder braucht product-slider.js, um den Warenkorb in
 * der Seitenleiste ohne Neuladen zu aktualisieren.
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 *
 * @var \App\View\AppView $this
 * @var object $product
 * @var bool|null $showBadges optional (Standard: true), alle Abzeichen am Bild; false: nur das Rabatt-Abzeichen (im Warenkorb)
 *      Das Favoriten-Herz rechts oben erscheint immer, sobald ein Kunde eingeloggt ist.
 */

use App\Services\OrderCustomerService;

$showBadges = $showBadges ?? true;
$detailUrl = $this->Slug->getProductDetail((int) $product->id_product, (string) $product->name);
$imageData = $this->Html->getProductImageSrcWithManufacturerImageFallback(
    !empty($product->image) ? (int) $product->image->id_image : 0,
    (int) $product->id_manufacturer,
);

$getDisplayPrice = function (object $priceObject, object $unitObject): float {
    if (!empty($unitObject->price_per_unit_enabled)) {
        return (float) $this->PricePerUnit->getPricePerUnit(
            $unitObject->price_incl_per_unit,
            $unitObject->quantity_in_units,
            $unitObject->amount,
        );
    }
    return (float) $priceObject->gross_price;
};

$hasAttributes = !empty($product->product_attributes);
$pricePrefix = '';
if ($hasAttributes) {
    $prices = [];
    foreach ($product->product_attributes as $attribute) {
        if (empty($attribute->unit_product_attribute)) {
            continue;
        }
        $prices[] = $getDisplayPrice($attribute, $attribute->unit_product_attribute);
    }
    $price = $prices === [] ? 0.0 : min($prices);
    if (count(array_unique($prices)) > 1) {
        $pricePrefix = __('Product_slider_price_from') . ' ';
    }
} else {
    $price = $getDisplayPrice($product, $product->unit_product);
}

$stockAvailable = $product->stock_available ?? null;
$isAvailable = true;
if ($stockAvailable !== null && empty($stockAvailable->always_available)) {
    $isAvailable = ((float) $stockAvailable->quantity - (float) ($stockAvailable->quantity_limit ?? 0)) > 0;
}
$canAddDirectly = $identity !== null
    && !$hasAttributes
    && $isAvailable
    && empty($product->delivery_break_enabled)
    && empty($product->early_order_deadline_over)
    && !OrderCustomerService::isOrderForDifferentCustomerMode()
    && !OrderCustomerService::isSelfServiceModeByUrl();

$pickupDay = '';
if (!empty($product->next_delivery_day) && $product->next_delivery_day != 'delivery-rhythm-triggered-delivery-break') {
    $pickupDay = $this->Time->getDateFormattedWithWeekday(strtotime((string) $product->next_delivery_day));
}

$unity = (string) ($product->unity ?? '');
if (!$hasAttributes) {
    $unitString = $this->PricePerUnit->getQuantityInUnits(
        $product->unit_product->price_per_unit_enabled,
        $product->unit_product->quantity_in_units,
        $product->unit_product->name,
    );
    if ($unitString != '') {
        $unity = trim($unity . ($unity !== '' ? ', ' : '') . $unitString);
    }
}
?>
<div class="product-slider-card" data-product-id="<?= (int) $product->id_product ?>">
    <div class="product-slider-image">
        <a href="<?= h($detailUrl) ?>" tabindex="-1">
            <?= $this->Html->responsiveImage($imageData['productImageSrc'], $imageData['srcsetData'], [
                'lazy' => 'lazysizes',
                'sizes' => 'auto',
                'alt' => (string) $product->name,
            ]) ?>
        </a>
        <?= $this->element('catalog/imageBadges', [
            'product' => $product,
            'showIsNewBadgeAsLink' => false,
            'onlyDiscountBadge' => !$showBadges,
        ]) ?>
        <?= $this->element('catalog/favoriteHeart', [
            'productId' => $product->id_product,
            'variant' => 'slider',
        ]) ?>
    </div>
    <div class="product-slider-body">
        <a class="product-slider-name" href="<?= h($detailUrl) ?>"><?= h($product->name) ?></a>
        <div class="product-slider-foot">
            <span class="product-slider-price">
                <?= h($pricePrefix) ?><span class="price"><?= $this->Number->formatAsCurrency($price) ?></span>
                <?php if (!empty($product->discount) && !$hasAttributes) { ?>
                    <del class="product-slider-price-before-discount"><?= $this->Number->formatAsCurrency(
                        !empty($product->unit_product->price_per_unit_enabled)
                            ? $this->PricePerUnit->getPricePerUnit($product->discount['original_price_incl_per_unit'], $product->unit_product->quantity_in_units, $product->unit_product->amount)
                            : $product->discount['original_gross_price']
                    ) ?></del>
                <?php } ?>
            </span>
            <?php if ($canAddDirectly) { ?>
                <a href="javascript:void(0);" class="btn btn-slider-cart" title="<?= h(__('Move_in_cart')) ?>" aria-label="<?= h(__('Move_in_cart')) ?>"
                    data-product-id="<?= (int) $product->id_product ?>"
                    data-product-name="<?= h($product->name) ?>"
                    data-price="<?= h((string) $price) ?>"
                    data-tax="<?= h((string) ($product->calculated_tax ?? 0)) ?>"
                    data-deposit="<?= h((string) ($product->deposit_product->deposit ?? 0)) ?>"
                    data-unity="<?= h($unity) ?>"
                    data-pickup-day="<?= h($pickupDay) ?>"
                    data-image="<?= h($imageData['productImageSrc']) ?>"><i class="fas fa-fw fa-cart-plus"></i></a>
            <?php } else { ?>
                <a href="<?= h($detailUrl) ?>" class="btn btn-slider-cart btn-slider-cart-link" title="<?= h(__('Product_slider_show_product')) ?>" aria-label="<?= h(__('Product_slider_show_product')) ?>"><i class="fas fa-fw fa-cart-plus"></i></a>
            <?php } ?>
        </div>
    </div>
</div>
