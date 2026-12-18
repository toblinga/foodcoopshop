<?php
declare(strict_types=1);

namespace App\Test\TestCase\Model\Table;

use App\Model\Entity\MailLog;
use App\Model\Table\SesEventsTable;
use App\Test\TestCase\AppCakeTestCase;
use Cake\I18n\DateTime;

/**
 * Filter "SES-Rückmeldung" im Mail-Protokoll: nur Mails, zu denen eine SES-Meldung dieses Typs vorliegt.
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class MailLogsTableTest extends AppCakeTestCase
{

    public function setUp(): void
    {
        parent::setUp();
        // eigene Tabellen sind nicht in den Fixtures
        $connection = $this->getTableLocator()->get('MailLogs')->getConnection();
        $connection->execute('DELETE FROM fcs_mail_logs');
        $connection->execute('DELETE FROM fcs_ses_events');
    }

    private function addMailLog(?string $transportMessageId): int
    {
        $table = $this->getTableLocator()->get('MailLogs');
        $mailLog = $table->newEntity([
            'status' => MailLog::STATUS_SENT,
            'to_emails' => 'a@example.test',
            'attempts' => 1,
            'transport_message_id' => $transportMessageId,
            'created' => DateTime::now(),
            'modified' => DateTime::now(),
        ]);
        $table->saveOrFail($mailLog);
        return (int)$mailLog->id;
    }

    private function addSesEvent(string $sesMessageId, string $type): void
    {
        $table = $this->getTableLocator()->get('SesEvents');
        $table->saveOrFail($table->newEntity([
            'type' => $type,
            'email' => 'a@example.test',
            'ses_message_id' => $sesMessageId,
            'raw_message_id' => uniqid('sns-', true),
            'created' => DateTime::now(),
        ]));
    }

    /**
     * @return list<int>
     */
    private function findIds(string $sesEventType): array
    {
        $ids = $this->getTableLocator()->get('MailLogs')
            ->findForOverview('', '', '', $sesEventType)
            ->all()
            ->extract('id')
            ->toList();
        sort($ids);
        return $ids;
    }

    public function testFilterBySesEventType(): void
    {
        $bounced = $this->addMailLog('ses-bounced');
        $delivered = $this->addMailLog('ses-delivered');
        $withoutSes = $this->addMailLog(null);
        $this->addSesEvent('ses-bounced', SesEventsTable::TYPE_BOUNCE_PERMANENT);
        $this->addSesEvent('ses-delivered', SesEventsTable::TYPE_DELIVERY);

        $this->assertSame([$bounced], $this->findIds(SesEventsTable::TYPE_BOUNCE_PERMANENT));
        $this->assertSame([$delivered], $this->findIds(SesEventsTable::TYPE_DELIVERY));
        $this->assertSame([], $this->findIds(SesEventsTable::TYPE_COMPLAINT));
        // ohne oder mit unbekanntem Typ: kein Filter
        $this->assertSame([$bounced, $delivered, $withoutSes], $this->findIds(''));
        $this->assertSame([$bounced, $delivered, $withoutSes], $this->findIds('unknown_type'));
    }

}
