<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Einmal-Codes fuer den Login per E-Mail.
 * Gespeichert wird nur ein HMAC-Hash des Codes (kein Klartext).
 * - attempts: Anzahl falscher Eingaben (Abbruch ab 5)
 * - used: Code wurde verbraucht oder durch einen neueren Code ersetzt
 */
class CreateLoginOtps extends BaseMigration
{
    public function up(): void
    {
        $this->table('fcs_login_otps', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'integer', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('id_customer', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('code_hash', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('expires', 'datetime', ['null' => false])
            ->addColumn('attempts', 'smallinteger', ['null' => false, 'default' => 0])
            ->addColumn('used', 'boolean', ['null' => false, 'default' => false])
            ->addColumn('created', 'datetime', ['null' => false])
            ->addIndex(['id_customer', 'created'], ['name' => 'idx_login_otps_customer_created'])
            ->create();
    }

    public function down(): void
    {
        $this->table('fcs_login_otps')->drop()->save();
    }
}
