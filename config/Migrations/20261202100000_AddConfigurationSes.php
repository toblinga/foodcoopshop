<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Amazon SES als Mailweg (FCS_MAIL_TRANSPORT = ses, SMTP-Schnittstelle von SES):
 * - FCS_SES_REGION: AWS-Region, z. B. eu-central-1
 * - FCS_SES_SMTP_HOST: leer = email-smtp.<Region>.amazonaws.com
 * - FCS_SES_SMTP_PORT: 587 (STARTTLS), 465 (implizites TLS) oder 25
 * - FCS_SES_TLS: tls (STARTTLS) | ssl (implizit) | none
 * - FCS_SES_SMTP_USERNAME / FCS_SES_SMTP_PASSWORD: SMTP-Zugangsdaten aus der SES-Konsole
 *
 * Die Zeilen werden nur angelegt, wenn es sie noch nicht gibt (mehrfaches Ausführen ist sicher).
 */
class AddConfigurationSes extends BaseMigration
{
    /**
     * @return array<int, array{0: string, 1: string, 2: string, 3: int}>
     */
    private function getRows(): array
    {
        return [
            ['FCS_SES_REGION', 'eu-central-1', 'text', 3407],
            ['FCS_SES_SMTP_HOST', '', 'text', 3408],
            ['FCS_SES_SMTP_PORT', '587', 'number', 3409],
            ['FCS_SES_TLS', 'tls', 'dropdown', 3411],
            ['FCS_SES_SMTP_USERNAME', '', 'text', 3412],
            ['FCS_SES_SMTP_PASSWORD', '', 'text', 3413],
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
