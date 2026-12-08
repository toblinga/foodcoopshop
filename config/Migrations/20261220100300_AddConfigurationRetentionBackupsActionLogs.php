<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Weitere Löschfristen für den Cronjob DataRetention:
 *
 * - FCS_DB_BACKUP_RETENTION_DAYS: Datenbank-Sicherungen in files_private/db-backups (14, 0 = aus; die jüngste bleibt immer)
 * - FCS_ACTION_LOG_RETENTION_MONTHS: Einträge im Aktionsprotokoll (24, 0 = aus)
 *
 * Außerdem: neuer Standard für FCS_INACTIVE_CUSTOMER_MAX_PER_RUN ist 3 (vorher 20). Wo die Einstellung noch auf dem
 * alten Standardwert 20 steht (nur Instanzen, die 20261220100100 schon vorher ausgeführt haben), wird sie auf 3 gesetzt.
 *
 * Zeilen werden nur angelegt, wenn es sie noch nicht gibt (mehrfaches Ausführen ist sicher).
 */
class AddConfigurationRetentionBackupsActionLogs extends BaseMigration
{
    private const ROWS = [
        ['FCS_DB_BACKUP_RETENTION_DAYS', '14', 'number', 3423],
        ['FCS_ACTION_LOG_RETENTION_MONTHS', '24', 'number', 3424],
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
        $this->execute(
            "UPDATE fcs_configuration SET value = '3' WHERE name = 'FCS_INACTIVE_CUSTOMER_MAX_PER_RUN' AND value = '20'",
        );
    }

    public function down(): void
    {
        foreach (self::ROWS as [$name]) {
            $this->execute('DELETE FROM fcs_configuration WHERE name = ?', [$name]);
        }
    }
}
