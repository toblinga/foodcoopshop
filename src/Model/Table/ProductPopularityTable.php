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
 * Vorberechnete Beliebtheit je Produkt für die Produktempfehlung "Das könnte dir auch schmecken" ("Gerade beliebt"): Anzahl verschiedener Kund:innen im
 * Zeitraum. Wird je Lauf des Cronjobs ProductRecommendations komplett neu geschrieben.
 *
 * @extends \App\Model\Table\AppTable<\App\Model\Entity\ProductPopularity>
 */
class ProductPopularityTable extends AppTable
{

    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setPrimaryKey('id_product');
    }

}
