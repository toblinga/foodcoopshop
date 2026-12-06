<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * FCS_SES_FEEDBACK_RETENTION_DAYS: wie lange SES-Rückmeldungen (Bounce, Complaint, Reject) in fcs_ses_events
 * aufbewahrt werden. Standard 30 Tage, mindestens 7 (Fenster für die Erkennung von Transient-Serien).
 * Delivery und DeliveryDelay folgen der Frist des Mail-Protokolls (FCS_MAIL_LOG_RETENTION_HOURS).
 *
 * Die Zeile wird nur angelegt, wenn es sie noch nicht gibt (mehrfaches Ausführen ist sicher).
 */
class AddConfigurationSesFeedbackRetention extends BaseMigration
{
    public function up(): void
    {
        $this->execute(
            'INSERT INTO fcs_configuration (name, active, value, type, position)
             SELECT ?, 1, ?, ?, ? FROM DUAL
             WHERE NOT EXISTS (SELECT 1 FROM fcs_configuration WHERE name = ?)',
            ['FCS_SES_FEEDBACK_RETENTION_DAYS', '30', 'number', 3415, 'FCS_SES_FEEDBACK_RETENTION_DAYS'],
        );
    }

    public function down(): void
    {
        $this->execute("DELETE FROM fcs_configuration WHERE name = 'FCS_SES_FEEDBACK_RETENTION_DAYS'");
    }
}
