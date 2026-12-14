<?php
declare(strict_types=1);

namespace App\Model\Entity;

use App\Model\Table\SesEventsTable;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Eintrag im Mail-Protokoll (siehe App\Services\MailLog\MailLogService).
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 *
 * @property int $id
 * @property string $status
 * @property string|null $mail_type
 * @property string|null $from_email
 * @property string|null $to_emails
 * @property string|null $cc_emails
 * @property string|null $bcc_emails
 * @property int|null $customer_id
 * @property string|null $subject
 * @property string|null $body_html
 * @property string|null $body_text
 * @property string|null $attachments
 * @property string|null $transport
 * @property string|null $message_id
 * @property string|null $transport_message_id
 * @property string|null $transport_response
 * @property string|null $error_message
 * @property int $attempts
 * @property int|null $queued_job_id
 * @property \Cake\I18n\DateTime|null $queued_at
 * @property \Cake\I18n\DateTime|null $sent_at
 * @property \Cake\I18n\DateTime|null $failed_at
 * @property \Cake\I18n\DateTime $created
 * @property \Cake\I18n\DateTime $modified
 * @property \App\Model\Entity\Customer|null $customer
 */
class MailLog extends AppEntity
{

    public const STATUS_QUEUED = 'queued';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';

    public const TYPE_NEWSLETTER = 'newsletter';
    public const TYPE_DATABASE_BACKUP = 'database_backup';
    public const TYPE_OTHER = 'other';

    /**
     * @return array<string, string>
     */
    public static function getStatusLabels(): array
    {
        return [
            self::STATUS_QUEUED => __('Mail_log_status_queued'),
            self::STATUS_SENT => __('Mail_log_status_sent'),
            self::STATUS_FAILED => __('Mail_log_status_failed'),
        ];
    }

    /**
     * Bekannte Mailtypen (Mailvorlagen bzw. Markierungen) mit lesbarem Namen.
     * Unbekannte Typen werden mit ihrem technischen Namen angezeigt.
     *
     * @return array<string, string>
     */
    public static function getTypeLabels(): array
    {
        return [
            'order_successful' => __('Mail_type_order_successful'),
            'order_successful_self_service' => __('Mail_type_order_successful_self_service'),
            'instant_order_notification' => __('Mail_type_instant_order_notification'),
            'email_order_reminder' => __('Mail_type_email_order_reminder'),
            'pickup_reminder' => __('Mail_type_pickup_reminder'),
            'customer_registered_active' => __('Mail_type_customer_registered_active'),
            'customer_registered_inactive' => __('Mail_type_customer_registered_inactive'),
            'customer_registered_notification' => __('Mail_type_customer_registered_notification'),
            'customer_activated' => __('Mail_type_customer_activated'),
            'email_address_activated' => __('Mail_type_email_address_activated'),
            'new_password_request_successful' => __('Mail_type_new_password_request_successful'),
            'new_password_activation_successful' => __('Mail_type_new_password_activation_successful'),
            'send_invoice_to_customer' => __('Mail_type_send_invoice_to_customer'),
            'send_cancellation_invoice_to_customer' => __('Mail_type_send_cancellation_invoice_to_customer'),
            'send_invoice_to_manufacturer' => __('Mail_type_send_invoice_to_manufacturer'),
            'send_order_list' => __('Mail_type_send_order_list'),
            'send_delivery_note' => __('Mail_type_send_delivery_note'),
            'check_credit_balance' => __('Mail_type_check_credit_balance'),
            'payment_status_changed' => __('Mail_type_payment_status_changed'),
            'order_detail_deleted' => __('Mail_type_order_detail_deleted'),
            'order_detail_amount_changed' => __('Mail_type_order_detail_amount_changed'),
            'order_detail_quantity_changed' => __('Mail_type_order_detail_quantity_changed'),
            'order_detail_price_changed' => __('Mail_type_order_detail_price_changed'),
            'order_detail_pickup_day_changed' => __('Mail_type_order_detail_pickup_day_changed'),
            'order_detail_customer_changed' => __('Mail_type_order_detail_customer_changed'),
            'order_detail_feedback_add' => __('Mail_type_order_detail_feedback_add'),
            'order_comment_notification' => __('Mail_type_order_comment_notification'),
            'stock_available_limit_reached_notification' => __('Mail_type_stock_available_limit_reached_notification'),
            'self_service_cart_emptied' => __('Mail_type_self_service_cart_emptied'),
            'accounting_information_invoices_sent' => __('Mail_type_accounting_information_invoices_sent'),
            'credit_csv_upload_successful' => __('Mail_type_credit_csv_upload_successful'),
            'newsletter_confirmation' => __('Mail_type_newsletter_confirmation'),
            'newsletter_unsubscribe_link' => __('Mail_type_newsletter_unsubscribe_link'),
            'inactive_customer_deletion_notice' => __('Mail_type_inactive_customer_deletion_notice'),
            'inactive_customer_admin_report' => __('Mail_type_inactive_customer_admin_report'),
            self::TYPE_NEWSLETTER => __('Mail_type_newsletter'),
            'send_test_email_template' => __('Mail_type_send_test_email_template'),
            self::TYPE_DATABASE_BACKUP => __('Mail_type_database_backup'),
            'debug' => __('Mail_type_debug'),
            self::TYPE_OTHER => __('Mail_type_other'),
        ];
    }

    public static function getTypeLabel(?string $type): string
    {
        if ($type === null || $type === '') {
            return __('Mail_type_other');
        }
        return self::getTypeLabels()[$type] ?? $type;
    }

    /**
     * Lesbare Namen der SES-Meldungen (fcs_ses_events.type).
     *
     * @return array<string, string>
     */
    public static function getSesEventLabels(): array
    {
        return [
            SesEventsTable::TYPE_DELIVERY => __('Mail_log_ses_delivery'),
            SesEventsTable::TYPE_DELIVERY_DELAY => __('Mail_log_ses_delivery_delay'),
            SesEventsTable::TYPE_BOUNCE_TRANSIENT => __('Mail_log_ses_bounce_transient'),
            SesEventsTable::TYPE_BOUNCE_PERMANENT => __('Mail_log_ses_bounce_permanent'),
            SesEventsTable::TYPE_REJECT => __('Mail_log_ses_reject'),
            SesEventsTable::TYPE_COMPLAINT => __('Mail_log_ses_complaint'),
        ];
    }

    public static function getSesEventLabel(string $type): string
    {
        return self::getSesEventLabels()[$type] ?? $type;
    }

    /**
     * CSS-Klasse für die Markierung einer SES-Meldung: ok (zugestellt), warn (verzögert, vorübergehend), bad.
     */
    public static function getSesEventClass(string $type): string
    {
        return match ($type) {
            SesEventsTable::TYPE_DELIVERY => 'ses-ok',
            SesEventsTable::TYPE_DELIVERY_DELAY, SesEventsTable::TYPE_BOUNCE_TRANSIENT => 'ses-warn',
            default => 'ses-bad',
        };
    }

    /**
     * Für die Liste: je Meldungsart die Anzahl, wichtigste zuerst (Beschwerde, Bounce, Reject vor Zustellung).
     *
     * @param list<\Cake\Datasource\EntityInterface> $sesEvents
     * @return array<string, int>
     */
    public static function summarizeSesEvents(array $sesEvents): array
    {
        $order = [
            SesEventsTable::TYPE_COMPLAINT,
            SesEventsTable::TYPE_BOUNCE_PERMANENT,
            SesEventsTable::TYPE_REJECT,
            SesEventsTable::TYPE_BOUNCE_TRANSIENT,
            SesEventsTable::TYPE_DELIVERY_DELAY,
            SesEventsTable::TYPE_DELIVERY,
        ];
        $counts = [];
        foreach ($sesEvents as $event) {
            $type = (string)$event->get('type');
            $counts[$type] = ($counts[$type] ?? 0) + 1;
        }
        uksort($counts, function (string $a, string $b) use ($order): int {
            $posA = array_search($a, $order, true);
            $posB = array_search($b, $order, true);
            return ($posA === false ? 99 : $posA) <=> ($posB === false ? 99 : $posB);
        });
        return $counts;
    }

    /**
     * @return list<array{name: string, size: int|null, mimetype: string|null}>
     */
    public function getAttachmentList(): array
    {
        if (empty($this->attachments)) {
            return [];
        }
        $decoded = json_decode((string)$this->attachments, true);
        return is_array($decoded) ? array_values($decoded) : [];
    }

}
