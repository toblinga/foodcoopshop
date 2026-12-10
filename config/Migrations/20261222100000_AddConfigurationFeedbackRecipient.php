<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Empfaenger der Produkt-Feedback-Mails:
 * - FCS_FEEDBACK_TO_PRODUCTS_RECIPIENT: manufacturer = Mail an den Hersteller (Standard), shop = Mail an FCS_APP_EMAIL
 * Zusammen mit FCS_FEEDBACK_TO_PRODUCTS_ENABLED ergibt sich: aus, an Hersteller oder an Shop.
 *
 * Die Zeile wird nur angelegt, wenn es sie noch nicht gibt (mehrfaches Ausfuehren ist sicher).
 */
class AddConfigurationFeedbackRecipient extends BaseMigration
{
    /**
     * @return array<int, array{0: string, 1: string, 2: string, 3: int}>
     */
    private function getRows(): array
    {
        return [
            ['FCS_FEEDBACK_TO_PRODUCTS_RECIPIENT', 'manufacturer', 'dropdown', 3201],
        ];
    }

    public function up(): void
    {
        foreach ($this->getRows() as $row) {
            $this->execute(
                'INSERT INTO fcs_configuration (name, active, value, type, position)
                 SELECT ?, 1, ?, ?, ? FROM DUAL
                 WHERE NOT EXISTS (SELECT 1 FROM fcs_configuration WHERE name = ?)',
                [$row[0], $row[1], $row[2], $row[3], $row[0]],
            );
        }
    }

    public function down(): void
    {
        $names = array_map(fn(array $row): string => $row[0], $this->getRows());
        $quoted = implode(',', array_map(fn(string $name): string => "'" . $name . "'", $names));
        $this->execute('DELETE FROM fcs_configuration WHERE name IN (' . $quoted . ')');
    }
}
