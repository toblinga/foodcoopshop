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
 * Online-Zeitraum in der Spalte "Status" der Produktliste: Knopf (öffnet den Dialog) und Anzeige
 * "geplant ab …", "online bis …" oder "abgelaufen".
 */

use App\Services\ProductOnlinePeriodService;

$onlineFrom = ProductOnlinePeriodService::toDateTime($product->online_from ?? null);
$onlineTo = ProductOnlinePeriodService::toDateTime($product->online_to ?? null);
$status = ProductOnlinePeriodService::getStatus($product);
$hasPeriod = $onlineFrom !== null || $onlineTo !== null;

echo $this->Html->link(
    '<i class="far fa-clock' . ($hasPeriod ? ' ok' : '') . '"></i>',
    'javascript:void(0);',
    [
        'class' => 'btn btn-outline-light product-online-period-edit-button' . ($hasPeriod ? ' has-online-period' : ''),
        'title' => __('Edit_online_period'),
        'escape' => false,
        'data-from' => $onlineFrom?->format('Y-m-d\TH:i') ?? '',
        'data-to' => $onlineTo?->format('Y-m-d\TH:i') ?? '',
    ]
);

if ($status == ProductOnlinePeriodService::STATUS_NONE || $status == ProductOnlinePeriodService::STATUS_STARTED) {
    return;
}

$format = fn($dateTime) => $dateTime->format('d.m.Y H:i');
$label = match ($status) {
    ProductOnlinePeriodService::STATUS_PLANNED => __('Online_period_status_planned_from_{0}', [$format($onlineFrom)])
        . ($onlineTo !== null ? ' ' . __('Online_period_until_short_{0}', [$format($onlineTo)]) : ''),
    ProductOnlinePeriodService::STATUS_ONLINE_UNTIL => __('Online_period_status_online_until_{0}', [$format($onlineTo)]),
    ProductOnlinePeriodService::STATUS_EXPIRED => __('Online_period_status_expired_{0}', [$format($onlineTo)]),
    default => '',
};
$title = ProductOnlinePeriodService::getPeriodText($onlineFrom, $onlineTo);
if (!$product->active) {
    $title .= ' (' . __('Online_period_product_is_offline') . ')';
}

echo '<span class="online-period-info online-period-status-' . $status . (!$product->active ? ' online-period-product-offline' : '') . '" title="' . h($title) . '">';
echo h($label);
echo '</span>';
