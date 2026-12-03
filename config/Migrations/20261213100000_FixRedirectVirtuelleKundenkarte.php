<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Die Seite "Virtuelle Kundenkarte" hat eine neue Adresse bekommen:
 * /ueber-uns/unsere-virtuelle-kundenkarte -> /ueber-uns/virtuelle-kundenkarte.
 * - Bestehende Weiterleitungen auf die alte Adresse zeigen jetzt auf die neue.
 * - Die alte Seitenadresse selbst leitet auf die neue weiter.
 */
class FixRedirectVirtuelleKundenkarte extends BaseMigration
{
    private const OLD = '/ueber-uns/unsere-virtuelle-kundenkarte';
    private const NEW = '/ueber-uns/virtuelle-kundenkarte';

    public function up(): void
    {
        $now = date('Y-m-d H:i:s');
        $this->execute(sprintf(
            "UPDATE fcs_redirects SET target_path = '%s', modified = '%s' WHERE target_path = '%s'",
            self::NEW,
            $now,
            self::OLD,
        ));
        $this->execute(sprintf(
            "INSERT IGNORE INTO fcs_redirects (source_path, target_path, status_code, created, modified) VALUES ('%s', '%s', 301, '%s', '%s')",
            self::OLD,
            self::NEW,
            $now,
            $now,
        ));
    }

    public function down(): void
    {
        $this->execute(sprintf(
            "DELETE FROM fcs_redirects WHERE source_path = '%s' AND target_path = '%s'",
            self::OLD,
            self::NEW,
        ));
        $this->execute(sprintf(
            "UPDATE fcs_redirects SET target_path = '%s' WHERE target_path = '%s'",
            self::OLD,
            self::NEW,
        ));
    }
}
