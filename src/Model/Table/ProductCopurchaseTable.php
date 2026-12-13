<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @link          https://www.foodcoopshop.com
 */

namespace App\Model\Table;

/**
 * Vorberechnete Paare für die Produktempfehlung "Das könnte dir auch schmecken" (Cronjob ProductRecommendations): Anzahl verschiedener Kund:innen, die beide
 * Produkte in derselben Bestellung hatten. Wird je Lauf komplett neu geschrieben.
 *
 * @extends \App\Model\Table\AppTable<\App\Model\Entity\ProductCopurchase>
 */
class ProductCopurchaseTable extends AppTable
{

    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setPrimaryKey('id_product_copurchase');
    }

}
