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
 *
 * Aktion: Preis ohne Rabatt durchgestrichen neben dem Preis.
 * Bewusst ohne die Klasse "price": cart.js liest den Preis aus .price.
 */

if (empty($discount)) {
    return;
}

$originalPrice = $discount['original_gross_price'];
if (!empty($unitObject) && $unitObject->price_per_unit_enabled) {
    $originalPrice = $this->PricePerUnit->getPricePerUnit(
        $discount['original_price_incl_per_unit'],
        $unitObject->quantity_in_units,
        $unitObject->amount,
    );
}

echo '<div class="price-before-discount" title="' . h(__('Price_before_discount')) . '">';
    echo '<del>' . $this->Number->formatAsCurrency($originalPrice) . '</del>';
echo '</div>';
