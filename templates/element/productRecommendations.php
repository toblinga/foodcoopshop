<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Block "Das könnte dir auch schmecken" (Produktdetailseite und Warenkorb, siehe ProductRecommendationService).
 * Angezeigt werden nur Bild, Name, Preis und In-den-Warenkorb. Die Begründung (zusammen gekauft, eigene Historie,
 * gerade beliebt) bestimmt nur die Auswahl und Reihenfolge, sie wird nicht angezeigt.
 *
 * @var \App\View\AppView $this
 * @var list<array{reason: string, product: object, count: int}> $recommendations
 * @var string|null $class optional, zusätzliche CSS-Klasse
 * @var bool|null $showBadges optional (Standard: true), alle Abzeichen am Bild; false: nur das Rabatt-Abzeichen
 */

if (empty($recommendations)) {
    return;
}

echo $this->element('productSlider', [
    'heading' => __('Product_recommendation_block_title'),
    'products' => array_map(fn(array $recommendation) => $recommendation['product'], $recommendations),
    'class' => trim('product-recommendations ' . ($class ?? '')),
    'showBadges' => $showBadges ?? true,
]);
