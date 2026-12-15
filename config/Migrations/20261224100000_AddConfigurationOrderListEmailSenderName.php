<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * FCS_ORDER_LIST_EMAIL_SENDER_NAME: Name(n) unter der Bestell-Mail an die Hersteller.
 * Leer = Name der Foodcoop (FCS_APP_NAME).
 *
 * Die Zeile wird nur angelegt, wenn es sie noch nicht gibt (mehrfaches Ausführen ist sicher).
 */
class AddConfigurationOrderListEmailSenderName extends BaseMigration
{
    public function up(): void
    {
        $this->execute(
            'INSERT INTO fcs_configuration (name, active, value, type, position)
             SELECT ?, 1, ?, ?, ? FROM DUAL
             WHERE NOT EXISTS (SELECT 1 FROM fcs_configuration WHERE name = ?)',
            ['FCS_ORDER_LIST_EMAIL_SENDER_NAME', '', 'text', 1210, 'FCS_ORDER_LIST_EMAIL_SENDER_NAME'],
        );
    }

    public function down(): void
    {
        $this->execute("DELETE FROM fcs_configuration WHERE name = 'FCS_ORDER_LIST_EMAIL_SENDER_NAME'");
    }
}
