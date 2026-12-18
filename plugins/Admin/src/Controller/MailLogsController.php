<?php
declare(strict_types=1);

namespace Admin\Controller;

use App\Model\Entity\MailLog;
use App\Model\Table\MailLogsTable;
use App\Model\Table\SesEventsTable;
use Cake\Http\Exception\NotFoundException;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Mail-Protokoll (nur Superadmin, siehe MailLogsPolicy): alle verschickten Mails der letzten
 * FCS_MAIL_LOG_RETENTION_HOURS Stunden, Suche nach Adresse oder Benutzer, Detailansicht mit Inhalt.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class MailLogsController extends AdminAppController
{

    public function index(): void
    {
        /** @var MailLogsTable $mailLogsTable */
        $mailLogsTable = $this->getTableLocator()->get('MailLogs');
        $mailLogsTable->purgeExpired();
        /** @var SesEventsTable $sesEventsTableForPurge */
        $sesEventsTableForPurge = $this->getTableLocator()->get('SesEvents');
        $sesEventsTableForPurge->purgeExpired();

        $request = $this->getRequest();
        $search = trim((string)$request->getQuery('q'));
        $status = (string)$request->getQuery('status');
        $type = (string)$request->getQuery('type');
        $sesEvent = (string)$request->getQuery('sesEvent');

        $mailLogs = $this->paginate($mailLogsTable->findForOverview($search, $status, $type, $sesEvent), [
            'limit' => 50,
            'maxLimit' => 200,
            'order' => ['MailLogs.created' => 'DESC', 'MailLogs.id' => 'DESC'],
            'sortableFields' => ['MailLogs.created'],
        ]);

        $typesInUse = $mailLogsTable->find()
            ->select(['mail_type'])
            ->distinct(['mail_type'])
            ->where(['MailLogs.created >=' => MailLogsTable::getCutoff()])
            ->disableHydration()
            ->all()
            ->extract('mail_type')
            ->toList();
        $typeOptions = [];
        foreach ($typesInUse as $typeInUse) {
            $key = ($typeInUse === null || $typeInUse === '') ? MailLog::TYPE_OTHER : (string)$typeInUse;
            $typeOptions[$key] = MailLog::getTypeLabel($key);
        }
        asort($typeOptions);

        // SES-Rückmeldungen zur aktuellen Seite (Zuordnung über die SES-Message-ID)
        $sesMessageIds = [];
        foreach ($mailLogs as $mailLog) {
            $sesMessageIds[] = $mailLog->transport_message_id;
        }
        /** @var SesEventsTable $sesEventsTable */
        $sesEventsTable = $this->getTableLocator()->get('SesEvents');

        $this->set('sesEvents', $sesEventsTable->findGroupedBySesMessageId($sesMessageIds));
        $this->set('mailLogs', $mailLogs);
        $this->set('q', $search);
        $this->set('status', $status);
        $this->set('type', $type);
        $this->set('sesEvent', $sesEvent);
        $this->set('sesEventLabels', MailLog::getSesEventLabels());
        $this->set('sesEvent', $sesEvent);
        $this->set('sesEventLabels', MailLog::getSesEventLabels());
        $this->set('statusLabels', MailLog::getStatusLabels());
        $this->set('typeOptions', $typeOptions);
        $this->set('retentionHours', MailLogsTable::getRetentionHours());
        $this->set('title_for_layout', __('Mail_log'));
    }

    public function view(int $id): void
    {
        /** @var MailLogsTable $mailLogsTable */
        $mailLogsTable = $this->getTableLocator()->get('MailLogs');
        /** @var MailLog|null $mailLog */
        $mailLog = $mailLogsTable->find()
            ->contain(['Customers'])
            ->where([
                'MailLogs.id' => $id,
                'MailLogs.created >=' => MailLogsTable::getCutoff(),
            ])
            ->first();
        if ($mailLog === null) {
            throw new NotFoundException();
        }

        $show = (string)$this->getRequest()->getQuery('show');
        if (!in_array($show, ['html', 'text'], true)) {
            $show = (string)$mailLog->body_html !== '' ? 'html' : 'text';
        }

        /** @var SesEventsTable $sesEventsTable */
        $sesEventsTable = $this->getTableLocator()->get('SesEvents');
        $sesEvents = $sesEventsTable->findGroupedBySesMessageId([$mailLog->transport_message_id]);

        $this->set('mailLog', $mailLog);
        $this->set('sesEvents', $sesEvents[(string)$mailLog->transport_message_id] ?? []);
        $this->set('show', $show);
        $this->set('statusLabels', MailLog::getStatusLabels());
        $this->set('retentionHours', MailLogsTable::getRetentionHours());
        $this->set('title_for_layout', __('Mail_log') . ': ' . __('Mail_log_detail'));
    }

}
