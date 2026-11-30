<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Schneeeffekt auf den oeffentlichen Seiten als Admin-Einstellungen:
 * - FCS_SNOW_EFFECT_ENABLED: Schalter (Standard: aus)
 * - FCS_SNOW_EFFECT_FROM / FCS_SNOW_EFFECT_TO: Zeitraum (Datum, leer = keine Begrenzung)
 *
 * Die Zeilen werden nur angelegt, wenn es sie noch nicht gibt (mehrfaches Ausfuehren ist sicher).
 */
class AddConfigurationSnowEffect extends BaseMigration
{
    /**
     * @return array<int, array{0: string, 1: string, 2: string, 3: int}>
     */
    private function getRows(): array
    {
        return [
            ['FCS_SNOW_EFFECT_ENABLED', '0', 'boolean', 3660],
            ['FCS_SNOW_EFFECT_FROM', '', 'date', 3670],
            ['FCS_SNOW_EFFECT_TO', '', 'date', 3680],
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
