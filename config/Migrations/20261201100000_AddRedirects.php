<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Weiterleitungen alter URLs auf neue Adressen (404-Fallback).
 * Die Daten (Zuordnung alt -> neu) sind Instanzdaten und werden per `bin/cake redirects import` eingelesen,
 * nicht im Repository gepflegt.
 */
class AddRedirects extends BaseMigration
{
    public function up(): void
    {
        $this->table('fcs_redirects', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'integer', ['identity' => true, 'signed' => false, 'null' => false])
            // Pfad ohne Query-String, ohne abschließenden Slash, beginnt mit "/"
            ->addColumn('source_path', 'string', ['limit' => 255, 'null' => false])
            // Pfad (beginnt mit "/") oder absolute https-URL
            ->addColumn('target_path', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('status_code', 'smallinteger', ['null' => false, 'default' => 301])
            ->addColumn('created', 'datetime', ['null' => false])
            ->addColumn('modified', 'datetime', ['null' => false])
            ->addIndex(['source_path'], ['name' => 'uq_redirects_source_path', 'unique' => true])
            ->create();
    }

    public function down(): void
    {
        $this->table('fcs_redirects')->drop()->save();
    }
}
