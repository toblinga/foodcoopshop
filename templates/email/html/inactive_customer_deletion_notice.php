<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Ankündigung der Löschung eines inaktiven Kundenkontos (InactiveCustomerService).
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
use Cake\Core\Configure;

$dateFormat = $this->MyTime->getI18Format('DateLong2');
$loginUrl = Configure::read('App.fullBaseUrl') . $this->Slug->getLogin();
$years = intdiv((int)$afterMonths, 12);
if ($afterMonths % 12 !== 0) {
    $period = __('Inactive_customers_{0}_months', [$afterMonths]);
} elseif ($years === 1) {
    $period = __('Inactive_customers_one_year');
} else {
    $period = __('Inactive_customers_{0}_years', [$years]);
}
?>
<?php echo $this->element('email/tableHead'); ?>
<tbody>

    <?php echo $this->element('email/greeting', ['data' => $data]); ?>

    <tr>
        <td>

            <p>
                <?php
                if ($lastOrder !== null) {
                    echo __('Inactive_customers_notice_last_order_{0}_{1}', [
                        Configure::read('appDb.FCS_APP_NAME'),
                        '<b>' . $lastOrder->i18nFormat($dateFormat) . '</b>',
                    ]);
                } else {
                    echo __('Inactive_customers_notice_no_order_{0}_{1}', [
                        Configure::read('appDb.FCS_APP_NAME'),
                        '<b>' . $registered->i18nFormat($dateFormat) . '</b>',
                    ]);
                }
                ?>
            </p>

            <p>
                <?php echo __('Inactive_customers_notice_policy_{0}_{1}', [
                    $period,
                    '<b>' . $deleteFrom->i18nFormat($dateFormat) . '</b>',
                ]); ?>
            </p>

            <?php if (!empty($accountDisabled)) { ?>
                <?php // deaktivierte Konten können sich nicht anmelden: um Antwort bitten, Admin aktiviert das Konto wieder ?>
                <p><?php echo __('Inactive_customers_notice_keep_account_disabled_{0}', [
                    '<b>' . $deleteFrom->i18nFormat($dateFormat) . '</b>',
                ]); ?></p>
            <?php } else { ?>
                <p>
                    <?php echo __('Inactive_customers_notice_keep_account'); ?><br />
                    <a href="<?php echo $loginUrl; ?>"><?php echo $loginUrl; ?></a>
                </p>
            <?php } ?>

            <p><?php echo __('Inactive_customers_notice_nothing_to_do'); ?></p>

            <p><?php echo __('Inactive_customers_notice_retention'); ?></p>

            <?php if (!empty($hasNewsletterSubscription)) { ?>
                <p><?php echo __('Inactive_customers_notice_newsletter_unaffected'); ?></p>
            <?php } ?>

            <p><?php echo __('Inactive_customers_notice_questions'); ?></p>

        </td>
    </tr>

</tbody>
<?php echo $this->element('email/tableFoot'); ?>
