<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Bildnachweis (Credit) zu Produktfotos. Optional, bestehende Bilder bekommen keinen Wert.
 */
class AddImageCreditToImages extends BaseMigration
{
    public function up(): void
    {
        $this->table('fcs_images')
            ->addColumn('credit', 'string', [
                'default' => null,
                'limit' => 255,
                'null' => true,
            ])
            ->update();
    }

    public function down(): void
    {
        $this->table('fcs_images')
            ->removeColumn('credit')
            ->update();
    }
}
