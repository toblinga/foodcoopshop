<?php
declare(strict_types=1);

namespace App\Command;

use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\ORM\TableRegistry;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Zeigt die Anzahl der gespeicherten Weiterleitungen (und die Einträge).
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class RedirectsListCommand extends AppCommand
{

    public static function defaultName(): string
    {
        return 'redirects list';
    }

    public function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        $parser->setDescription('Zeigt die Anzahl der Weiterleitungen alter URLs und ihre Einträge.');
        return $parser;
    }

    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $table = TableRegistry::getTableLocator()->get('Redirects');
        $rows = $table->find()->orderByAsc('source_path')->all();

        $io->out('Weiterleitungen: ' . $table->find()->count());
        foreach ($rows as $row) {
            $io->out(sprintf('%s -> %s (%d)', $row->source_path, $row->target_path, $row->status_code));
        }

        return static::CODE_SUCCESS;
    }

}
