<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Cronjob: löscht Einträge des Mail-Protokolls (samt Inhalt), die älter als FCS_MAIL_LOG_RETENTION_HOURS
 * sind, und abgelaufene SES-Meldungen (Delivery/DeliveryDelay mit derselben Frist, Bounce/Complaint/Reject
 * nach FCS_SES_FEEDBACK_RETENTION_DAYS, siehe SesEventsTable::purgeExpired). Zusätzlich wird beim Schreiben
 * neuer Einträge, beim Eingang von SES-Meldungen und beim Aufruf der Seiten gelöscht, damit auch ohne
 * Cronjob nichts länger liegen bleibt.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */

namespace App\Command;

use App\Model\Table\MailLogsTable;
use App\Model\Table\SesEventsTable;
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

        /** @var SesEventsTable $sesEventsTable */
        $sesEventsTable = $this->getTableLocator()->get('SesEvents');
        $sesDeleted = $sesEventsTable->purgeExpired();
        $io->out(__('Mail_log_{0}_ses_events_deleted', [$sesDeleted['delivery'] + $sesDeleted['feedback']]));
        return static::CODE_SUCCESS;
    }

}
