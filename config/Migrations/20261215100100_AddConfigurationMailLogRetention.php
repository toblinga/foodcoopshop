<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * FCS_MAIL_LOG_RETENTION_HOURS: wie lange das Mail-Protokoll Einträge (mit Inhalt) aufbewahrt.
 * Standard 72 Stunden, 0 = Mail-Protokoll aus.
 *
 * Die Zeile wird nur angelegt, wenn es sie noch nicht gibt (mehrfaches Ausführen ist sicher).
 */
class AddConfigurationMailLogRetention extends BaseMigration
{
    public function up(): void
    {
        $this->execute(
            'INSERT INTO fcs_configuration (name, active, value, type, position)
             SELECT ?, 1, ?, ?, ? FROM DUAL
             WHERE NOT EXISTS (SELECT 1 FROM fcs_configuration WHERE name = ?)',
            ['FCS_MAIL_LOG_RETENTION_HOURS', '72', 'number', 3414, 'FCS_MAIL_LOG_RETENTION_HOURS'],
        );
    }

    public function down(): void
    {
        $this->execute("DELETE FROM fcs_configuration WHERE name = 'FCS_MAIL_LOG_RETENTION_HOURS'");
    }
}
