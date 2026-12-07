<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Online-Zeitraum je Produkt (zeitgesteuert online/offline).
 *
 * - online_from: ab diesem Zeitpunkt ist das Produkt im Shop sichtbar und bestellbar. NULL = sofort.
 * - online_to: bis zu diesem Zeitpunkt (einschließlich) ist das Produkt sichtbar und bestellbar. NULL = offen.
 *
 * Die Sichtbarkeit entscheidet die Katalog-Abfrage zum Zeitpunkt des Aufrufs (Products.active = 1 und Zeitraum).
 * Der Cronjob DeactivateExpiredProducts setzt abgelaufene Produkte zusätzlich auf offline (active = 0)
 * und leert den Zeitraum, damit die Admin-Liste den echten Zustand zeigt.
 */
class AddOnlinePeriodToProducts extends BaseMigration
{
    public function change(): void
    {
        $this->table('fcs_product')
            ->addColumn('online_from', 'datetime', [
                'default' => null,
                'null' => true,
            ])
            ->addColumn('online_to', 'datetime', [
                'default' => null,
                'null' => true,
            ])
            ->addIndex(['online_from'], ['name' => 'idx_product_online_from'])
            ->addIndex(['online_to'], ['name' => 'idx_product_online_to'])
            ->update();
    }
}
