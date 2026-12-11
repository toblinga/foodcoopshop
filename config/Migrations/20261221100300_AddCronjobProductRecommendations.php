<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Cronjob ProductRecommendations (täglich ab 04:20): berechnet die Tabellen für "Dazu passt" neu.
 * Die Zeile wird nur angelegt, wenn es sie noch nicht gibt (mehrfaches Ausführen ist sicher).
 */
class AddCronjobProductRecommendations extends BaseMigration
{
    public function up(): void
    {
        $this->execute(
            'INSERT INTO fcs_cronjobs (name, time_interval, day_of_month, weekday, not_before_time, active)
             SELECT ?, ?, NULL, NULL, ?, 1 FROM DUAL
             WHERE NOT EXISTS (SELECT 1 FROM fcs_cronjobs WHERE name = ?)',
            ['ProductRecommendations', 'day', '04:20:00', 'ProductRecommendations'],
        );
    }

    public function down(): void
    {
        $this->execute("DELETE FROM fcs_cronjobs WHERE name = 'ProductRecommendations'");
    }
}
