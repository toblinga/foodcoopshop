<?php
declare(strict_types=1);

use App\Model\Entity\Customer;
use App\Services\ProductQuantityService;
use App\Services\OrderCustomerService;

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

$isTile = (bool) ($isTile ?? false);

echo '<div class="ew active">';
if ($showProductPrice) {
    echo '<div class="line' . ($isTile ? ' t-price' : '') . '">';
    $tooltip = __('Tax_rate') . ': ' . $this->Number->formatTaxRate($product->tax->rate) . '%';
    if ($identity === null || $identity->shopping_price != Customer::SELLING_PRICE) {
        $sellingPrice = $product->selling_prices['gross_price'];
        if ($product->unit_product->price_per_unit_enabled) {
            $sellingPrice = $this->PricePerUnit->getPricePerUnit($product->selling_prices['price_incl_per_unit'], $product->unit_product->quantity_in_units, $product->unit_product->amount);
        }
        $tooltip .= '<br />' . __('Selling_price') . ': ' . $this->Number->formatAsCurrency($sellingPrice);
    }
    $priceHtml =  '<div class="price" title="' . h($tooltip) .  '">' . $this->Number->formatAsCurrency($product->gross_price) . '</div>';
    $pricePerUnitInfoText = '';
    if ($product->unit_product->price_per_unit_enabled) {
        $priceHtml = $this->PricePerUnit->getPricePerUnitForFrontend($product->unit_product->price_incl_per_unit, $product->unit_product->quantity_in_units, $product->unit_product->amount, $tooltip);
        $pricePerUnitInfoText = $this->PricePerUnit->getPricePerUnitInfoText(
            $product->unit_product->price_incl_per_unit,
            $product->unit_product->name,
            $product->unit_product->amount,
            !OrderCustomerService::isSelfServiceModeByUrl(),
            !empty($product->discount) ? $product->discount['original_price_incl_per_unit'] : null,
        );
    }
    echo $priceHtml;
    echo $this->element('catalog/priceBeforeDiscount', [
        'discount' => $product->discount ?? null,
        'unitObject' => $product->unit_product,
    ]);
    if ($product->deposit_product->deposit) {
        echo '<div class="deposit">+ <b>' . $this->Number->formatAsCurrency($product->deposit_product->deposit).'</b> '.__('deposit').'</div>';
    }
    echo '</div>';
    echo '<div class="tax">'. $this->Number->formatAsCurrency($product->calculated_tax) . '</div>';
    // Kachel: kein Grundpreis mehr; bei Verrechnung nach Gewicht nur der kleine Hinweis
    if ($isTile && $product->unit_product->price_per_unit_enabled) {
        echo '<div class="t-weight">nach Gewicht</div>';
    }
} else {
    // Cart.js::initAddToCartButton() needs the following elements!
    echo '<div class="price hide">' . $this->Number->formatAsCurrency(0) . '</div>';
    echo '<div class="tax hide">'. $this->Number->formatAsCurrency(0) . '</div>';
}

$isAmountBasedOnQuantityInUnitsIncludingSelfServiceCheck = (new ProductQuantityService())->isAmountBasedOnQuantityInUnitsIncludingSelfServiceCheck($product, $product->unit_product);
echo $this->element('catalog/hiddenProductIdField', ['productId' => $product->id_product]);
echo $this->element('catalog/amountWrapper', [
    'product' => $product,
    'orderedTotalAmount' => $product->ordered_total_amount ?? null,
    'showOrderedHint' => !$isTile,
    'stockAvailable' => $product->stock_available,
    'unitObject' => $product->unit_product,
    'hideAmountSelector' => $isStockProductOrderPossible || $isAmountBasedOnQuantityInUnitsIncludingSelfServiceCheck,
    'hideIsStockProductIcon' => OrderCustomerService::isSelfServiceModeByUrl(),
]);
echo $this->element('catalog/cartButton', [
    'deliveryBreakManufacturerEnabled' => $product->delivery_break_enabled ?? false,
    'productId' => $product->id_product,
    'product' => $product,
    'stockAvailableQuantity' => $product->stock_available->quantity,
    'stockAvailableQuantityLimit' => $product->stock_available->quantity_limit,
    'stockAvailableAlwaysAvailable' => $product->stock_available->always_available,
    'hideButton' => $isStockProductOrderPossible,
    'cartButtonLabel' => OrderCustomerService::isSelfServiceModeByUrl() ? __('Move_in_shopping_bag') : __('Move_in_cart'),
    'cartButtonIcon' => OrderCustomerService::isSelfServiceModeByUrl() ? 'fa-shopping-bag' : 'fa-cart-plus'
]);
if ($isTile) {
    echo $this->element('catalog/orderedProductsHint', [
        'product' => $product,
        'orderedTotalAmount' => $product->ordered_total_amount ?? null,
    ]);
}
echo $this->element('catalog/notAvailableInfo', [
    'product' => $product,
    'stockAvailable' => $product->stock_available,
]);
echo $this->element('catalog/includeStockProductsInOrdersWithDeliveryRhythmInfoText', [
    'showInfoText' => $isStockProductOrderPossible,
    'keyword' => OrderCustomerService::isSelfServiceModeByUrl() ? $product->ProductIdentifier : null
]);

if ($showProductPrice && !$isTile) {
    echo $pricePerUnitInfoText;
}
echo $this->element('catalog/quantityInUnitsInputFieldForSelfService', [
    'pricePerUnitEnabled' => $product->unit_product->price_per_unit_enabled,
    'unitName' => $product->unit_product->name,
]);

echo '</div>';

$unityStrings = [];
if ($product->unity != '') {
    $unityStrings[] = $product->unity;
}
if (!$isAmountBasedOnQuantityInUnitsIncludingSelfServiceCheck) {
    $unitString = $this->PricePerUnit->getQuantityInUnits($product->unit_product->price_per_unit_enabled, $product->unit_product->quantity_in_units, $product->unit_product->name);
    if ($unitString != '') {
        $unityStrings[] = $unitString;
    }   
}
if (!empty($unityStrings)) {
    if ($isTile) {
        // Kachel: nur der Wert, ohne Beschriftung "Einheit:"
        echo '<div class="unity"><span class="value">' . join(', ', $unityStrings).'</span></div>';
    } else {
        echo '<div class="unity">'.__('Unit').': <span class="value">' . join(', ', $unityStrings).'</span></div>';
    }
}