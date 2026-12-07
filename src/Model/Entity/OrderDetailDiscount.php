<?php
declare(strict_types=1);

namespace App\Model\Entity;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 *
 * Rabatt einer Bestellposition aus einer Produkt-Aktion (siehe OrderDetailDiscountsTable).
 *
 * @property int $id_order_detail
 * @property float|string $discount_percent
 * @property float|string $original_unit_price_tax_incl
 * @property float|string|null $original_price_incl_per_unit
 * @property float|string $original_total_price_tax_incl
 * @property float|string $original_total_price_tax_excl
 */
class OrderDetailDiscount extends AppEntity
{
}
