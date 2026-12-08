<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Cronjob DataRetention (täglich ab 03:50): Löschfristen laut Datenschutzerklärung
 * (inaktive Kund:innen nur, wenn eingeschaltet; Newsletter-Anmeldungen, Zustellstatus, Protokolldateien).
 * Die Zeile wird nur angelegt, wenn es sie noch nicht gibt (mehrfaches Ausführen ist sicher).
 */
class AddCronjobDataRetention extends BaseMigration
{
    public function up(): void
    {
        $this->execute(
            'INSERT INTO fcs_cronjobs (name, time_interval, day_of_month, weekday, not_before_time, active)
             SELECT ?, ?, NULL, NULL, ?, 1 FROM DUAL
             WHERE NOT EXISTS (SELECT 1 FROM fcs_cronjobs WHERE name = ?)',
            ['DataRetention', 'day', '03:50:00', 'DataRetention'],
        );
    }

    public function down(): void
    {
        $this->execute("DELETE FROM fcs_cronjobs WHERE name = 'DataRetention'");
    }
}
