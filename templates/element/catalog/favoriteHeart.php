<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */

use App\Services\FavoriteService;

/**
 * Favoriten-Herz rechts oben am Produktbild (nur für eingeloggte Kunden, Gäste sehen kein Herz).
 * Gegenstück in JavaScript: foodcoopshop.Favorite.getHeartHtml() (Warenkorb).
 *
 * @var int $productId
 * @var string|null $variant z. B. "slider" für die Karten im Produkt-Slider
 */
$identity = $this->request->getAttribute('identity');
if (!FavoriteService::isAvailableForIdentity($identity)) {
    return;
}

$isFavorite = FavoriteService::isFavoriteForCustomer((int) $identity->getId(), (int) $productId);
$classes = ['favorite-heart'];
if (!empty($variant)) {
    $classes[] = 'favorite-heart-' . $variant;
}
if ($isFavorite) {
    $classes[] = 'is-favorite';
}
$title = $isFavorite ? __('Favorites_remove') : __('Favorites_add');

echo '<button type="button" class="' . join(' ', $classes) . '" data-product-id="' . (int) $productId . '"'
    . ' aria-pressed="' . ($isFavorite ? 'true' : 'false') . '" title="' . h($title) . '" aria-label="' . h($title) . '">';
    echo '<i class="fas fa-heart favorite-heart-fill" aria-hidden="true"></i>';
    echo '<i class="far fa-heart favorite-heart-outline" aria-hidden="true"></i>';
echo '</button>';
