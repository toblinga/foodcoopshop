<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 1.0.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @author        Mario Rothauer <office@foodcoopshop.com>
 * @copyright     Copyright (c) Mario Rothauer, https://www.rothauer-it.com
 * @link          https://www.foodcoopshop.com
 */
use Cake\Core\Configure;
use App\Services\OrderCustomerService;

/**
 * Ein Hersteller in einer Liste (Herstellerseite, Suche).
 *
 * $imageLinksToDetail: Klick auf das Logo öffnet den Hersteller statt des großen Bildes (Suche)
 */
$imageLinksToDetail = $imageLinksToDetail ?? false;

/**
 * $compactTile: einfache Kachel für die Suche (Bild, Name, Anzahl Produkte); ganze Kachel ist ein Link
 */
$compactTile = $compactTile ?? false;
if ($compactTile) {
    // großes Herstellerbild, wenn vorhanden; sonst das mittlere
    $compactSrc = $this->Html->getManufacturerImageSrc($manufacturer->id_manufacturer, 'large');
    if (!$this->Html->largeImageExists($compactSrc)) {
        $compactSrc = $this->Html->getManufacturerImageSrc($manufacturer->id_manufacturer, 'medium');
    }
    $compactProductCount = (int) ($manufacturer->product_count ?? 0);
    $compactCountLabel = $compactProductCount . ($compactProductCount === 1 ? ' Produkt' : ' Produkte');
    echo '<div class="manufacturer-wrapper manufacturer-tile">';
        echo '<a class="manufacturer-tile-link" href="' . h($this->Slug->getManufacturerDetail($manufacturer->id_manufacturer, $manufacturer->name)) . '">';
            echo '<div class="c1">';
                echo $this->Html->responsiveImage($compactSrc, $this->Html->getResponsiveImageData(\App\Services\ResponsiveImageService::TYPE_MANUFACTURER, (int) $manufacturer->id_manufacturer), [
                    'lazy' => 'lazysizes',
                    'sizes' => 'auto',
                    'alt' => html_entity_decode(strip_tags((string) $manufacturer->name)),
                ]);
            echo '</div>';
            echo '<div class="c2">';
                echo '<span class="manufacturer-tile-name">' . h(html_entity_decode(strip_tags((string) $manufacturer->name))) . '</span>';
                echo '<span class="manufacturer-tile-count">' . h($compactCountLabel) . '</span>';
            echo '</div>';
        echo '</a>';
    echo '</div>';
    return;
}

echo '<div class="manufacturer-wrapper">';

    echo '<div class="c1">';
        $srcLargeImage = $this->Html->getManufacturerImageSrc($manufacturer->id_manufacturer, 'large');
        $manufacturerSrcsetData = $this->Html->getResponsiveImageData(\App\Services\ResponsiveImageService::TYPE_MANUFACTURER, (int) $manufacturer->id_manufacturer);
        $largeImageExists = $this->Html->largeImageExists($srcLargeImage);
        if ($imageLinksToDetail) {
            echo '<a href="' . h($this->Slug->getManufacturerDetail($manufacturer->id_manufacturer, $manufacturer->name)) . '">';
        } elseif ($largeImageExists) {
            echo '<a class="open-with-modal" href="javascript:void(0);" data-modal-title="' . h($manufacturer->name) . '" data-modal-image="'.$srcLargeImage.'"' . $this->Html->getModalImageSrcsetAttributes($manufacturerSrcsetData) . '>';
        }
        echo $this->Html->responsiveImage($this->Html->getManufacturerImageSrc($manufacturer->id_manufacturer, 'medium'), $manufacturerSrcsetData, [
            'lazy' => 'lazysizes',
            'sizes' => 'auto',
            'alt' => html_entity_decode(strip_tags((string) $manufacturer->name)),
        ]);
        if ($imageLinksToDetail || $largeImageExists) {
            echo '</a>';
        }
    echo '</div>';

    echo '<div class="c2">';
        echo '<h4>'.$this->Html->link(
            $manufacturer->name,
            $this->Slug->getManufacturerDetail($manufacturer->id_manufacturer, $manufacturer->name),
            ['escape' => false]
        ).'</h4>';
        echo $manufacturer->short_description;

        if (!OrderCustomerService::isOrderForDifferentCustomerMode() && !OrderCustomerService::isSelfServiceModeByUrl()) {
            $manufacturerNoDeliveryDaysString = $this->Html->getManufacturerNoDeliveryDaysString($manufacturer, false, 5);
            if ($manufacturerNoDeliveryDaysString != '') {
                echo '<h2 class="info">'.__('Delivery_break') . ': ' . $manufacturerNoDeliveryDaysString.'</h2>';
            }
        }

    echo '</div>';

    echo '<div class="c3">';
        $manufacturerDetailLinkName  = __('Show_manufacturer_profile');
        if (Configure::read('appDb.FCS_SHOW_PRODUCTS_FOR_GUESTS') || $identity !== null) {
            $manufacturerDetailLinkName = __('Show_products');
        }
        echo $this->Html->link(
            $manufacturerDetailLinkName . ($identity !== null || Configure::read('appDb.FCS_SHOW_PRODUCTS_FOR_GUESTS') ? ' (' . $manufacturer->product_count .')' : ''),
            $this->Slug->getManufacturerDetail($manufacturer->id_manufacturer, $manufacturer->name),
            ['class' => 'btn btn-outline-light']
        );
        if ($identity !== null && !empty($manufacturer->customer) && !Configure::read('appDb.FCS_PURCHASE_PRICE_ENABLED')) {
            echo '<i>' . __('Contact_person') . ':<br />' . $manufacturer->customer->name_without_manufacturer_check . '</i>';
        }
    echo '</div>';

echo '</div>';
