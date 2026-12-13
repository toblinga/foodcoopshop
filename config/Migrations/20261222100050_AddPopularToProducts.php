<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Kennzeichen "Beliebt" manuell je Produkt (Muster wie die Aktion, siehe AddDiscountToProducts).
 *
 * - popular_manual: 1 = vom Admin als beliebt markiert
 * - popular_from / popular_to: optionaler Zeitraum (Tage, jeweils einschließlich). NULL = offen.
 * Ob die Markierung gerade gilt, entscheidet die Abfrage zum Zeitpunkt der Anzeige, kein Cronjob.
 * Zusätzlich gilt ein Produkt als beliebt, wenn die Auswertung "Gerade beliebt" (fcs_product_popularity) es liefert.
 */
class AddPopularToProducts extends BaseMigration
{
    public function change(): void
    {
        $this->table('fcs_product')
            ->addColumn('popular_manual', 'boolean', [
                'default' => false,
                'null' => false,
            ])
            ->addColumn('popular_from', 'date', [
                'default' => null,
                'null' => true,
            ])
            ->addColumn('popular_to', 'date', [
                'default' => null,
                'null' => true,
            ])
            ->addIndex(['popular_manual'], ['name' => 'idx_product_popular_manual'])
            ->update();
    }
}
