<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Vorberechnete Auswertung für die Produktempfehlung "Dazu passt" (Cronjob ProductRecommendations, nachts).
 * Die Produktseite liest nur diese Tabellen (und die eigene Historie des Kontos).
 *
 * - fcs_product_copurchase: Paare (id_product, id_related_product) mit der Anzahl verschiedener Kund:innen, die beide
 *   in derselben Bestellung (gleiche Abholung) hatten; Zeitraum FCS_PRODUCT_RECOMMENDATION_COPURCHASE_MONTHS
 * - fcs_product_popularity: Anzahl verschiedener Kund:innen je Produkt im Zeitraum FCS_PRODUCT_RECOMMENDATION_POPULAR_WEEKS
 *
 * Beide Tabellen werden je Lauf komplett neu geschrieben.
 */
class AddProductRecommendationTables extends BaseMigration
{
    public function up(): void
    {
        if (!$this->hasTable('fcs_product_copurchase')) {
            $this->table('fcs_product_copurchase', ['id' => false, 'primary_key' => ['id_product_copurchase']])
                ->addColumn('id_product_copurchase', 'integer', ['identity' => true, 'signed' => false, 'null' => false])
                ->addColumn('id_product', 'integer', ['signed' => false, 'null' => false])
                ->addColumn('id_related_product', 'integer', ['signed' => false, 'null' => false])
                ->addColumn('customer_count', 'integer', ['signed' => false, 'null' => false])
                ->addIndex(['id_product', 'id_related_product'], ['name' => 'uq_product_copurchase_pair', 'unique' => true])
                ->addIndex(['id_product', 'customer_count'], ['name' => 'idx_product_copurchase_ranking'])
                ->create();
        }

        if (!$this->hasTable('fcs_product_popularity')) {
            $this->table('fcs_product_popularity', ['id' => false, 'primary_key' => ['id_product']])
                ->addColumn('id_product', 'integer', ['signed' => false, 'null' => false])
                ->addColumn('customer_count', 'integer', ['signed' => false, 'null' => false])
                ->create();
        }
    }

    public function down(): void
    {
        $this->table('fcs_product_copurchase')->drop()->save();
        $this->table('fcs_product_popularity')->drop()->save();
    }
}
