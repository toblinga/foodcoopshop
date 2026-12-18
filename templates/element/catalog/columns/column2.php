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

use App\Services\DeliveryRhythmService;
use App\Services\EarlyOrderDeadlineService;
use App\Services\PickupDayExceptionService;
use Cake\Core\Configure;
use App\Services\OrderCustomerService;

$isTile = (bool) ($isTile ?? false);

echo '<div class="heading">';
    echo '<h4>';
    if ($showProductDetailLink) {
        $productNameUrl = $this->Slug->getProductDetail($product->id_product, $product->name);
        if (!empty($productLinksToAdmin) && $identity !== null) {
            $productNameUrl = $this->Slug->getProductAdmin($identity->isSuperadmin() ? $product->id_manufacturer : null, $product->id_product);
        }
        echo '<a class="product-name" href="'.$productNameUrl.'">'.$product->name.'</a>';
    } else {
        echo $product->name;
    }
    echo '</h4>';
echo '</div>';

echo '<div class="descriptions">';
    if ($isTile) {
        // Kurztext wird per CSS auf 2 Zeilen begrenzt; der Langtext bleibt der Produktdetailseite vorbehalten
        if ($product->description_short != '') {
            echo '<div class="t-short">' . $product->description_short . '</div>';
        }
    } else {
        if ($product->description_short != '') {
            // eigener Block, damit die Handy-Detailansicht die Kurzbeschreibung gezielt anordnen kann
            echo '<div class="description-short">' . $product->description_short . '<br /></div>';
        }
    }

    if (!$isTile && $product->description != '') {
        echo $this->Html->link(
            '<i class="fa"></i> '.__('Show_more'),
            'javascript:void(0);',
            [
                'class' => 'toggle-link',
                'title' => __('More_infos_to_product_{0}', [h($product->name)]),
                'escape' => false
            ]
            );
        echo '<div class="toggle-content description">'.$product->description.'</div>';
    }
echo '</div>';

if (!$isTile) {
    // Abholtag, Hersteller usw. als eigener Block (Handy-Detailansicht ordnet ihn unterhalb von Menge/Warenkorb an)
    echo '<div class="product-info-lines">';
}

if ($isTile) {
    echo '<div class="t-pickup">';
}

// früherer Bestellschluss, Modus "sichtbar, nicht bestellbar": Hinweis statt Abholtag
$earlyOrderDeadlineOver = !empty($product->early_order_deadline_over);
if ($earlyOrderDeadlineOver) {
    $earlyOrderDeadlineInfo = EarlyOrderDeadlineService::getInfoText($product->orderable_again_from ?? null);
    if ($isTile) {
        echo '<div class="t-pickup-line early-order-deadline-info">' . h($earlyOrderDeadlineInfo) . '</div>';
    } else {
        echo '<br /><span class="early-order-deadline-info">' . h($earlyOrderDeadlineInfo) . '</span>';
    }
} elseif ($isTile && !Configure::read('appDb.FCS_CUSTOMER_CAN_SELECT_PICKUP_DAY') && !OrderCustomerService::isOrderForDifferentCustomerMode() && !OrderCustomerService::isSelfServiceModeByUrl()) {
    // Kachel: kurze Zeile "Abholung Fr 27.11." (ohne Jahr, ohne Rhythmus-Text), Chip bei spaeterer Periode
    $tileMovedPickupDayInfo = '';
    if ($product->delivery_rhythm_type != 'individual') {
        $tileMovedPickupDayInfo = (new PickupDayExceptionService())->getMovedPickupDayInfo((string) $product->next_delivery_day);
    }
    $tileDeliveryBreak = $product->next_delivery_day == 'delivery-rhythm-triggered-delivery-break';
    $tilePickupTs = $tileDeliveryBreak ? 0 : strtotime($product->next_delivery_day);
    if (!$tileDeliveryBreak) {
        $tileNextChip = '';
        if ($tilePickupTs != (new DeliveryRhythmService())->getDeliveryDayByCurrentDay()) {
            $tileWeeksAsFloat = ($tilePickupTs - strtotime(date($this->MyTime->getI18Format('DateShortAlt')))) / 24 / 60 / 60;
            $tileFullWeeks = (int) ($tileWeeksAsFloat / 7);
            $tileDays = (int) $tileWeeksAsFloat % 7;
            // kurzer Chip: "+1 Wo" bzw. bei weniger als einer Woche "+2 Tg"
            if ($tileFullWeeks >= 1) {
                $tileNextChip = '+' . $tileFullWeeks . ' Wo';
            } elseif ($tileDays > 0) {
                $tileNextChip = '+' . $tileDays . ' Tg';
            }
        }
        $tileWeekdayName = mb_substr($this->MyTime->getWeekdayName($this->MyTime->formatAsWeekday($tilePickupTs)), 0, 2);
        echo '<div class="t-pickup-line">';
        echo '<span class="t-pickup-label">Abholung</span> <span class="pickup-day">' . h($tileWeekdayName) . ' ' . date('d.m.', $tilePickupTs) . '</span>';
        if ($tileNextChip != '') {
            echo ' <span class="t-next-chip">' . h($tileNextChip) . '</span>';
        }
        echo '</div>';
    }

    // "Bestellbar bis" wird in der Kachel bewusst nicht ausgegeben
    if ($tileMovedPickupDayInfo != '') {
        echo '<span class="pickup-day-exception-info">' . h($tileMovedPickupDayInfo) . '</span>';
    }
} elseif (!Configure::read('appDb.FCS_CUSTOMER_CAN_SELECT_PICKUP_DAY')) {

    $movedPickupDayInfo = '';
    if (!OrderCustomerService::isOrderForDifferentCustomerMode() && !OrderCustomerService::isSelfServiceModeByUrl() && $product->delivery_rhythm_type != 'individual') {
        $movedPickupDayInfo = (new PickupDayExceptionService())->getMovedPickupDayInfo((string) $product->next_delivery_day);
    }

    if (!OrderCustomerService::isOrderForDifferentCustomerMode() && !($product->manufacturer->stock_management_enabled && $product->is_stock_product)) {

        $lastOrderDay = (new DeliveryRhythmService())->getLastOrderDay(
            $product->next_delivery_day,
            $product->delivery_rhythm_type,
            $product->delivery_rhythm_send_order_list_weekday,
            $product->delivery_rhythm_order_possible_until,
        );

        if ((!($product->delivery_rhythm_type == 'week'
            && $product->delivery_rhythm_count == 1
            && (new DeliveryRhythmService())->getSendOrderListsWeekday() == $product->delivery_rhythm_send_order_list_weekday
            ) || $movedPickupDayInfo != '')
            && $lastOrderDay != ''
            ) {
                echo '<span class="last-order-day">';
                echo '<br />' . __('Order_possible_until') . ': ' . $this->Time->getDateFormattedWithWeekday(strtotime($lastOrderDay));
                echo '</span>';
            }

    }

    if (!OrderCustomerService::isSelfServiceModeByUrl()) {
        echo '<br />'.__('Pickup_day').': ';
    }
    echo '<span class="pickup-day">';
    if (OrderCustomerService::isOrderForDifferentCustomerMode()) {
        $pickupDayDetailText = __('Instant_order');
    } else {
        $pickupDayDetailText = $this->Html->getDeliveryRhythmString(
            $product->is_stock_product && $product->manufacturer->stock_management_enabled,
            $product->delivery_rhythm_type,
            $product->delivery_rhythm_count,
        );
    }
    if ($product->next_delivery_day != 'delivery-rhythm-triggered-delivery-break') {
        echo $this->Time->getDateFormattedWithWeekday(strtotime($product->next_delivery_day));
    }
    echo '</span>';
    if (!OrderCustomerService::isSelfServiceModeByUrl()) {
        echo ' (' . $pickupDayDetailText . ')';
    }
    if (!OrderCustomerService::isSelfServiceModeByUrl() && !OrderCustomerService::isOrderForDifferentCustomerMode()) {
        if (
            $product->next_delivery_day != 'delivery-rhythm-triggered-delivery-break'
            && strtotime($product->next_delivery_day) != (new DeliveryRhythmService())->getDeliveryDayByCurrentDay()
            ) {
                $weeksAsFloat = (strtotime($product->next_delivery_day) - strtotime(date($this->MyTime->getI18Format('DateShortAlt')))) / 24/60/60;
                $fullWeeks = (int) ($weeksAsFloat / 7);
                $days = (int) $weeksAsFloat % 7;
                if ($days == 0) {
                    echo ' - <b>'. __('{0,plural,=1{1_week} other{#_weeks}}', [$fullWeeks]) . '</b>';
                } else {
                    echo ' - <b>'. __('{0,plural,=1{1_week} other{#_weeks}} {1,plural,=1{and_1_day} other{and_#_days}}', [$fullWeeks, $days]) . '</b>';
                }
            }
    }
    if ($movedPickupDayInfo != '') {
        echo '<span class="pickup-day-exception-info">' . h($movedPickupDayInfo) . '</span>';
    }
}

if ($isTile) {
    echo '</div>';
    echo '<div class="t-mfr">';
}

if (Configure::read('app.showManufacturerListAndDetailPage')) {
    // in der Kachel nur der Herstellername (als Link), ohne Beschriftung und Umbruch
    if (!$isTile) {
        echo '<br />'.__('Manufacturer').': ';
    }
    if ($showManufacturerDetailLink) {
        echo $this->Html->link(
            $product->manufacturer->name,
            $this->Slug->getManufacturerDetail($product->id_manufacturer, $product->manufacturer->name),
            [
                'escape' => false
            ]
            );
    } else {
        echo $product->manufacturer->name;
    }
}

if (!OrderCustomerService::isOrderForDifferentCustomerMode()) {
    if ($identity !== null) {
        if ($identity->isSuperadmin() || ($identity->isManufacturer() && $product->id_manufacturer == $identity->getManufacturerId())) {
            echo $this->Html->link(
                '<i class="fas fa-pencil-alt"></i>',
                $this->Slug->getProductAdmin(($identity->isSuperadmin() ? $product->id_manufacturer : null), $product->id_product),
                [
                    'class' => 'btn btn-outline-light edit-shortcut-button',
                    'title' => __('Edit'),
                    'escape' => false
                ]
                );
        }
    }
}

if (!$isTile) {
    echo '</div>';
}

if ($isTile) {
    echo '</div>';
}
