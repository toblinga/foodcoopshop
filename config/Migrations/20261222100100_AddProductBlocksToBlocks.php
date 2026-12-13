<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class AddProductBlocksToBlocks extends BaseMigration
{
    public function up(): void
    {
        // Blockart: content = Text/Bild/Buttons (bisher), products = Produkt-Slider auf der Startseite
        // product_source: Inhalt des Produkt-Blocks, popular = Beliebt, new = Neu
        $this->table('fcs_blocks')
            ->addColumn('type', 'string', [
                'default' => 'content',
                'limit' => 20,
                'null' => false,
                'after' => 'id',
            ])
            ->addColumn('product_source', 'string', [
                'default' => null,
                'limit' => 20,
                'null' => true,
                'after' => 'type',
            ])
            ->update();
    }

    public function down(): void
    {
        $this->table('fcs_blocks')
            ->removeColumn('product_source')
            ->removeColumn('type')
            ->update();
    }
}
