<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Scaleway Transactional Email als Mailweg (FCS_MAIL_TRANSPORT = tem, SMTP-Schnittstelle von Scaleway):
 * - FCS_TEM_SMTP_HOST: leer = smtp.tem.scaleway.com
 * - FCS_TEM_SMTP_PORT: 587 (STARTTLS), 465 (implizites TLS), 2587 (STARTTLS) oder 2465 (implizites TLS)
 * - FCS_TEM_SMTP_USERNAME: Projekt-ID aus der Scaleway-Konsole
 * - FCS_TEM_SMTP_PASSWORD: API-Secret-Key (wird verschlüsselt gespeichert, wie FCS_SES_SMTP_PASSWORD)
 *
 * Der Mailweg-Schalter FCS_MAIL_TRANSPORT (Wert "tem") wird im Dropdown über ConfigurationHelper angeboten,
 * der Wert selbst ist eine Textzeile und braucht keine Migration.
 *
 * Die Zeilen werden nur angelegt, wenn es sie noch nicht gibt (mehrfaches Ausführen ist sicher).
 */
class AddConfigurationTem extends BaseMigration
{
    /**
     * @return array<int, array{0: string, 1: string, 2: string, 3: int}>
     */
    private function getRows(): array
    {
        return [
            ['FCS_TEM_SMTP_HOST', '', 'text', 3430],
            ['FCS_TEM_SMTP_PORT', '587', 'number', 3431],
            ['FCS_TEM_SMTP_USERNAME', '', 'text', 3432],
            ['FCS_TEM_SMTP_PASSWORD', '', 'text', 3433],
        ];
    }

    public function up(): void
    {
        foreach ($this->getRows() as $row) {
            $this->execute(
                'INSERT INTO fcs_configuration (name, active, value, type, position)
                 SELECT ?, 1, ?, ?, ? FROM DUAL
                 WHERE NOT EXISTS (SELECT 1 FROM fcs_configuration WHERE name = ?)',
                [$row[0], $row[1], $row[2], $row[3], $row[0]],
            );
        }
    }

    public function down(): void
    {
        $names = array_map(fn(array $row): string => $row[0], $this->getRows());
        $quoted = implode(',', array_map(fn(string $name): string => "'" . $name . "'", $names));
        $this->execute('DELETE FROM fcs_configuration WHERE name IN (' . $quoted . ')');
    }
}
