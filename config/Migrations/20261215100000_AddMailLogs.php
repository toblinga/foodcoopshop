<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Mail-Protokoll: jede Mail, die die FCS verschickt (Queue, Newsletter, direkte Mails), mit Inhalt und Status.
 *
 * - fcs_mail_logs: eine Zeile je Mail (Empfänger, Betreff, Inhalt, Status, Message-IDs)
 * - Zustellmeldungen von SES stehen in fcs_ses_events. Zuordnung: fcs_mail_logs.transport_message_id
 *   = fcs_ses_events.ses_message_id (siehe 20261215100300_AddSesMessageIdToSesEvents). Sie gehören
 *   nicht zur Aufbewahrungsfrist des Mail-Protokolls und werden mit ihm nicht gelöscht.
 * Cronjob CleanupMailLogs: siehe 20261215100200_AddCronjobCleanupMailLogs.
 *
 * Einstellung FCS_MAIL_LOG_RETENTION_HOURS: siehe 20261215100100_AddConfigurationMailLogRetention.
 */
class AddMailLogs extends BaseMigration
{
    public function up(): void
    {
        $this->table('fcs_mail_logs', ['id' => false, 'primary_key' => ['id'], 'encoding' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('id', 'integer', ['identity' => true, 'signed' => false, 'null' => false])
            // queued | sent | failed
            ->addColumn('status', 'string', ['limit' => 16, 'null' => false, 'default' => 'queued'])
            // Mailvorlage (z. B. order_successful) bzw. Markierung (newsletter, database_backup)
            ->addColumn('mail_type', 'string', ['limit' => 100, 'null' => true, 'default' => null])
            ->addColumn('from_email', 'string', ['limit' => 255, 'null' => true, 'default' => null])
            ->addColumn('to_emails', 'text', ['null' => true, 'default' => null])
            ->addColumn('cc_emails', 'text', ['null' => true, 'default' => null])
            ->addColumn('bcc_emails', 'text', ['null' => true, 'default' => null])
            ->addColumn('customer_id', 'integer', ['signed' => false, 'null' => true, 'default' => null])
            ->addColumn('subject', 'string', ['limit' => 500, 'null' => true, 'default' => null])
            ->addColumn('body_html', 'text', ['limit' => 16777215, 'null' => true, 'default' => null])
            ->addColumn('body_text', 'text', ['limit' => 16777215, 'null' => true, 'default' => null])
            // JSON: [{"name": "...", "size": 123, "mimetype": "..."}], keine Binärdaten
            ->addColumn('attachments', 'text', ['null' => true, 'default' => null])
            // Mailweg (default, relay, ses)
            ->addColumn('transport', 'string', ['limit' => 32, 'null' => true, 'default' => null])
            // Message-ID-Header der Mail
            ->addColumn('message_id', 'string', ['limit' => 255, 'null' => true, 'default' => null])
            // ID beim Mailweg, z. B. SES-Message-ID aus der SMTP-Antwort "250 Ok <id>"
            ->addColumn('transport_message_id', 'string', ['limit' => 255, 'null' => true, 'default' => null])
            ->addColumn('transport_response', 'text', ['null' => true, 'default' => null])
            ->addColumn('error_message', 'text', ['null' => true, 'default' => null])
            ->addColumn('attempts', 'integer', ['signed' => false, 'null' => false, 'default' => 0])
            ->addColumn('queued_job_id', 'integer', ['signed' => false, 'null' => true, 'default' => null])
            ->addColumn('queued_at', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('sent_at', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('failed_at', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('created', 'datetime', ['null' => false])
            ->addColumn('modified', 'datetime', ['null' => false])
            ->addIndex(['created'], ['name' => 'idx_mail_logs_created'])
            ->addIndex(['customer_id'], ['name' => 'idx_mail_logs_customer'])
            ->addIndex(['queued_job_id'], ['name' => 'idx_mail_logs_queued_job'])
            ->addIndex(['message_id'], ['name' => 'idx_mail_logs_message_id'])
            ->addIndex(['transport_message_id'], ['name' => 'idx_mail_logs_transport_message_id'])
            ->addIndex(['status'], ['name' => 'idx_mail_logs_status'])
            ->create();
    }

    public function down(): void
    {
        $this->table('fcs_mail_logs')->drop()->save();
    }
}
