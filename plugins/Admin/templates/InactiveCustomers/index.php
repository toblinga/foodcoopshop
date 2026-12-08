<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Vorschau der automatischen Löschung inaktiver Kund:innen (ändert nichts).
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
use App\Services\DataRetention\InactiveCustomerService;
use Cake\Core\Configure;

$this->element('addScript', ['script' => Configure::read('app.jsNamespace') . '.Admin.init();']);
$dateFormat = $this->Time->getI18Format('DateLong2');
$formatDate = fn($date): string => $date !== null ? h($date->i18nFormat($dateFormat)) : '–';
$maxPerRun = $plan['maxPerRun'];
$disabled = InactiveCustomerService::countDisabled($plan);

/**
 * @param list<array<string, mixed>> $rows
 * @param array<string, string> $columns Spalten-Schlüssel => Überschrift
 */
$view = $this;
$renderTable = function (array $rows, array $columns, ?int $limit) use ($formatDate, $view): string {
    $html = '<table class="list ic-responsive no-clone-last-row no-hover">';
    $html .= '<tr class="sort">';
    foreach ($columns as $label) {
        $html .= '<th>' . h($label) . '</th>';
    }
    $html .= '</tr>';
    $i = 0;
    foreach ($rows as $row) {
        $i++;
        $later = $limit !== null && $i > $limit;
        /** @var \App\Model\Entity\InactiveCustomerNotice|null $notice */
        $notice = $row['notice'];
        $html .= '<tr class="data' . ($later ? ' ic-later' : '') . '">';
        foreach ($columns as $key => $label) {
            $value = match ($key) {
                'name' => $view->Html->link($row['name'] !== '' ? $row['name'] : '#' . $row['id'], $view->Slug->getCustomerEdit($row['id']))
                    . ' <small>(ID ' . (int)$row['id'] . ')</small>'
                    . (!$row['active'] ? ' <span class="ic-badge">' . h(__('Inactive_customers_account_disabled')) . '</span>' : '')
                    . ($later ? ' <span class="ic-badge warn">' . h(__('Inactive_customers_later_run')) . '</span>' : ''),
                'registered' => $formatDate($row['registered']),
                'lastOrder' => $row['lastOrder'] !== null ? $formatDate($row['lastOrder']) : h(__('Inactive_customers_no_order')),
                'reference' => $formatDate($row['reference']),
                'notified' => $formatDate($notice?->notified),
                'mailSent' => $notice?->notified !== null && $notice->mail_sent === null
                    ? '<span class="ic-badge warn">' . h(__('Inactive_customers_mail_not_sent_yet')) . '</span>'
                    : $formatDate($notice?->mail_sent),
                'deleteFrom' => $formatDate($row['deleteFrom']),
                'blockers' => $row['blockers'] === [] ? '–' : '<ul class="ic-reasons"><li>' . implode('</li><li>', array_map('h', $row['blockers'])) . '</li></ul>',
                default => '',
            };
            $html .= '<td data-label="' . h($label) . '">' . $value . '</td>';
        }
        $html .= '</tr>';
    }
    if ($i === 0) {
        $html .= '<tr class="data"><td colspan="' . count($columns) . '">' . h(__('Inactive_customers_none')) . '</td></tr>';
    }
    $html .= '</table>';
    return $html;
};
?>
<style>
    .ic-hint { opacity: .8; margin: 4px 0 10px; max-width: 900px; }
    .ic-box { border: 1px solid #ddd; border-radius: 4px; padding: 8px 12px; margin: 6px 0 14px; max-width: 900px; }
    .ic-box.warn { background: #fff4e0; border-color: #f0c36d; color: #5a3d00; }
    .ic-box.warn a, .ic-box.off a { color: #8a4b00; }
    .ic-box.off { background: #f4f4f4; color: #333; }
    .ic-box ul { margin: 4px 0 0 18px; padding: 0; }
    .ic-counts { display: flex; flex-wrap: wrap; gap: 8px; margin: 6px 0 12px; }
    .ic-counts a { display: inline-block; border: 1px solid #ddd; border-radius: 4px; padding: 6px 10px; text-decoration: none; }
    .ic-counts b { font-size: 18px; margin-right: 4px; }
    .ic-badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; white-space: nowrap; background: #eee; color: #333; }
    .ic-badge.warn { background: #fff4e0; color: #a86400; }
    .ic-reasons { margin: 0; padding-left: 16px; }
    #inactiveCustomers h2 { margin-top: 18px; }
    tr.ic-later td { opacity: .7; }
    @media (max-width: 767px) {
        table.list.ic-responsive, table.list.ic-responsive tbody { display: block; width: 100% !important; max-width: 100%; }
        table.list.ic-responsive tr { display: block; }
        table.list.ic-responsive tr.sort { display: none; }
        table.list.ic-responsive tr.data { border-bottom: 1px solid #ddd; padding: 6px 0; }
        table.list.ic-responsive tr.data td { display: block; border: 0; padding: 2px 6px; text-align: left; white-space: normal !important; overflow-wrap: anywhere; }
        table.list.ic-responsive tr.data td[data-label]::before { content: attr(data-label) ": "; color: #6b6b6b; font-size: 12px; }
        table.list.ic-responsive tr.data td[data-label]:first-child::before { content: ""; }
    }
</style>
<div id="inactiveCustomers">
    <div class="filter-container">
        <h1><?php echo $title_for_layout; ?></h1>
    </div>

    <?php
    $settingLink = fn(string $name): string => $view->Html->link(__('Mail_log_change_setting'), $view->Slug->getConfigurationEdit($name));
    if (!$retentionEnabled) {
        echo '<div class="ic-box warn ic-retention-off">' . __('Inactive_customers_retention_switched_off_info') . ' ' . $settingLink('FCS_DATA_RETENTION_ENABLED') . '</div>';
    }
    if ($plan['enabled']) {
        echo '<div class="ic-box">' . __('Inactive_customers_enabled_info') . ' ' . $settingLink('FCS_INACTIVE_CUSTOMER_DELETION_ENABLED') . '</div>';
    } elseif ($accountDeletionSwitchedOn) {
        echo '<div class="ic-box off">' . __('Inactive_customers_switched_on_but_retention_off_info') . ' ' . $settingLink('FCS_DATA_RETENTION_ENABLED') . '</div>';
    } else {
        echo '<div class="ic-box off">' . __('Inactive_customers_disabled_info') . ' ' . $settingLink('FCS_INACTIVE_CUSTOMER_DELETION_ENABLED') . '</div>';
    }
    ?>

    <p class="ic-hint">
        <?php
        echo __('Inactive_customers_rules_{0}_{1}_{2}_{3}', [
            $plan['afterMonths'],
            $formatDate($plan['cutoff']),
            $plan['noticeDays'],
            $maxPerRun,
        ]);
        echo ' ' . $this->Html->link(__('Configurations'), $this->Slug->getConfigurationsList());
        ?>
    </p>
    <p class="ic-hint"><?php echo __('Inactive_customers_preview_hint'); ?></p>

    <?php
    if (count($plan['toNotify']) > $maxPerRun || count($plan['toDelete']) > $maxPerRun) {
        echo '<div class="ic-box warn">' . __('Inactive_customers_limit_warning_{0}', [$maxPerRun]) . '</div>';
    }
    ?>

    <div class="ic-counts">
        <a href="#ic-delete"><b><?php echo count($plan['toDelete']); ?></b> <?php echo __('Inactive_customers_to_delete'); ?></a>
        <a href="#ic-notify"><b><?php echo count($plan['toNotify']); ?></b> <?php echo __('Inactive_customers_to_notify'); ?></a>
        <a href="#ic-blocked"><b><?php echo count($plan['blocked']); ?></b> <?php echo __('Inactive_customers_blocked'); ?></a>
        <a href="#ic-waiting"><b><?php echo count($plan['waiting']); ?></b> <?php echo __('Inactive_customers_waiting'); ?></a>
        <a href="#ic-reacted"><b><?php echo count($plan['reactions']); ?></b> <?php echo __('Inactive_customers_reacted'); ?></a>
    </div>

    <p class="ic-hint" id="ic-disabled">
        <?php echo __('Inactive_customers_deactivated_count_{0}_{1}_{2}_{3}_{4}_{5}', [
            '<b>' . $disabled['disabled'] . '</b>',
            '<b>' . $disabled['candidates'] . '</b>',
            $disabled['byKey']['toDelete'],
            $disabled['byKey']['toNotify'],
            $disabled['byKey']['blocked'],
            $disabled['byKey']['waiting'],
        ]); ?>
        <?php echo __('Inactive_customers_deactivated_info'); ?>
    </p>

    <?php if ($plan['excluded'] !== []) { ?>
        <p class="ic-hint" id="ic-excluded">
            <?php echo __('Inactive_customers_excluded_{0}_{1}_{2}_{3}', [
                '<b>' . (int)$plan['excluded']['manufacturerLogin'] . '</b>',
                '<b>' . (int)$plan['excluded']['contactPerson'] . '</b>',
                '<b>' . (int)$plan['excluded']['otherGroup'] . '</b>',
                '<b>' . (int)$plan['excluded']['other'] . '</b>',
            ]); ?>
        </p>
    <?php } ?>

    <div class="ic-box" id="ic-retention">
        <?php
        echo __('Inactive_customers_other_retention_title') . '<ul>';
        echo '<li>' . ($retention['dbBackupDays'] > 0
            ? __('Inactive_customers_retention_db_backups_{0}_{1}_{2}', [
                '<b>' . (int)$retention['dbBackups']['files'] . '</b>',
                (int)$retention['dbBackups']['total'],
                (int)$retention['dbBackupDays'],
            ])
            : h(__('Data_retention_db_backups_off')))
            . ' ' . $settingLink('FCS_DB_BACKUP_RETENTION_DAYS') . '</li>';
        echo '<li>' . ($retention['actionLogMonths'] > 0
            ? __('Inactive_customers_retention_action_logs_{0}_{1}', [
                '<b>' . (int)$retention['actionLogs'] . '</b>',
                (int)$retention['actionLogMonths'],
            ])
            : h(__('Data_retention_action_logs_off')))
            . ' ' . $settingLink('FCS_ACTION_LOG_RETENTION_MONTHS') . '</li>';
        echo '</ul>';
        ?>
    </div>

    <h2 id="ic-delete"><?php echo __('Inactive_customers_to_delete'); ?></h2>
    <p class="ic-hint"><?php echo __('Inactive_customers_to_delete_info'); ?></p>
    <?php echo $renderTable($plan['toDelete'], [
        'name' => __('Name'),
        'lastOrder' => __('Inactive_customers_last_order'),
        'notified' => __('Inactive_customers_notified'),
        'mailSent' => __('Inactive_customers_mail_sent'),
        'deleteFrom' => __('Inactive_customers_delete_from'),
    ], $maxPerRun); ?>

    <h2 id="ic-notify"><?php echo __('Inactive_customers_to_notify'); ?></h2>
    <p class="ic-hint"><?php echo __('Inactive_customers_to_notify_info'); ?></p>
    <?php echo $renderTable($plan['toNotify'], [
        'name' => __('Name'),
        'registered' => __('Inactive_customers_registered'),
        'lastOrder' => __('Inactive_customers_last_order'),
        'reference' => __('Inactive_customers_inactive_since'),
    ], $maxPerRun); ?>

    <h2 id="ic-blocked"><?php echo __('Inactive_customers_blocked'); ?></h2>
    <p class="ic-hint"><?php echo __('Inactive_customers_blocked_info'); ?></p>
    <?php echo $renderTable($plan['blocked'], [
        'name' => __('Name'),
        'lastOrder' => __('Inactive_customers_last_order'),
        'notified' => __('Inactive_customers_notified'),
        'blockers' => __('Inactive_customers_reasons'),
    ], null); ?>

    <h2 id="ic-waiting"><?php echo __('Inactive_customers_waiting'); ?></h2>
    <p class="ic-hint"><?php echo __('Inactive_customers_waiting_info'); ?></p>
    <?php echo $renderTable($plan['waiting'], [
        'name' => __('Name'),
        'notified' => __('Inactive_customers_notified'),
        'mailSent' => __('Inactive_customers_mail_sent'),
        'deleteFrom' => __('Inactive_customers_delete_from'),
        'blockers' => __('Inactive_customers_reasons'),
    ], null); ?>

    <h2 id="ic-reacted"><?php echo __('Inactive_customers_reacted'); ?></h2>
    <p class="ic-hint"><?php echo __('Inactive_customers_reacted_info'); ?></p>
    <?php echo $renderTable($plan['reactions'], [
        'name' => __('Name'),
        'notified' => __('Inactive_customers_notified'),
        'lastOrder' => __('Inactive_customers_last_order'),
    ], null); ?>
</div>
