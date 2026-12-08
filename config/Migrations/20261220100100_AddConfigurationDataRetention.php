<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Einstellungen für die Löschfristen laut Datenschutzerklärung (Cronjob DataRetention):
 *
 * - FCS_INACTIVE_CUSTOMER_DELETION_ENABLED: automatische Löschung inaktiver Kund:innen, Standard AUS
 * - FCS_INACTIVE_CUSTOMER_AFTER_MONTHS: Ankündigung nach so vielen Monaten ohne Bestellung (36)
 * - FCS_INACTIVE_CUSTOMER_NOTICE_DAYS: Löschung so viele Tage nach der Ankündigung (28)
 * - FCS_INACTIVE_CUSTOMER_MAX_PER_RUN: höchstens so viele Ankündigungen bzw. Löschungen je Lauf (3, klein anfangen)
 * - FCS_NEWSLETTER_PENDING_RETENTION_DAYS: unbestätigte Newsletter-Anmeldungen (30)
 * - FCS_NEWSLETTER_DELIVERY_STATUS_RETENTION_MONTHS: Zustellstatus je Empfänger:in einer Kampagne (12)
 * - FCS_LOG_FILES_RETENTION_DAYS: Einträge in den Protokolldateien der Shop-Software (logs/*.log, 30)
 *
 * Zeilen werden nur angelegt, wenn es sie noch nicht gibt (mehrfaches Ausführen ist sicher).
 */
class AddConfigurationDataRetention extends BaseMigration
{
    private const ROWS = [
        ['FCS_INACTIVE_CUSTOMER_DELETION_ENABLED', '0', 'boolean', 3416],
        ['FCS_INACTIVE_CUSTOMER_AFTER_MONTHS', '36', 'number', 3417],
        ['FCS_INACTIVE_CUSTOMER_NOTICE_DAYS', '28', 'number', 3418],
        ['FCS_INACTIVE_CUSTOMER_MAX_PER_RUN', '3', 'number', 3419],
        ['FCS_NEWSLETTER_PENDING_RETENTION_DAYS', '30', 'number', 3420],
        ['FCS_NEWSLETTER_DELIVERY_STATUS_RETENTION_MONTHS', '12', 'number', 3421],
        ['FCS_LOG_FILES_RETENTION_DAYS', '30', 'number', 3422],
    ];

    public function up(): void
    {
        foreach (self::ROWS as [$name, $value, $type, $position]) {
            $this->execute(
                'INSERT INTO fcs_configuration (name, active, value, type, position)
                 SELECT ?, 1, ?, ?, ? FROM DUAL
                 WHERE NOT EXISTS (SELECT 1 FROM fcs_configuration WHERE name = ?)',
                [$name, $value, $type, $position, $name],
            );
        }
    }

    public function down(): void
    {
        foreach (self::ROWS as [$name]) {
            $this->execute('DELETE FROM fcs_configuration WHERE name = ?', [$name]);
        }
    }
}
