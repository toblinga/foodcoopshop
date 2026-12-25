<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Anmeldeschutz der öffentlichen Newsletter-Anmeldung (Admin: Newsletter > Anmeldeschutz):
 *
 * - fcs_newsletter_ip_rules: gesperrte (list = block) und ausdrücklich erlaubte (list = allow) IP-Bereiche, IPv4 und
 *   IPv6, als CIDR mit Binärgrenzen (VARBINARY(4) bzw. VARBINARY(16), wie inet_pton)
 * - fcs_newsletter_country_ranges: Länderzuordnung der IP-Bereiche aus der RIPE-Delegationsdatei
 *   (bin/cake newsletter update_country_ranges, Cronjob NewsletterCountryRanges monatlich)
 * - fcs_newsletter_protection_settings: Einstellungen der Admin-Seite (überschreiben app.newsletterSignupProtection)
 *   und Stand der Länderdaten
 * - fcs_newsletter_captcha_used: schon verwendete ALTCHA-Lösungen (Schutz gegen Wiederverwendung) bis zum Ablauf
 *
 * Gespeichert werden nur Bereiche, Ländercodes und Hashwerte, keine personenbezogenen Daten.
 */
class AddNewsletterSignupProtection extends BaseMigration
{
    public function up(): void
    {
        $this->execute("CREATE TABLE IF NOT EXISTS fcs_newsletter_ip_rules (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            list VARCHAR(10) NOT NULL DEFAULT 'block',
            cidr VARCHAR(49) NOT NULL,
            ip_version TINYINT UNSIGNED NOT NULL,
            range_start VARBINARY(16) NOT NULL,
            range_end VARBINARY(16) NOT NULL,
            note VARCHAR(255) NULL DEFAULT NULL,
            created_by INT UNSIGNED NULL DEFAULT NULL,
            modified_by INT UNSIGNED NULL DEFAULT NULL,
            created DATETIME NOT NULL,
            modified DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY idx_newsletter_ip_rules_lookup (list, ip_version, range_start, range_end)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->execute("CREATE TABLE IF NOT EXISTS fcs_newsletter_country_ranges (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            ip_version TINYINT UNSIGNED NOT NULL,
            range_start VARBINARY(16) NOT NULL,
            range_end VARBINARY(16) NOT NULL,
            country_code CHAR(2) NOT NULL,
            PRIMARY KEY (id),
            KEY idx_newsletter_country_ranges_start (ip_version, range_start)
        ) ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin");

        $this->execute("CREATE TABLE IF NOT EXISTS fcs_newsletter_protection_settings (
            setting VARCHAR(64) NOT NULL,
            value VARCHAR(1000) NULL DEFAULT NULL,
            modified_by INT UNSIGNED NULL DEFAULT NULL,
            modified DATETIME NOT NULL,
            PRIMARY KEY (setting)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->execute("CREATE TABLE IF NOT EXISTS fcs_newsletter_captcha_used (
            challenge CHAR(64) NOT NULL,
            expires DATETIME NOT NULL,
            PRIMARY KEY (challenge),
            KEY idx_newsletter_captcha_used_expires (expires)
        ) ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin");

        // Cronjob: Länderdaten monatlich (am 3., ab 04:40) aus der RIPE-Delegationsdatei aktualisieren
        $this->execute(
            'INSERT INTO fcs_cronjobs (name, time_interval, day_of_month, weekday, not_before_time, active)
             SELECT ?, ?, ?, NULL, ?, 1 FROM DUAL
             WHERE NOT EXISTS (SELECT 1 FROM fcs_cronjobs WHERE name = ?)',
            ['NewsletterCountryRanges', 'month', 3, '04:40:00', 'NewsletterCountryRanges'],
        );
    }

    public function down(): void
    {
        $this->execute("DELETE FROM fcs_cronjobs WHERE name = 'NewsletterCountryRanges'");
        $this->execute('DROP TABLE IF EXISTS fcs_newsletter_captcha_used');
        $this->execute('DROP TABLE IF EXISTS fcs_newsletter_protection_settings');
        $this->execute('DROP TABLE IF EXISTS fcs_newsletter_country_ranges');
        $this->execute('DROP TABLE IF EXISTS fcs_newsletter_ip_rules');
    }
}
