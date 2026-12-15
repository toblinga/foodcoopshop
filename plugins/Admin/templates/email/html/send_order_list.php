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

?>
<?php echo $this->element('email/tableHead'); ?>
<tbody>

    <tr>
        <td>

            <p><?php echo __('Hello'); ?>,</p>

            <p><?php echo __('Please_find_attached_our_order_for_{0}', [$pickupDayFormatted]); ?></p>

            <p><?php echo __('Please_confirm_the_order_briefly.'); ?></p>

            <p>
                <?php echo __('Thank_you_and_kind_regards'); ?><br />
                <?php echo h(Configure::read('appDb.FCS_ORDER_LIST_EMAIL_SENDER_NAME') ?: Configure::read('appDb.FCS_APP_NAME')); ?>
            </p>

        </td>

    </tr>

</tbody>
<?php echo $this->element('email/tableFoot'); ?>
