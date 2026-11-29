<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Sitzungsversion pro Konto. Wird bei jeder Passwortaenderung erhoeht (CustomersTable::beforeSave),
 * angemeldete Sitzungen mit alter Version werden abgemeldet.
 */
class AddSessionVersionToCustomer extends BaseMigration
{
    public function up(): void
    {
        $this->table('fcs_customer')
            ->addColumn('session_version', 'integer', ['signed' => false, 'null' => false, 'default' => 0])
            ->update();
    }

    public function down(): void
    {
        $this->table('fcs_customer')
            ->removeColumn('session_version')
            ->update();
    }
}
