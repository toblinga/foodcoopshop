<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * früherer Bestellschluss: what the shop does with products of the manufacturer between their own (earlier)
 * order deadline and the start of the next order round. Default "next_pickup_day" = behavior as before.
 */
class AddEarlyOrderDeadlineModeToManufacturers extends BaseMigration
{
    public function change(): void
    {
        $this->table('fcs_manufacturer')
            ->addColumn('early_order_deadline_mode', 'string', [
                'default' => 'next_pickup_day',
                'limit' => 20,
                'null' => false,
            ])
        ->update();
    }
}
