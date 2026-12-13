<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Favoriten der Kunden: ein Eintrag je Kunde und Produkt (gilt für alle Varianten des Produkts).
 * - created: Zeitpunkt, zu dem das Produkt als Favorit markiert wurde
 * Beim Löschen eines Kunden (CustomerDeletionService) oder Produkts (DeleteTrait) werden die Einträge mitgelöscht.
 */
class CreateCustomerFavorites extends BaseMigration
{
    public function up(): void
    {
        $this->table('fcs_customer_favorites', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'integer', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('customer_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('product_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('created', 'datetime', ['null' => false])
            ->addIndex(['customer_id', 'product_id'], ['name' => 'uniq_customer_favorites_customer_product', 'unique' => true])
            ->addIndex(['product_id'], ['name' => 'idx_customer_favorites_product'])
            ->create();
    }

    public function down(): void
    {
        $this->table('fcs_customer_favorites')->drop()->save();
    }
}
