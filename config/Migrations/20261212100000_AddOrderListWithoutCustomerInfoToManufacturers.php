<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class AddOrderListWithoutCustomerInfoToManufacturers extends BaseMigration
{
    public function change(): void
    {
        $this->table('fcs_manufacturer')
            ->addColumn('order_list_without_customer_info', 'tinyinteger', [
                'default' => '0',
                'limit' => null,
                'null' => false,
                'signed' => false,
            ])
        ->update();
    }
}
