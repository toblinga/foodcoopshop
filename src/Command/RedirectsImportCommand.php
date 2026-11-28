<?php
declare(strict_types=1);

namespace App\Command;

use App\Services\Redirect\RedirectService;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Importiert Weiterleitungen aus einer CSV-Datei. Die Datei liegt außerhalb des Repositorys.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class RedirectsImportCommand extends AppCommand
{

    public static function defaultName(): string
    {
        return 'redirects import';
    }

    public function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        $parser->setDescription('Importiert Weiterleitungen alter URLs aus einer CSV-Datei (Upsert nach alter Adresse).');
        $parser->setEpilog(
            "CSV-Format: UTF-8, Trennzeichen \";\", Kopfzeile optional, status optional (Standard 301, erlaubt 301 oder 302).\n"
            . "Beispiel:\n"
            . "  alt;neu;status\n"
            . "  /old-page/;/new-page/;301\n"
            . "  /old-shop/;https://shop.example.org/;302\n"
            . "Zeilen mit # am Anfang werden ignoriert."
        );
        $parser->addOption('file', [
            'short' => 'f',
            'required' => true,
            'help' => 'Pfad zur CSV-Datei',
        ]);
        $parser->addOption('dry-run', [
            'boolean' => true,
            'help' => 'Nur prüfen und zählen, nichts schreiben',
        ]);
        return $parser;
    }

    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $file = (string)$args->getOption('file');
        if (!is_file($file) || !is_readable($file)) {
            $io->err('Datei nicht gefunden oder nicht lesbar: ' . $file);
            return static::CODE_ERROR;
        }

        $dryRun = (bool)$args->getOption('dry-run');
        $parsed = RedirectService::parseCsv((string)file_get_contents($file));
        $result = RedirectService::import($parsed['rows'], $dryRun);
        $invalid = array_merge($parsed['invalid'], $result['invalid']);

        foreach ($invalid as $line) {
            $io->warning(sprintf('Zeile %d übersprungen: %s (%s)', $line['line'], $line['content'], $line['reason']));
        }

        if (!$dryRun) {
            RedirectService::clearCache();
        }

        $io->out(($dryRun ? 'DRY-RUN, nichts geschrieben. ' : '') . sprintf(
            'Angelegt: %d, aktualisiert: %d, unverändert: %d, ungültig/übersprungen: %d',
            $result['inserted'],
            $result['updated'],
            $result['unchanged'],
            count($invalid)
        ));

        return static::CODE_SUCCESS;
    }

}
