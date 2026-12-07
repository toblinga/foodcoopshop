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
 * Massenaktion "Online-Zeitraum für markierte Produkte" (gleiche Rechte wie "Status ändern").
 */

if (empty($products)) {
    return false;
}

echo '<a id="editOnlinePeriodForSelectedProducts" class="dropdown-item" href="javascript:void(0);"><i class="fa-fw far fa-clock"></i> ' . __('Edit_online_period_for_selected_products') . '</a>';
