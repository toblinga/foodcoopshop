<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Cronjob DeactivateExpiredProducts (täglich ab 00:05): setzt Produkte, deren Online-Zeitraum abgelaufen ist,
 * auf offline und leert den Zeitraum. Ein "online von", das erreicht ist, wird geleert.
 * 00:05, weil der Bestellschluss eines Abholtags (Komfort-Knopf "nur nächster Bestelltag") um 23:59:59 endet.
 * Die Zeile wird nur angelegt, wenn es sie noch nicht gibt (mehrfaches Ausführen ist sicher).
 */
class AddCronjobDeactivateExpiredProducts extends BaseMigration
{
    public function up(): void
    {
        $this->execute(
            'INSERT INTO fcs_cronjobs (name, time_interval, day_of_month, weekday, not_before_time, active)
             SELECT ?, ?, NULL, NULL, ?, 1 FROM DUAL
             WHERE NOT EXISTS (SELECT 1 FROM fcs_cronjobs WHERE name = ?)',
            ['DeactivateExpiredProducts', 'day', '00:05:00', 'DeactivateExpiredProducts'],
        );
    }

    public function down(): void
    {
        $this->execute("DELETE FROM fcs_cronjobs WHERE name = 'DeactivateExpiredProducts'");
    }
}
