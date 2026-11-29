<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Sitzungsübersicht im Profil: ein Eintrag pro Anmeldung.
 * - session_key: HMAC-Hash des zufaelligen Sitzungs-Tokens (Cookie FCS_SESSION), nie der Klartext
 * - login_method: password | otp
 * - user_agent_short: gekuerzte Geraetebeschreibung, keine IP-Adresse
 * - revoked: 1 = von Benutzer beendet oder durch Passwortwechsel / "alle beenden" ungueltig
 */
class CreateCustomerSessions extends BaseMigration
{
    public function up(): void
    {
        $this->table('fcs_customer_sessions', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'integer', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('id_customer', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('session_key', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('login_method', 'string', ['limit' => 16, 'null' => false])
            ->addColumn('created', 'datetime', ['null' => false])
            ->addColumn('last_seen', 'datetime', ['null' => false])
            ->addColumn('user_agent_short', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('revoked', 'boolean', ['null' => false, 'default' => false])
            ->addIndex(['id_customer', 'revoked'], ['name' => 'idx_customer_sessions_customer_revoked'])
            ->addIndex(['session_key'], ['name' => 'idx_customer_sessions_session_key'])
            ->create();
    }

    public function down(): void
    {
        $this->table('fcs_customer_sessions')->drop()->save();
    }
}
