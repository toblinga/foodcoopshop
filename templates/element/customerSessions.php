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

/**
 * Sitzungsuebersicht im Profil. Erwartet $sessions = list<array{entity, current}>.
 * Zeigt nur Zeitpunkte, Anmeldeweg und gekuerzte Geraetebeschreibung, keine IP-Adressen.
 * Alle Aktionen sind POST-Requests und pruefen im Controller das eigene id_customer.
 */
$sessions = $sessions ?? [];
$otherSessionsCount = 0;
foreach ($sessions as $item) {
    if (!$item['current']) {
        $otherSessionsCount++;
    }
}
?>
<div class="customer-sessions">
    <h2><?php echo __('Session_overview_title'); ?></h2>

    <?php if (empty($sessions)) { ?>
        <p><?php echo __('Session_overview_none'); ?></p>
    <?php } else { ?>
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th><?php echo __('Session_overview_created'); ?></th>
                        <th><?php echo __('Session_overview_last_seen'); ?></th>
                        <th><?php echo __('Session_overview_method'); ?></th>
                        <th><?php echo __('Session_overview_device'); ?></th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($sessions as $item) {
                        $session = $item['entity'];
                        $deviceText = (string) $session->get('user_agent_short');
                        if ($deviceText === '') {
                            $deviceText = __('Session_overview_unknown_device');
                        }
                        $methodText = $session->get('login_method') === 'otp'
                            ? __('Session_overview_method_otp')
                            : __('Session_overview_method_password');
                        ?>
                        <tr<?php echo $item['current'] ? ' class="current-session"' : ''; ?>>
                            <td data-label="<?php echo h(__('Session_overview_created')); ?>"><?php echo $session->get('created')->i18nFormat('dd.MM.yyyy HH:mm'); ?></td>
                            <td data-label="<?php echo h(__('Session_overview_last_seen')); ?>"><?php echo $session->get('last_seen')->i18nFormat('dd.MM.yyyy HH:mm'); ?></td>
                            <td data-label="<?php echo h(__('Session_overview_method')); ?>"><?php echo h($methodText); ?></td>
                            <td data-label="<?php echo h(__('Session_overview_device')); ?>">
                                <div>
                                    <?php echo h($deviceText); ?>
                                    <?php if ($item['current']) { ?>
                                        <strong>(<?php echo __('Session_overview_current'); ?>)</strong>
                                    <?php } ?>
                                </div>
                            </td>
                            <td class="action">
                                <?php
                                    echo $this->Form->postLink(
                                        __('Session_overview_end'),
                                        $this->Url->build([
                                            'controller' => 'Customers',
                                            'action' => 'revokeOwnCustomerSession',
                                            (int) $session->get('id'),
                                            'plugin' => false,
                                            'prefix' => false,
                                        ]),
                                        ['class' => 'btn btn-outline-light btn-sm'],
                                    );
                                ?>
                            </td>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>
    <?php } ?>

    <div class="sc"></div>
    <?php
        if ($otherSessionsCount > 0) {
            echo $this->Form->postLink(
                __('Session_overview_end_others'),
                $this->Url->build(['controller' => 'Customers', 'action' => 'revokeOtherOwnCustomerSessions', 'plugin' => false, 'prefix' => false]),
                ['class' => 'btn btn-outline-light'],
            );
            echo ' ';
        }
        echo $this->Form->postLink(
            __('Session_overview_end_all'),
            $this->Url->build(['controller' => 'Customers', 'action' => 'revokeAllOwnCustomerSessions', 'plugin' => false, 'prefix' => false]),
            ['class' => 'btn btn-outline-light'],
        );
    ?>
</div>
