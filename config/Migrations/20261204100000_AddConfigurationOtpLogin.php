<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Einmal-Code-Login per E-Mail und Sitzungs-Inaktivitaet:
 * - FCS_OTP_LOGIN_ENABLED: 1 = Option "Einmal-Code per E-Mail" auf der Login-Seite anzeigen, 0 = aus
 * - FCS_OTP_VALIDITY_MINUTES: Gueltigkeit eines Codes in Minuten (Standard 10)
 * - FCS_SESSION_INACTIVITY_MINUTES: Inaktivitaet in Minuten, nach der abgemeldet wird (Standard 60, 0 = aus)
 *
 * Die Zeilen werden nur angelegt, wenn es sie noch nicht gibt (mehrfaches Ausfuehren ist sicher).
 */
class AddConfigurationOtpLogin extends BaseMigration
{
    /**
     * @return array<int, array{0: string, 1: string, 2: string, 3: int}>
     */
    private function getRows(): array
    {
        return [
            ['FCS_OTP_LOGIN_ENABLED', '1', 'number', 3420],
            ['FCS_OTP_VALIDITY_MINUTES', '10', 'number', 3421],
            ['FCS_SESSION_INACTIVITY_MINUTES', '60', 'number', 3422],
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
