<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Verschlüsselt das bereits gespeicherte SES-SMTP-Passwort (FCS_SES_SMTP_PASSWORD).
 * Bereits verschlüsselte Werte bleiben unverändert (mehrfaches Ausführen ist sicher).
 * Hinweis: Der Schlüssel ist Security.salt. Ein geänderter Salt macht den Wert unlesbar.
 */
class EncryptSesPassword extends BaseMigration
{
    public function up(): void
    {
        $row = $this->fetchRow("SELECT value FROM fcs_configuration WHERE name = 'FCS_SES_SMTP_PASSWORD'");
        if (!$row || (string)$row[0] === '') {
            return;
        }
        $stored = (string)$row[0];
        if (\App\Services\MailTransportService::decryptSecret($stored) !== $stored) {
            return; // bereits verschlüsselt
        }
        $encrypted = \App\Services\MailTransportService::encryptSecret($stored);
        // base64 enthält nur A-Z, a-z, 0-9, +, /, = und ist daher sicher in einfache Anführungszeichen einsetzbar
        $this->execute("UPDATE fcs_configuration SET value = '" . $encrypted . "' WHERE name = 'FCS_SES_SMTP_PASSWORD'");
    }

    public function down(): void
    {
        $row = $this->fetchRow("SELECT value FROM fcs_configuration WHERE name = 'FCS_SES_SMTP_PASSWORD'");
        if (!$row || (string)$row[0] === '') {
            return;
        }
        $plain = \App\Services\MailTransportService::decryptSecret((string)$row[0]);
        $this->execute("UPDATE fcs_configuration SET value = '" . addslashes($plain) . "' WHERE name = 'FCS_SES_SMTP_PASSWORD'");
    }
}
