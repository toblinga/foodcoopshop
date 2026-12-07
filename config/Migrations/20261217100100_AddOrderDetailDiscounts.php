<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Rabatt einer Bestellposition (Aktion zum Bestellzeitpunkt). Eine Zeile nur für Positionen mit Rabatt.
 *
 * fcs_order_detail.total_price_* enthält wie immer den tatsächlich zu zahlenden Preis (mit Rabatt, ohne Pfand).
 * Hier stehen zusätzlich der Prozentsatz und der Preis ohne Rabatt, damit z. B. die LS-Zentrale den Rabatt
 * an die Kasse (helloCash) übergeben kann.
 *
 * - original_unit_price_tax_incl: Bruttopreis je Stück ohne Rabatt
 * - original_price_incl_per_unit: Grundpreis (Preis pro Einheit) ohne Rabatt, nur bei Gewichtsware
 * - original_total_price_tax_incl / _excl: Positionspreis ohne Rabatt (wird bei Mengen-/Gewichtsänderung nachgeführt)
 */
class AddOrderDetailDiscounts extends BaseMigration
{
    public function change(): void
    {
        $this->table('fcs_order_detail_discounts', ['id' => false, 'primary_key' => ['id_order_detail']])
            ->addColumn('id_order_detail', 'integer', [
                'default' => null,
                'null' => false,
                'signed' => false,
            ])
            ->addColumn('discount_percent', 'decimal', [
                'default' => '0.00',
                'null' => false,
                'precision' => 5,
                'scale' => 2,
                'signed' => false,
            ])
            ->addColumn('original_unit_price_tax_incl', 'decimal', [
                'default' => '0.000000',
                'null' => false,
                'precision' => 16,
                'scale' => 6,
            ])
            ->addColumn('original_price_incl_per_unit', 'decimal', [
                'default' => null,
                'null' => true,
                'precision' => 12,
                'scale' => 4,
            ])
            ->addColumn('original_total_price_tax_incl', 'decimal', [
                'default' => '0.000000',
                'null' => false,
                'precision' => 20,
                'scale' => 6,
            ])
            ->addColumn('original_total_price_tax_excl', 'decimal', [
                'default' => '0.000000',
                'null' => false,
                'precision' => 20,
                'scale' => 6,
            ])
            ->create();
    }
}
