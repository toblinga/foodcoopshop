<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Einstellungen der Produktempfehlung "Dazu passt":
 *
 * - FCS_PRODUCT_RECOMMENDATION_ENABLED: Block auf der Produktseite anzeigen, Standard AUS bis zur Freigabe
 * - FCS_PRODUCT_RECOMMENDATION_COPURCHASE_MONTHS: Zeitraum für "Oft zusammen gekauft" (6 Monate)
 * - FCS_PRODUCT_RECOMMENDATION_POPULAR_WEEKS: Zeitraum für "Gerade beliebt" (3 Wochen)
 * - FCS_PRODUCT_RECOMMENDATION_MIN_CUSTOMERS: Mindestanzahl verschiedener Kund:innen je Produktpaar bzw. Produkt (3)
 * - FCS_PRODUCT_RECOMMENDATION_MIN_SUGGESTIONS: Mindestanzahl Vorschläge, sonst wird der Block ausgeblendet (2)
 *
 * Zeilen werden nur angelegt, wenn es sie noch nicht gibt (mehrfaches Ausführen ist sicher).
 */
class AddConfigurationProductRecommendation extends BaseMigration
{
    private const ROWS = [
        ['FCS_PRODUCT_RECOMMENDATION_ENABLED', '0', 'boolean', 3450],
        ['FCS_PRODUCT_RECOMMENDATION_COPURCHASE_MONTHS', '6', 'number', 3451],
        ['FCS_PRODUCT_RECOMMENDATION_POPULAR_WEEKS', '3', 'number', 3452],
        ['FCS_PRODUCT_RECOMMENDATION_MIN_CUSTOMERS', '3', 'number', 3453],
        ['FCS_PRODUCT_RECOMMENDATION_MIN_SUGGESTIONS', '2', 'number', 3454],
    ];

    public function up(): void
    {
        foreach (self::ROWS as [$name, $value, $type, $position]) {
            $this->execute(
                'INSERT INTO fcs_configuration (name, active, value, type, position)
                 SELECT ?, 1, ?, ?, ? FROM DUAL
                 WHERE NOT EXISTS (SELECT 1 FROM fcs_configuration WHERE name = ?)',
                [$name, $value, $type, $position, $name],
            );
        }
    }

    public function down(): void
    {
        foreach (self::ROWS as [$name]) {
            $this->execute('DELETE FROM fcs_configuration WHERE name = ?', [$name]);
        }
    }
}
