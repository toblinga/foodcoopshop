<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Groessenpruefung fuer Newsletter-Mails (Amazon SES rechnet das Datenvolumen ab):
 * - FCS_NEWSLETTER_SIZE_WARNING_KB: ab dieser Groesse warnt der Editor (Ampel rot, "Mail ist groß")
 * - FCS_NEWSLETTER_SIZE_STOP_KB: ab dieser Groesse wird der Versand verweigert (muss >= Warnung sein)
 */
class AddNewsletterSizeLimits extends BaseMigration
{
    public function up(): void
    {
        $rows = [
            ['FCS_NEWSLETTER_SIZE_WARNING_KB', '200', 'number', 3411],
            ['FCS_NEWSLETTER_SIZE_STOP_KB', '500', 'number', 3412],
        ];
        foreach ($rows as $row) {
            $this->execute(
                'INSERT INTO fcs_configuration (name, active, value, type, position) '
                . 'SELECT ?, 1, ?, ?, ? FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM fcs_configuration WHERE name = ?)',
                [$row[0], $row[1], $row[2], $row[3], $row[0]],
            );
        }
    }

    public function down(): void
    {
        $this->execute("DELETE FROM fcs_configuration WHERE name IN ('FCS_NEWSLETTER_SIZE_WARNING_KB','FCS_NEWSLETTER_SIZE_STOP_KB')");
    }
}
