<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Detailansicht eines Eintrags im Mail-Protokoll. Der HTML-Inhalt wird in einem iframe mit
 * sandbox="" angezeigt (keine Skripte, keine Formulare, kein Zugriff auf die Admin-Seite) und
 * einer Content-Security-Policy, die nur Bilder vom eigenen Shop lädt (keine Tracking-Pixel).
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
use App\Model\Entity\MailLog;
use Cake\Core\Configure;
use Cake\I18n\Number;

/** @var MailLog $mailLog */
$this->element('addScript', ['script' => Configure::read('app.jsNamespace') . '.Admin.init();']);
echo $this->element('MailLogs/style');
$dateFormat = $this->Time->getI18Format('DateNTimeLongWithSecs');
$formatDate = fn($date) => $date ? $date->i18nFormat($dateFormat) : '';

$ownOrigin = '';
$baseUrl = (string)Configure::read('App.fullBaseUrl');
if (preg_match('#^(https?://[^/]+)#i', $baseUrl, $matches)) {
    $ownOrigin = $matches[1];
}
$csp = "default-src 'none'; img-src " . ($ownOrigin !== '' ? $ownOrigin . ' ' : '') . "data: cid:; style-src 'unsafe-inline'; font-src " . ($ownOrigin !== '' ? $ownOrigin . ' ' : '') . "data:; base-uri 'none'; form-action 'none'";
$cspMeta = '<meta http-equiv="Content-Security-Policy" content="' . h($csp) . '">';

$rows = [
    __('Status') => '<span class="ml-badge ' . h($mailLog->status) . '">' . h($statusLabels[$mailLog->status] ?? $mailLog->status) . '</span>'
        . ($mailLog->attempts > 0 ? ' <small>(' . __('Mail_log_{0}_attempts', [$mailLog->attempts]) . ')</small>' : ''),
    __('Mail_log_type') => h(MailLog::getTypeLabel($mailLog->mail_type)) . ($mailLog->mail_type ? ' <small>(' . h($mailLog->mail_type) . ')</small>' : ''),
    __('Mail_log_created') => h($formatDate($mailLog->created)),
    __('Mail_log_queued_at') => h($formatDate($mailLog->queued_at)),
    __('Mail_log_sent_at') => h($formatDate($mailLog->sent_at)),
    __('Mail_log_failed_at') => h($formatDate($mailLog->failed_at)),
    __('Mail_log_sender') => h((string)$mailLog->from_email),
    __('Mail_log_recipient') => '<span class="ml-recipients">' . h((string)$mailLog->to_emails) . '</span>',
    'Cc' => '<span class="ml-recipients">' . h((string)$mailLog->cc_emails) . '</span>',
    'Bcc' => '<span class="ml-recipients">' . h((string)$mailLog->bcc_emails) . '</span>',
    __('Mail_log_user') => $mailLog->customer
        ? $this->Html->link(trim($mailLog->customer->firstname . ' ' . $mailLog->customer->lastname), $this->Slug->getCustomerEdit($mailLog->customer->id_customer))
        : '',
    __('Mail_log_subject') => h((string)$mailLog->subject),
    __('Mail_log_transport') => h((string)$mailLog->transport),
    'Message-ID' => h((string)$mailLog->message_id),
    __('Mail_log_transport_message_id') => h((string)$mailLog->transport_message_id),
    __('Mail_log_transport_response') => $mailLog->transport_response ? '<pre>' . h($mailLog->transport_response) . '</pre>' : '',
    ($mailLog->status === MailLog::STATUS_SENT ? __('Mail_log_last_failed_attempt') : __('Mail_log_error')) => $mailLog->error_message ? '<pre class="ml-error">' . h($mailLog->error_message) . '</pre>' : '',
];

$attachments = $mailLog->getAttachmentList();
if (!empty($attachments)) {
    $list = [];
    foreach ($attachments as $attachment) {
        $list[] = h($attachment['name']) . ($attachment['size'] !== null ? ' (' . Number::toReadableSize((int)$attachment['size']) . ')' : '');
    }
    $rows[__('Mail_log_attachments')] = implode('<br />', $list);
}
?>
<div id="mailLogDetail">
    <div class="filter-container">
        <h1><?php echo $title_for_layout; ?></h1>
        <div class="right">
            <?php echo $this->Html->link('<i class="fas fa-arrow-left"></i> ' . __('Mail_log_back_to_list'), $this->Slug->getMailLogs(), ['class' => 'btn btn-outline-light', 'escape' => false]); ?>
        </div>
    </div>

    <table class="ml-meta">
        <?php foreach ($rows as $label => $value) {
            if ($value === '' || $value === '<span class="ml-recipients"></span>') {
                continue;
            } ?>
            <tr><th><?php echo h($label); ?></th><td><?php echo $value; ?></td></tr>
        <?php } ?>
    </table>

    <h2 style="margin-top:20px;"><?php echo __('Mail_log_ses_feedback'); ?></h2>
    <?php if (empty($sesEvents)) { ?>
        <p class="ml-hint"><?php echo (string)$mailLog->transport_message_id === '' ? __('Mail_log_ses_no_message_id') : __('Mail_log_ses_none_yet'); ?></p>
    <?php } else { ?>
        <table class="ml-meta ml-ses">
            <?php foreach ($sesEvents as $sesEvent) {
                $sesType = (string)$sesEvent->get('type');
                $sesAt = $sesEvent->get('event_at') ?? $sesEvent->get('created');
                ?>
                <tr>
                    <th><?php echo h($formatDate($sesAt)); ?></th>
                    <td>
                        <span class="ml-badge <?php echo h(MailLog::getSesEventClass($sesType)); ?>"><?php echo h(MailLog::getSesEventLabel($sesType)); ?></span>
                        <?php if ($sesEvent->get('sub_type')) { ?> <small>(<?php echo h((string)$sesEvent->get('sub_type')); ?>)</small><?php } ?>
                        <span class="ml-recipients"><?php echo h((string)$sesEvent->get('email')); ?></span>
                        <?php if ($sesEvent->get('diagnostic')) { ?><pre class="<?php echo MailLog::getSesEventClass($sesType) === 'ses-ok' ? '' : 'ml-error'; ?>"><?php echo h((string)$sesEvent->get('diagnostic')); ?></pre><?php } ?>
                    </td>
                </tr>
            <?php } ?>
        </table>
    <?php } ?>

    <h2 style="margin-top:20px;"><?php echo __('Mail_log_content'); ?></h2>
    <p class="ml-hint"><?php echo __('Mail_log_content_hint'); ?></p>
    <div class="ml-switch">
        <?php
        if ((string)$mailLog->body_html !== '') {
            echo $this->Html->link(__('Mail_log_show_html'), $this->Slug->getMailLogDetail($mailLog->id) . '?show=html', ['class' => 'btn btn-outline-light' . ($show === 'html' ? ' active' : '')]);
        }
        if ((string)$mailLog->body_text !== '' || (string)$mailLog->body_html !== '') {
            echo $this->Html->link(__('Mail_log_show_text'), $this->Slug->getMailLogDetail($mailLog->id) . '?show=text', ['class' => 'btn btn-outline-light' . ($show === 'text' ? ' active' : '')]);
        }
        ?>
    </div>
    <?php
    if ($show === 'html' && (string)$mailLog->body_html !== '') {
        echo '<iframe class="ml-frame" title="' . h(__('Mail_log_content')) . '" sandbox="" referrerpolicy="no-referrer" loading="lazy" srcdoc="' . h($cspMeta . $mailLog->body_html) . '"></iframe>';
    } else {
        $text = (string)$mailLog->body_text;
        if ($text === '') {
            // reine HTML-Mail: Textfassung aus dem HTML ableiten (nur Anzeige)
            $text = (string)preg_replace('/<(head|style|script)\b[^>]*>.*?<\/\1>/is', '', (string)$mailLog->body_html);
            $text = (string)preg_replace('/<(br|\/p|\/tr|\/h[1-6]|\/li|\/div)[^>]*>/i', "\n", $text);
            $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = trim((string)preg_replace("/\n[ \t]*\n[\s]*/", "\n\n", $text));
            if ($text !== '') {
                echo '<p class="ml-hint">' . __('Mail_log_text_derived_from_html') . '</p>';
            }
        }
        echo '<pre class="ml-text">' . h($text !== '' ? $text : __('Mail_log_no_content')) . '</pre>';
    }
    ?>
</div>
