<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Amazon SES Rueckkanal: Protokoll der Bounce- und Complaint-Meldungen (ueber SNS) und
 * Sperrliste fuer Newsletter-Adressen. Transaktionsmails sind davon nicht betroffen.
 */
class AddSesEvents extends BaseMigration
{
    public function up(): void
    {
        $this->table('fcs_ses_events', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'integer', ['identity' => true, 'signed' => false, 'null' => false])
            // bounce_permanent, bounce_transient, complaint
            ->addColumn('type', 'string', ['limit' => 32, 'null' => false])
            ->addColumn('email', 'string', ['limit' => 255, 'null' => false])
            // SNS-MessageId; eine Meldung kann mehrere Empfaenger betreffen, daher kein Unique-Index
            ->addColumn('raw_message_id', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('created', 'datetime', ['null' => false])
            ->addIndex(['raw_message_id'], ['name' => 'idx_ses_events_raw_message_id'])
            ->addIndex(['email'], ['name' => 'idx_ses_events_email'])
            ->create();

        // Collation wie bei den Newsletter-Tabellen, sonst scheitert der Abgleich mit der Empfaengerliste (Error 1267)
        $this->table('fcs_newsletter_suppressions', ['id' => false, 'primary_key' => ['id'], 'encoding' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('id', 'integer', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('email', 'string', ['limit' => 255, 'null' => false])
            // bounce oder complaint
            ->addColumn('reason', 'string', ['limit' => 32, 'null' => false])
            ->addColumn('created', 'datetime', ['null' => false])
            ->addIndex(['email'], ['name' => 'uq_newsletter_suppressions_email', 'unique' => true])
            ->create();
    }

    public function down(): void
    {
        $this->table('fcs_newsletter_suppressions')->drop()->save();
        $this->table('fcs_ses_events')->drop()->save();
    }
}
