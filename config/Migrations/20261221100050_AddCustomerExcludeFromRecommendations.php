<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Ausschlussliste für die Produktempfehlung "Dazu passt": Kundenkonten mit diesem Kennzeichen (z. B. Direktverkauf,
 * Test- und Sammelkonten) fließen nicht in die Auswertung ein. Standard 0 = nicht ausgeschlossen.
 */
class AddCustomerExcludeFromRecommendations extends BaseMigration
{
    public function up(): void
    {
        $this->table('fcs_customer')
            ->addColumn('exclude_from_recommendations', 'tinyinteger', [
                'default' => 0,
                'null' => false,
            ])
            ->update();
    }

    public function down(): void
    {
        $this->table('fcs_customer')
            ->removeColumn('exclude_from_recommendations')
            ->update();
    }
}
