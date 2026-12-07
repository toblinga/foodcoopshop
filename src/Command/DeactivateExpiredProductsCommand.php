<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Cronjob (FCS-Cronjob-System, täglich ab 00:05): Produkte, deren Online-Zeitraum ("online bis") abgelaufen ist,
 * werden auf offline gestellt (active = 0), der Zeitraum wird geleert und je Produkt ein Eintrag ins
 * Aktionsprotokoll geschrieben. Ein erreichtes "online von" wird geleert (das Produkt ist dann normal online).
 * Sichtbar oder bestellbar ist ein Produkt außerhalb des Zeitraums auch ohne diesen Cronjob nicht,
 * das entscheidet die Katalog-Abfrage (siehe ProductOnlinePeriodService).
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */

namespace App\Command;

use App\Services\ProductOnlinePeriodService;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;

class DeactivateExpiredProductsCommand extends AppCommand
{

    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $result = (new ProductOnlinePeriodService())->processDue();
        $io->out(__('Online_period_{0}_products_deactivated_{1}_started', [$result['expired'], $result['started']]));
        return static::CODE_SUCCESS;
    }

}
