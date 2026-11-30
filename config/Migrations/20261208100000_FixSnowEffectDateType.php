<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Die Zeitraum-Einstellungen des Schneeeffekts wurden mit dem Typ "date" angelegt.
 * Das Einstellungsformular kennt diesen Typ nicht und zeigt dann keine Eingabe.
 * Der Typ wird auf "text" gesetzt (Format JJJJ-MM-TT, leer = keine Begrenzung).
 */
class FixSnowEffectDateType extends BaseMigration
{
    public function up(): void
    {
        $this->execute("UPDATE fcs_configuration SET type = 'text' WHERE name IN ('FCS_SNOW_EFFECT_FROM', 'FCS_SNOW_EFFECT_TO') AND type = 'date'");
    }

    public function down(): void
    {
        $this->execute("UPDATE fcs_configuration SET type = 'date' WHERE name IN ('FCS_SNOW_EFFECT_FROM', 'FCS_SNOW_EFFECT_TO')");
    }
}
