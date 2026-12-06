<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Cronjob CleanupMailLogs (täglich): löscht Einträge des Mail-Protokolls nach Ablauf der Aufbewahrungsfrist.
 * Die Zeile wird nur angelegt, wenn es sie noch nicht gibt (mehrfaches Ausführen ist sicher).
 */
class AddCronjobCleanupMailLogs extends BaseMigration
{
    public function up(): void
    {
        $this->execute(
            'INSERT INTO fcs_cronjobs (name, time_interval, day_of_month, weekday, not_before_time, active)
             SELECT ?, ?, NULL, NULL, ?, 1 FROM DUAL
             WHERE NOT EXISTS (SELECT 1 FROM fcs_cronjobs WHERE name = ?)',
            ['CleanupMailLogs', 'day', '03:40:00', 'CleanupMailLogs'],
        );
    }

    public function down(): void
    {
        $this->execute("DELETE FROM fcs_cronjobs WHERE name = 'CleanupMailLogs'");
    }
}
