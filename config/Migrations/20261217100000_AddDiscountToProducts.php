<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Aktion mit Rabatt in Prozent je Produkt (gilt für alle Varianten des Produkts).
 *
 * - discount_percent: Rabatt in Prozent (0 < x < 100), NULL = keine Aktion
 * - discount_from / discount_to: optionaler Zeitraum (Tage, jeweils einschließlich). NULL = offen.
 * Ob eine Aktion gerade gilt, entscheidet die Abfrage zum Zeitpunkt der Bestellung, kein Cronjob.
 */
class AddDiscountToProducts extends BaseMigration
{
    public function change(): void
    {
        $this->table('fcs_product')
            ->addColumn('discount_percent', 'decimal', [
                'default' => null,
                'null' => true,
                'precision' => 5,
                'scale' => 2,
                'signed' => false,
            ])
            ->addColumn('discount_from', 'date', [
                'default' => null,
                'null' => true,
            ])
            ->addColumn('discount_to', 'date', [
                'default' => null,
                'null' => true,
            ])
            ->addIndex(['discount_percent'], ['name' => 'idx_product_discount_percent'])
            ->update();
    }
}
