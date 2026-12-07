<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Automatische Löschung inaktiver Kund:innen: je Konto eine Zeile mit der letzten Ankündigung.
 *
 * - notified: Ankündigung in die Mail-Warteschlange gestellt
 * - mail_sent: Ankündigung tatsächlich verschickt (Queue-Task); die Frist bis zur Löschung zählt ab hier
 * - reacted / reaction: Anmeldung ("login") oder Bestellung ("order") nach der Ankündigung; danach beginnt die
 *   Inaktivitätsfrist ab diesem Zeitpunkt neu
 * - blocked_*: Löschung war fällig, aber gesperrt (z. B. Guthaben nicht 0); gemeldet an die Shop-Adresse
 *
 * Nach der Löschung des Kontos wird die Zeile entfernt (im Aktionsprotokoll bleibt die Löschung mit Konto-ID).
 */
class AddInactiveCustomerNotices extends BaseMigration
{
    public function up(): void
    {
        if ($this->hasTable('fcs_inactive_customer_notices')) {
            return;
        }
        $this->table('fcs_inactive_customer_notices', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'integer', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('customer_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('notified', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('mail_sent', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('reacted', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('reaction', 'string', ['limit' => 20, 'null' => true, 'default' => null])
            ->addColumn('blocked_reason', 'text', ['null' => true, 'default' => null])
            ->addColumn('blocked_since', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('blocked_reported', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('created', 'datetime', ['null' => false])
            ->addColumn('modified', 'datetime', ['null' => false])
            ->addIndex(['customer_id'], ['name' => 'uq_inactive_customer_notices_customer', 'unique' => true])
            ->create();
    }

    public function down(): void
    {
        $this->table('fcs_inactive_customer_notices')->drop()->save();
    }
}
