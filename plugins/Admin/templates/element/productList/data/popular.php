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
 * Spalte "Beliebt" in der Produktliste: manuelle Markierung mit Zeitraum (Bearbeiten-Knopf öffnet den Dialog),
 * dazu der Hinweis, wenn die Auswertung "Gerade beliebt" das Produkt liefert.
 *
 * @var list<int> $analysisProductIds
 */

use App\Services\PopularProductService;
use App\Services\ProductDiscountService;
use Cake\Core\Configure;

if (!$showPopular) {
    return;
}

echo '<td class="popular">';
if (!empty($product->product_attributes) || isset($product->product_attributes)) {

    $status = PopularProductService::getManualStatus($product);
    $popularFrom = ProductDiscountService::toDate($product->popular_from ?? null);
    $popularTo = ProductDiscountService::toDate($product->popular_to ?? null);
    $dateFormat = Configure::read('app.timeHelper')->getI18Format('DateLong2');
    $isAnalysisPopular = in_array((int) $product->id_product, $analysisProductIds ?? [], true);

    echo '<div class="table-cell-wrapper">';
    echo $this->Html->link(
        '<i class="fas fa-chart-line ok"></i>',
        'javascript:void(0);',
        [
            'class' => 'btn btn-outline-light product-popular-edit-button',
            'title' => __('Edit_popular'),
            'escape' => false,
            'data-popular' => $status != 'none' ? '1' : '0',
            'data-from' => $popularFrom?->format('Y-m-d') ?? '',
            'data-to' => $popularTo?->format('Y-m-d') ?? '',
        ]
    );

    if ($status != 'none' || $isAnalysisPopular) {
        $statusLabels = [
            'active' => __('Popular_status_active'),
            'planned' => __('Popular_status_planned'),
            'expired' => __('Popular_status_expired'),
            'none' => '',
        ];
        echo '<span class="popular-info popular-status-' . $status . '">';
            if ($status != 'none') {
                echo '<span class="popular-label" title="' . h($statusLabels[$status]) . '">' . __('Popular_badge') . '</span>';
                $period = [];
                if ($popularFrom !== null) {
                    $period[] = __('Discount_from_short') . ' ' . $popularFrom->i18nFormat($dateFormat);
                }
                if ($popularTo !== null) {
                    $period[] = __('Discount_until_short') . ' ' . $popularTo->i18nFormat($dateFormat);
                }
                if (!empty($period)) {
                    echo '<br /><small>' . join(' ', $period) . '</small>';
                }
                if ($status != 'active') {
                    echo '<br /><small class="popular-status">' . $statusLabels[$status] . '</small>';
                }
            }
            if ($isAnalysisPopular) {
                echo ($status != 'none' ? '<br />' : '') . '<small class="popular-analysis">' . __('Popular_by_analysis') . '</small>';
            }
        echo '</span>';
    }
    echo '</div>';
}
echo '</td>';
