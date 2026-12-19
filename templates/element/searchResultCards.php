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
 * Kacheln der Suche, gleiche Darstellung wie auf den Seiten der Hersteller, Rezepte und Blog-Beiträge.
 *
 * $type: manufacturers, recipes oder blog-posts
 */
if ($type == 'manufacturers') {
    echo '<div class="manufacturers-wrapper">';
    foreach ($items as $manufacturer) {
        echo $this->element('manufacturerCard', [
            'manufacturer' => $manufacturer,
            'imageLinksToDetail' => true,
            'compactTile' => true,
        ]);
    }
    echo '</div>';
} elseif ($type == 'recipes') {
    echo '<div class="recipes-grid">';
    foreach ($items as $recipe) {
        echo $this->element('recipeCard', [
            'recipe' => $recipe,
        ]);
    }
    echo '</div>';
} else {
    echo $this->element('blogPosts', [
        'blogPosts' => $items,
        'useCarousel' => false,
    ]);
}
