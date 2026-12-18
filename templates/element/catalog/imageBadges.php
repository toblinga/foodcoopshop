<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Abzeichen am Produktbild: links oben untereinander "Beliebt", "Neu" und Rabatt.
 * Rechts oben bleibt frei (Platz für das Favoriten-Herz). Im Warenkorb-Slider nur das Rabatt-Abzeichen (onlyDiscountBadge).
 * Die Abzeichen fangen keine Klicks ab, damit das Bild weiter anklickbar bleibt (außer "Neu" als Link).
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 *
 * @var \App\View\AppView $this
 * @var object $product mit CatalogService::prepareProducts() aufbereitet
 * @var bool $showIsNewBadgeAsLink
 * @var bool $onlyDiscountBadge ohne "Beliebt" und "Neu"
 * @var bool $showOfflineBadge nur für Admin/Superadmin in der Suche, wenn das Produkt offline ist
 */

use App\Services\ProductDiscountService;

$badges = [];
$onlyDiscountBadge = !empty($onlyDiscountBadge);

if (!empty($showOfflineBadge)) {
    $badges[] = '<span class="image-badge image-badge-offline">offline</span>';
}

if (!$onlyDiscountBadge && !empty($product->is_popular)) {
    $badges[] = '<span class="image-badge image-badge-popular">' . __('Popular_badge') . '</span>';
}

if (!$onlyDiscountBadge && !empty($product->is_new)) {
    if (!empty($showIsNewBadgeAsLink)) {
        $badges[] = '<a href="' . $this->Slug->getNewProducts() . '" class="image-badge image-badge-new" title="' . h(__('New')) . '">' . __('New') . '</a>';
    } else {
        $badges[] = '<span class="image-badge image-badge-new">' . __('New') . '</span>';
    }
}

if (!empty($product->discount)) {
    $discountLabel = ProductDiscountService::formatPercentLabel($product->discount['percent']);
    $badges[] = '<span class="image-badge discount-badge" title="' . h(__('Discount_badge_title_{0}', [$discountLabel])) . '">' . $discountLabel . '</span>';
}

if ($badges === []) {
    return;
}

echo '<div class="image-badges">' . join('', $badges) . '</div>';
