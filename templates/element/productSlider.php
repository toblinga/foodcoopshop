<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Produkt-Slider: Überschrift, Karten nebeneinander (Desktop 4, Handy 2 sichtbar), wischen und Pfeile.
 * Verwendet auf der Produktdetailseite, im Warenkorb und für die Produkt-Blöcke der Startseite.
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 *
 * @var \App\View\AppView $this
 * @var string|null $heading optional
 * @var list<object> $products mit CatalogService::prepareProducts() aufbereitet
 * @var string|null $class optional, zusätzliche CSS-Klasse
 * @var string|null $headingClass optional, zusätzliche CSS-Klasse für die Überschrift
 * @var bool|null $showBadges optional (Standard: true), alle Abzeichen am Bild; false: nur das Rabatt-Abzeichen (im Warenkorb)
 */

use Cake\Core\Configure;

if (empty($products)) {
    return;
}

$class = trim('product-slider ' . ($class ?? ''));
$headingClass = trim('product-slider-title ' . ($headingClass ?? ''));
$showBadges = $showBadges ?? true;

$this->element('addScript', ['script' =>
    Configure::read('app.jsNamespace') . ".ProductSlider.init();"
]);
?>
<section class="<?= h($class) ?>">
    <?php if (($heading ?? '') !== '') { ?>
        <h2 class="<?= h($headingClass) ?>"><?= h($heading) ?></h2>
    <?php } ?>
    <div class="product-slider-viewport">
        <button type="button" class="product-slider-nav product-slider-prev" aria-label="<?= h(__('Product_slider_previous')) ?>">&#8249;</button>
        <div class="product-slider-track">
            <?php foreach ($products as $product) {
                echo $this->element('productSliderCard', [
                    'product' => $product,
                    'showBadges' => $showBadges,
                ]);
            } ?>
        </div>
        <button type="button" class="product-slider-nav product-slider-next" aria-label="<?= h(__('Product_slider_next')) ?>">&#8250;</button>
    </div>
</section>
