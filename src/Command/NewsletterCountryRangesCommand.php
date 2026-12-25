<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Cronjob NewsletterCountryRanges (monatlich): lädt die Länderdaten für den Länderfilter der Newsletter-Anmeldung
 * neu (RIPE-Delegationsdatei, siehe NewsletterCountryRangeImporter). Schlägt der Download fehl, bleiben die
 * bisherigen Daten erhalten. Von Hand: bin/cake newsletter update_country_ranges
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */

namespace App\Command;

use App\Services\Newsletter\NewsletterCountryRangeImporter;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Log\Log;
use Throwable;

class NewsletterCountryRangesCommand extends AppCommand
{

    public function execute(Arguments $args, ConsoleIo $io): int
    {
        try {
            $result = (new NewsletterCountryRangeImporter())->import();
        } catch (Throwable $e) {
            Log::error('Newsletter-Anmeldeschutz: Länderdaten konnten nicht aktualisiert werden: ' . $e->getMessage());
            $io->err($e->getMessage());
            return static::CODE_ERROR;
        }
        $io->out('Länderdaten aktualisiert: ' . $result['rows'] . ' Bereiche (' . $result['lines'] . ' Zeilen, ' . $result['countries'] . ' Länder)');
        return static::CODE_SUCCESS;
    }

}
