<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class AddImageCreditToBlocks extends BaseMigration
{
    public function up(): void
    {
        // Bildnachweis / Credit: wird im Frontend als kleine Zeile unter dem Foto angezeigt
        $this->table('fcs_blocks')
            ->addColumn('image_credit', 'string', [
                'default' => null,
                'limit' => 255,
                'null' => true,
                'after' => 'image',
            ])
            ->update();
    }

    public function down(): void
    {
        $this->table('fcs_blocks')
            ->removeColumn('image_credit')
            ->update();
    }
}
