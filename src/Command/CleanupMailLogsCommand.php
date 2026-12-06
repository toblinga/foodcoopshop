<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Cronjob: löscht Einträge des Mail-Protokolls (samt Inhalt und Statusverlauf), die älter als
 * FCS_MAIL_LOG_RETENTION_HOURS sind. Zusätzlich wird beim Schreiben neuer Einträge und beim Aufruf
 * der Protokoll-Seite gelöscht, damit auch ohne Cronjob nichts länger liegen bleibt.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */

namespace App\Command;

use App\Model\Table\MailLogsTable;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;

class CleanupMailLogsCommand extends AppCommand
{

    public function execute(Arguments $args, ConsoleIo $io): int
    {
        /** @var MailLogsTable $mailLogsTable */
        $mailLogsTable = $this->getTableLocator()->get('MailLogs');
        $deleted = $mailLogsTable->purgeExpired();
        $io->out(__('Mail_log_{0}_entries_deleted', [$deleted]));
        return static::CODE_SUCCESS;
    }

}
