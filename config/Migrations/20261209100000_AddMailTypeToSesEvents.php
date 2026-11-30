<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Mailtyp je Rueckmeldung: newsletter, bestellbestaetigung, bestellerinnerung.
 * Kommt aus der SES-Markierung (mail_type) der urspruenglichen Mail. Alte Eintraege bleiben ohne Typ.
 */
class AddMailTypeToSesEvents extends BaseMigration
{
    public function up(): void
    {
        $this->table('fcs_ses_events')
            ->addColumn('mail_type', 'string', ['limit' => 32, 'null' => true, 'default' => null])
            ->update();
    }

    public function down(): void
    {
        $this->table('fcs_ses_events')->removeColumn('mail_type')->update();
    }
}
