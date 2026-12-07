<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Meldung an die Shop-Adresse: gesperrte Löschungen bzw. Begrenzung je Lauf (InactiveCustomerService).
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
use Cake\Core\Configure;

$previewUrl = Configure::read('App.fullBaseUrl') . $this->Slug->getInactiveCustomers();
?>
<?php echo $this->element('email/tableHead'); ?>
<tbody>

    <tr>
        <td>

            <p><?php echo __('Inactive_customers_admin_report_intro_{0}_{1}', [$result['notified'], $result['deleted']]); ?></p>

            <?php if ($result['limited']) { ?>
                <p><b><?php echo __('Inactive_customers_admin_report_limited_{0}_{1}_{2}', [
                    $result['maxPerRun'],
                    $result['dueNotifications'],
                    $result['dueDeletions'],
                ]); ?></b></p>
            <?php } ?>

            <?php if (!empty($newlyBlocked)) { ?>
                <p><?php echo __('Inactive_customers_admin_report_blocked'); ?></p>
                <ul>
                    <?php foreach ($newlyBlocked as $row) { ?>
                        <li>
                            <?php echo h($row['name']); ?> (ID <?php echo (int)$row['id']; ?>):
                            <?php echo h(implode(' ', $row['blockers'])); ?>
                        </li>
                    <?php } ?>
                </ul>
            <?php } ?>

            <p>
                <?php echo __('Inactive_customers_admin_report_preview'); ?><br />
                <a href="<?php echo $previewUrl; ?>"><?php echo $previewUrl; ?></a>
            </p>

        </td>
    </tr>

</tbody>
<?php echo $this->element('email/tableFoot'); ?>
