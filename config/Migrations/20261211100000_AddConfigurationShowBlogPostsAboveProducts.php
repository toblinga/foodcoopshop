<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Schalter FCS_SHOW_BLOG_POSTS_ABOVE_PRODUCTS: Blog-Beitraege ueber den Produktlisten
 * (Shop, Kategorien, Suche, Neue Produkte, Herstellerseite) anzeigen.
 * Standard: aus. Auf der Produktseite und der Startseite werden Beitraege unabhaengig davon angezeigt.
 *
 * Die Zeile wird nur angelegt, wenn es sie noch nicht gibt (mehrfaches Ausfuehren ist sicher).
 */
class AddConfigurationShowBlogPostsAboveProducts extends BaseMigration
{
    public function up(): void
    {
        $this->execute(
            'INSERT INTO fcs_configuration (name, active, value, type, position)
             SELECT ?, 1, ?, ?, ? FROM DUAL
             WHERE NOT EXISTS (SELECT 1 FROM fcs_configuration WHERE name = ?)',
            ['FCS_SHOW_BLOG_POSTS_ABOVE_PRODUCTS', '0', 'boolean', 3690, 'FCS_SHOW_BLOG_POSTS_ABOVE_PRODUCTS'],
        );
    }

    public function down(): void
    {
        $this->execute("DELETE FROM fcs_configuration WHERE name = 'FCS_SHOW_BLOG_POSTS_ABOVE_PRODUCTS'");
    }
}
