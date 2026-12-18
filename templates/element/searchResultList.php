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
 * Trefferliste der Suche als Kacheln. Ohne $limit (null) werden alle Treffer angezeigt.
 * Mit $limit: die ersten $limit Treffer sofort, der Rest auf derselben Seite zum Aufklappen.
 *
 * $type: manufacturers, recipes oder blog-posts
 */
if ($limit === null) {
    echo $this->element('searchResultCards', [
        'type' => $type,
        'items' => $items,
    ]);
    return;
}

echo $this->element('searchResultCards', [
    'type' => $type,
    'items' => array_slice($items, 0, $limit),
]);

$remainingItems = array_slice($items, $limit);
if ($remainingItems === []) {
    return;
}

echo '<details class="search-more">';
    echo '<summary class="btn btn-outline-light">';
        echo '<span class="show-more">' . __('Search_show_{0}_more_results', [count($remainingItems)]) . '</span>';
        echo '<span class="show-less">' . __('Show_less') . '</span>';
    echo '</summary>';
    echo $this->element('searchResultCards', [
        'type' => $type,
        'items' => $remainingItems,
    ]);
echo '</details>';
