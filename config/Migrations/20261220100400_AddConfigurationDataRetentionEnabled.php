<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Hauptschalter der Löschfristen: FCS_DATA_RETENTION_ENABLED (boolean, Standard 0 = aus).
 *
 * Solange aus, löscht der Cronjob DataRetention nichts (weder Aktionsprotokoll, DB-Sicherungen, Protokolldateien,
 * Newsletter-Anmeldungen und -Zustellstatus noch inaktive Konten) und verschickt keine Ankündigungen. Er läuft trotzdem
 * und protokolliert, was beim Einschalten gelöscht würde. Nach der Migration wird also nichts automatisch gelöscht.
 *
 * Die Zeile wird nur angelegt, wenn es sie noch nicht gibt (mehrfaches Ausführen ist sicher).
 */
class AddConfigurationDataRetentionEnabled extends BaseMigration
{
    public function up(): void
    {
        $this->execute(
            'INSERT INTO fcs_configuration (name, active, value, type, position)
             SELECT ?, 1, ?, ?, ? FROM DUAL
             WHERE NOT EXISTS (SELECT 1 FROM fcs_configuration WHERE name = ?)',
            ['FCS_DATA_RETENTION_ENABLED', '0', 'boolean', 3425, 'FCS_DATA_RETENTION_ENABLED'],
        );
    }

    public function down(): void
    {
        $this->execute("DELETE FROM fcs_configuration WHERE name = 'FCS_DATA_RETENTION_ENABLED'");
    }
}
