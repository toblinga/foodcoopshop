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
 * Spalte "Aktion" in der Produktliste: Rabatt in Prozent mit Zeitraum, Bearbeiten-Knopf öffnet den Dialog.
 */

use App\Services\ProductDiscountService;
use Cake\Core\Configure;

if (!$showDiscount) {
    return;
}

echo '<td class="discount">';
if (!empty($product->product_attributes) || isset($product->product_attributes)) {

    $percent = ($product->discount_percent ?? null) !== null ? (float) $product->discount_percent : null;
    $status = ProductDiscountService::getStatus($product);
    $discountFrom = ProductDiscountService::toDate($product->discount_from ?? null);
    $discountTo = ProductDiscountService::toDate($product->discount_to ?? null);
    $dateFormat = Configure::read('app.timeHelper')->getI18Format('DateLong2');

    echo '<div class="table-cell-wrapper">';
    echo $this->Html->link(
        '<i class="fas fa-percent ok"></i>',
        'javascript:void(0);',
        [
            'class' => 'btn btn-outline-light product-discount-edit-button',
            'title' => __('Edit_discount'),
            'escape' => false,
            'data-percent' => $percent !== null ? $this->Number->formatAsDecimal($percent, 2, true) : '',
            'data-from' => $discountFrom?->format('Y-m-d') ?? '',
            'data-to' => $discountTo?->format('Y-m-d') ?? '',
        ]
    );

    if ($percent !== null && $status != 'none') {
        $statusLabels = [
            'active' => __('Discount_status_active'),
            'planned' => __('Discount_status_planned'),
            'expired' => __('Discount_status_expired'),
        ];
        echo '<span class="discount-info discount-status-' . $status . '" title="' . h($statusLabels[$status]) . '">';
            echo '<span class="discount-percent">' . ProductDiscountService::formatPercentLabel($percent) . '</span>';
            $period = [];
            if ($discountFrom !== null) {
                $period[] = __('Discount_from_short') . ' ' . $discountFrom->i18nFormat($dateFormat);
            }
            if ($discountTo !== null) {
                $period[] = __('Discount_until_short') . ' ' . $discountTo->i18nFormat($dateFormat);
            }
            if (!empty($period)) {
                echo '<br /><small>' . join(' ', $period) . '</small>';
            }
            if ($status != 'active') {
                echo '<br /><small class="discount-status">' . $statusLabels[$status] . '</small>';
            }
        echo '</span>';
    }
    echo '</div>';
}
echo '</td>';
