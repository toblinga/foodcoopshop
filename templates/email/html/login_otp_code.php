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
?>
<?php echo $this->element('email/tableHead'); ?>
    <tbody>

        <?php echo $this->element('email/greeting', ['data' => $customer]); ?>

        <tr>
            <td>

                <p><?php echo __('Your_one_time_code_is'); ?>:</p>
                <p style="font-size: 24px; font-weight: bold; letter-spacing: 4px;"><?php echo h($code); ?></p>
                <p><?php echo __('Code_valid_for_{0}_minutes', [$validityMinutes]); ?></p>

            </td>

        </tr>

    </tbody>
<?php echo $this->element('email/tableFoot'); ?>
