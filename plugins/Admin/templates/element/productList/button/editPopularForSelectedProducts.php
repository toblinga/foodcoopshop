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

if (empty($products) || !($identity->isSuperadmin() || $identity->isAdmin())) {
    return false;
}

echo '<a id="editPopularForSelectedProducts" class="dropdown-item" href="javascript:void(0);"><i class="fa-fw fas fa-chart-line"></i> ' . __('Edit_popular_for_selected_products') . '</a>';
