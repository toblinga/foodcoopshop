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
use App\Model\Entity\MailLog;
use Cake\Core\Configure;

$this->element('addScript', ['script' => Configure::read('app.jsNamespace') . '.Admin.init();']);
echo $this->element('MailLogs/style');
$dateFormat = $this->Time->getI18Format('DateNTimeLongWithSecs');
?>
<div id="mailLogs">
    <div class="filter-container ml-filter">
        <?php echo $this->Form->create(null, ['type' => 'get', 'url' => $this->Slug->getMailLogs()]); ?>
            <h1><?php echo $title_for_layout; ?></h1>
            <?php
            echo $this->Form->control('q', ['label' => '', 'placeholder' => __('Mail_log_search_placeholder'), 'value' => $q, 'type' => 'search']);
            echo $this->Form->control('status', ['label' => '', 'empty' => __('Mail_log_all_states'), 'options' => $statusLabels, 'value' => $status]);
            echo $this->Form->control('type', ['label' => '', 'empty' => __('Mail_log_all_types'), 'options' => $typeOptions, 'value' => $type]);
            echo $this->Form->control('sesEvent', ['label' => '', 'empty' => __('Mail_log_ses_feedback'), 'options' => $sesEventLabels, 'value' => $sesEvent]);
            echo $this->Form->button(__('Search'), ['class' => 'btn btn-outline-light']);
            ?>
        <?php echo $this->Form->end(); ?>
    </div>

    <p class="ml-hint">
        <?php
        if ($retentionHours > 0) {
            echo __('Mail_log_retention_info_{0}', [$retentionHours]);
        } else {
            echo __('Mail_log_disabled_info');
        }
        echo ' ' . $this->Html->link(__('Mail_log_change_setting'), $this->Slug->getConfigurationEdit('FCS_MAIL_LOG_RETENTION_HOURS'));
        ?>
    </p>

<?php
$this->Paginator->setPaginated($mailLogs);
echo '<table class="list ml-responsive no-clone-last-row">';
echo '<tr class="sort">';
echo '<th>' . __('Date') . '</th>';
echo '<th>' . __('Mail_log_recipient') . '</th>';
echo '<th class="stretch">' . __('Mail_log_subject') . '</th>';
echo '<th>' . __('Mail_log_type') . '</th>';
echo '<th>' . __('Status') . '</th>';
echo '</tr>';
$i = 0;
foreach ($mailLogs as $mailLog) {
    /** @var MailLog $mailLog */
    $i++;
    $detailUrl = $this->Slug->getMailLogDetail($mailLog->id);
    $customerName = '';
    $customer = $mailLog->get('_matchingData')['Customers'] ?? null;
    if ($customer !== null && $customer->id_customer !== null) {
        $customerName = trim($customer->firstname . ' ' . $customer->lastname);
    }
    $recipients = (string)$mailLog->to_emails;
    echo '<tr class="data">';
    echo '<td class="ml-date">' . h($mailLog->created->i18nFormat($dateFormat)) . '</td>';
    echo '<td class="ml-recipients">' . h($recipients);
    if ($customerName !== '') {
        echo '<br /><small><i class="fas fa-user"></i> ' . h($customerName) . '</small>';
    }
    echo '</td>';
    echo '<td>' . $this->Html->link((string)$mailLog->subject !== '' ? (string)$mailLog->subject : __('Mail_log_no_subject'), $detailUrl) . '</td>';
    echo '<td>' . h(MailLog::getTypeLabel($mailLog->mail_type)) . '</td>';
    echo '<td><span class="ml-badge ' . h($mailLog->status) . '">' . h($statusLabels[$mailLog->status] ?? $mailLog->status) . '</span>';
    if ($mailLog->attempts > 1) {
        echo ' <small>(' . __('Mail_log_{0}_attempts', [$mailLog->attempts]) . ')</small>';
    }
    $mailSesEvents = $sesEvents[(string)$mailLog->transport_message_id] ?? [];
    if (!empty($mailSesEvents)) {
        echo '<span class="ml-ses-markers">';
        foreach (MailLog::summarizeSesEvents($mailSesEvents) as $sesType => $sesCount) {
            echo '<span class="ml-badge ' . h(MailLog::getSesEventClass($sesType)) . '" title="' . h(__('Mail_log_ses_feedback')) . '">'
                . h(MailLog::getSesEventLabel($sesType)) . ($sesCount > 1 ? ' ×' . $sesCount : '') . '</span>';
        }
        echo '</span>';
    }
    echo '</td>';
    echo '</tr>';
}
if ($i === 0) {
    echo '<tr><td colspan="5">' . __('Mail_log_no_entries_found') . '</td></tr>';
}
echo '<tr><td colspan="5"><b>' . $i . '</b> ' . __('Mail_log_of') . ' ' . $this->Paginator->counter('{{count}}') . ' ' . __('Mail_log_entries');
if ($this->Paginator->hasPage(2)) {
    echo ' <ul class="ml-pages">' . $this->Paginator->prev('‹ ' . __('Mail_log_previous')) . $this->Paginator->numbers() . $this->Paginator->next(__('Mail_log_next') . ' ›') . '</ul>';
}
echo '</td></tr>';
echo '</table>';
?>
</div>
