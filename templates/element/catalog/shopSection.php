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
 */

/**
 * Abschnitt auf /shop ("Deine Favoriten", "Im Angebot", "Beliebt"): Überschrift, Produkte wie in einer Produktliste
 * und optional ein Link auf die ganze Liste.
 *
 * @var array{title: string, products: list<\App\Model\Entity\Product>, showAllLabel: string|null, showAllUrl: string|null} $section
 * @var bool $isTileView
 */

echo '<section class="shop-section">';

    echo '<h2 class="shop-section-heading">' . h($section['title']) . '</h2>';

    echo '<div class="products-wrapper' . ($isTileView ? ' kacheln' : '') . '">';
        foreach ($section['products'] as $product) {
            echo $this->element('catalog/product', [
                'product' => $product,
                'showProductDetailLink' => true,
                'showManufacturerDetailLink' => true,
                'showIsNewBadgeAsLink' => true,
                'isTile' => $isTileView,
            ],
            [
                'cache' => [
                    'key' => $this->Html->buildElementProductCacheKey($product, $identity, $this->request) . ($isTileView ? '_tile' : ''),
                ],
            ]
            );
        }
    echo '</div>';

    if ($section['showAllUrl'] !== null) {
        echo '<div class="shop-section-link">';
            echo $this->Html->link((string) $section['showAllLabel'], $section['showAllUrl'], ['class' => 'btn btn-outline-light']);
        echo '</div>';
    }

echo '</section>';
