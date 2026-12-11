<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Cronjob ProductRecommendations (täglich ab 04:20): berechnet die Auswertung für die Produktempfehlung "Das könnte dir auch schmecken" neu
 * (siehe ProductRecommendationService). Läuft auch bei ausgeschaltetem Block, damit beim Einschalten sofort Daten da sind.
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */

namespace App\Command;

use App\Services\ProductRecommendation\ProductRecommendationService;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;

class ProductRecommendationsCommand extends AppCommand
{

    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $result = (new ProductRecommendationService())->rebuild();
        $io->out(__('Product_recommendations_rebuilt_{0}_{1}', [$result['copurchase'], $result['popularity']]));
        return static::CODE_SUCCESS;
    }

}
