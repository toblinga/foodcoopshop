<?php
declare(strict_types=1);

use App\Application;
use App\Mailer\AppMailer;
use App\Model\Entity\MailLog;
use App\Model\Entity\NewsletterSubscriber;
use App\Services\Newsletter\NewsletterCampaignService;
use App\Services\MailLog\MailLogService;
use App\Test\TestCase\AppCakeTestCase;
use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\Mailer\AbstractTransport;
use Cake\Mailer\Message;
use Cake\Mailer\TransportFactory;
use Cake\Network\Exception\SocketException;
use Cake\TestSuite\EmailTrait;
use Cake\TestSuite\TestEmailTransport;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */

/**
 * Transport, der immer mit einem SMTP-Fehler abbricht.
 */
class MailLogTestFailingTransport extends AbstractTransport
{
    public function send(Message $message): array
    {
        throw new SocketException('SMTP Error: 554 Message rejected: Email address is not verified.');
    }
}

class MailLogServiceTest extends AppCakeTestCase
{

    use EmailTrait;

    public function setUp(): void
    {
        parent::setUp();
        MailLogService::reset();
        Application::registerGlobalListeners();
    }

    public function tearDown(): void
    {
        MailLogService::reset();
        parent::tearDown();
    }

    private function useFailingTransport(): void
    {
        TransportFactory::drop('default');
        TransportFactory::setConfig('default', ['className' => new MailLogTestFailingTransport()]);
    }

    private function queueTestMail(string $to): void
    {
        $email = new AppMailer(false);
        $email->setTo($to)->setSubject('Mail-Protokoll Test');
        $email->viewBuilder()->setTemplate('send_test_email_template');
        $email->addToQueue();
    }

    /**
     * @return list<MailLog>
     */
    private function getMailLogs(): array
    {
        return $this->getTableLocator()->get('MailLogs')->find()
            ->orderBy(['MailLogs.id' => 'ASC'])
            ->all()
            ->toList();
    }

    public function testTransportIsWrapped(): void
    {
        $this->assertInstanceOf(\App\Mailer\Transport\MailLogTransport::class, TransportFactory::get('default'));
    }

    public function testQueuedMailIsLoggedAndMarkedAsSent(): void
    {
        $this->queueTestMail(Configure::read('test.loginEmailCustomer'));

        $mailLogs = $this->getMailLogs();
        $this->assertCount(1, $mailLogs);
        $mailLog = $mailLogs[0];
        $this->assertEquals(MailLog::STATUS_QUEUED, $mailLog->status);
        $this->assertEquals('send_test_email_template', $mailLog->mail_type);
        $this->assertEquals(Configure::read('test.loginEmailCustomer'), $mailLog->to_emails);
        $this->assertEquals(Configure::read('test.customerId'), $mailLog->customer_id);
        $this->assertEquals('Mail-Protokoll Test', $mailLog->subject);
        $this->assertNotEmpty($mailLog->body_html);
        $this->assertNotNull($mailLog->queued_job_id);
        $this->assertNotNull($mailLog->queued_at);
        $this->assertEquals(0, $mailLog->attempts);
        $this->assertNull($mailLog->sent_at);

        $this->runAndAssertQueue();
        $this->assertMailCount(1);

        $mailLog = $this->getMailLogs()[0];
        $this->assertEquals(MailLog::STATUS_SENT, $mailLog->status);
        $this->assertEquals(1, $mailLog->attempts);
        $this->assertNotNull($mailLog->sent_at);
        $this->assertEquals('default', $mailLog->transport);
        $this->assertNull($mailLog->error_message);
        $this->assertNotNull($mailLog->queued_at);
    }

    public function testAttachmentsAreLoggedWithoutBinaryData(): void
    {
        $email = new AppMailer(false);
        $email->setTo('someone@example.com')->setSubject('Mit Anhang');
        $email->viewBuilder()->setTemplate('send_test_email_template');
        $email->setAttachments(['rechnung.pdf' => ['data' => str_repeat('A', 1234), 'mimetype' => 'application/pdf']]);
        $email->addToQueue();

        $mailLog = $this->getMailLogs()[0];
        $this->assertNull($mailLog->customer_id);
        $this->assertEquals([['name' => 'rechnung.pdf', 'size' => 1234, 'mimetype' => 'application/pdf']], $mailLog->getAttachmentList());
        $this->assertStringNotContainsString(str_repeat('A', 100), (string)$mailLog->attachments);
    }

    public function testQueuedMailFailureIsLogged(): void
    {
        $this->queueTestMail(Configure::read('test.loginEmailCustomer'));
        $this->useFailingTransport();

        $this->exec('queue run -q');
        $this->resetLogs(); // the queue logs the failure on purpose

        $mailLog = $this->getMailLogs()[0];
        $this->assertEquals(MailLog::STATUS_FAILED, $mailLog->status);
        $this->assertGreaterThanOrEqual(1, $mailLog->attempts);
        $this->assertNotNull($mailLog->failed_at);
        $this->assertNull($mailLog->sent_at);
        $this->assertStringContainsString('554 Message rejected', (string)$mailLog->error_message);
        $this->assertNotNull($mailLog->queued_at);
    }

    public function testDirectSendIsLogged(): void
    {
        $message = new Message();
        $message->setFrom('newsletter@example.com', 'Newsletter')
            ->setTo(Configure::read('test.loginEmailCustomer'))
            ->setSubject('Unser Newsletter')
            ->setEmailFormat(Message::MESSAGE_BOTH)
            ->addHeaders(['X-SES-MESSAGE-TAGS' => 'mail_type=newsletter'])
            ->setBodyHtml('<p>Hallo <a href="https://example.com/newsletter/abmelden/geheimertoken123">abmelden</a></p>')
            ->setBodyText('Hallo');
        TransportFactory::get('default')->send($message);

        $this->assertMailCount(1);
        $mailLog = $this->getMailLogs()[0];
        $this->assertEquals(MailLog::STATUS_SENT, $mailLog->status);
        $this->assertEquals(MailLog::TYPE_NEWSLETTER, $mailLog->mail_type);
        $this->assertEquals('Newsletter <newsletter@example.com>', $mailLog->from_email);
        $this->assertEquals(Configure::read('test.customerId'), $mailLog->customer_id);
        $this->assertEquals(1, $mailLog->attempts);
        $this->assertNull($mailLog->queued_job_id);
        $this->assertEquals('Hallo', $mailLog->body_text);
        $this->assertStringNotContainsString('geheimertoken123', (string)$mailLog->body_html);
        $this->assertStringContainsString('/newsletter/abmelden/' . MailLogService::MASK, (string)$mailLog->body_html);
    }

    public function testNewsletterCampaignAndNewsletterTestMailAreLogged(): void
    {
        $subscribersTable = $this->getTableLocator()->get('NewsletterSubscribers');
        $subscriber = $subscribersTable->newEntity([
            'email' => 'leserin@example.test',
            'status' => NewsletterSubscriber::STATUS_ACTIVE,
            'token' => NewsletterSubscriber::generateToken(),
            'source' => NewsletterSubscriber::SOURCE_IMPORT,
        ]);
        $subscribersTable->saveOrFail($subscriber);

        $service = new NewsletterCampaignService();
        $campaign = $service->create(['subject' => 'Dezember-Ausgabe', 'blocks' => [['type' => 'text', 'html' => '<p>Inhalt</p>']]]);

        // Testmail geht über die Queue
        $service->sendTest($campaign, 'probe@example.test');
        $this->runAndAssertQueue();

        // Kampagne geht direkt über den Transport (NewsletterBatchTask)
        $this->assertEquals(1, $service->start($service->get($campaign->id)));
        $result = $service->processBatch($campaign->id, false);
        $this->assertEquals(1, $result['sent']);
        $this->assertMailCount(2);

        $mailLogs = $this->getMailLogs();
        $this->assertCount(2, $mailLogs);
        foreach ($mailLogs as $mailLog) {
            $this->assertEquals(MailLog::STATUS_SENT, $mailLog->status);
            $this->assertEquals(MailLog::TYPE_NEWSLETTER, $mailLog->mail_type);
        }
        $this->assertEquals('probe@example.test', $mailLogs[0]->to_emails);
        $this->assertEquals('[Test] Dezember-Ausgabe', $mailLogs[0]->subject);
        $this->assertNotNull($mailLogs[0]->queued_job_id);
        $this->assertEquals('leserin@example.test', $mailLogs[1]->to_emails);
        $this->assertEquals('Dezember-Ausgabe', $mailLogs[1]->subject);
        $this->assertNull($mailLogs[1]->queued_job_id);
        $this->assertStringNotContainsString((string)$subscriber->token, (string)$mailLogs[1]->body_html);
    }

    public function testDirectSendFailureIsLoggedAndRethrown(): void
    {
        $this->useFailingTransport();
        $message = new Message();
        $message->setFrom('shop@example.com')->setTo('someone@example.com')->setSubject('Backup')->setBodyText('x');

        $thrown = false;
        try {
            TransportFactory::get('default')->send($message);
        } catch (SocketException $e) {
            $thrown = true;
        }
        $this->assertTrue($thrown, 'the original exception must reach the caller');

        $mailLog = $this->getMailLogs()[0];
        $this->assertEquals(MailLog::STATUS_FAILED, $mailLog->status);
        $this->assertStringContainsString('554 Message rejected', (string)$mailLog->error_message);
    }

    public function testLoggingErrorDoesNotPreventSending(): void
    {
        $this->getTableLocator()->get('MailLogs')->setTable('fcs_mail_logs_does_not_exist');

        $this->queueTestMail(Configure::read('test.loginEmailCustomer'));
        $this->runAndAssertQueue();
        $this->assertMailCount(1);
        $this->assertMailSentTo(Configure::read('test.loginEmailCustomer'));

        $log = (string)file_get_contents(ROOT . DS . 'logs' . DS . 'error.log') . (string)file_get_contents(ROOT . DS . 'logs' . DS . 'cli-error.log');
        $this->assertStringContainsString('Mail-Protokoll: Eintrag konnte nicht geschrieben werden', $log);
        $this->resetLogs();
    }

    public function testLoggingCanBeSwitchedOff(): void
    {
        $this->changeConfiguration('FCS_MAIL_LOG_RETENTION_HOURS', 0);
        $this->queueTestMail(Configure::read('test.loginEmailCustomer'));
        $this->runAndAssertQueue();
        $this->assertMailCount(1);
        $this->assertCount(0, $this->getMailLogs());
    }

    public function testPasswordResetLinkAndNewPasswordAreMasked(): void
    {
        $this->post($this->Slug->getNewPasswordRequest(), [
            'Customers' => [
                'email' => Configure::read('test.loginEmailCustomer'),
            ],
        ]);
        $this->runAndAssertQueue();
        $customer = $this->getTableLocator()->get('Customers')->get(Configure::read('test.customerId'));
        $code = (string)$customer->activate_new_password_code;
        $this->assertNotEmpty($code);
        $this->assertStringContainsString($code, TestEmailTransport::getMessages()[0]->getBodyHtml());

        $this->get($this->Slug->getActivateNewPassword($code));
        $this->runAndAssertQueue();
        preg_match_all('/\<b\>(.*)\<\/b\>/', TestEmailTransport::getMessages()[1]->getBodyHtml(), $matches);
        $plainTextPassword = $matches[1][0];
        $this->assertNotEmpty($plainTextPassword);

        $mailLogs = $this->getMailLogs();
        $this->assertCount(2, $mailLogs);
        $this->assertEquals('new_password_request_successful', $mailLogs[0]->mail_type);
        $this->assertEquals('new_password_activation_successful', $mailLogs[1]->mail_type);
        foreach ($mailLogs as $mailLog) {
            $this->assertEquals(MailLog::STATUS_SENT, $mailLog->status);
            $this->assertStringNotContainsString($code, (string)$mailLog->body_html);
            $this->assertStringNotContainsString($plainTextPassword, (string)$mailLog->body_html);
        }
        $this->assertStringContainsString(MailLogService::MASK, (string)$mailLogs[0]->body_html);
        $this->assertStringContainsString(MailLogService::MASK, (string)$mailLogs[1]->body_html);
    }

    public function testMask(): void
    {
        $html = '<a href="https://shop.test/customers/activateEmailAddress/abc123def">x</a> '
            . 'https://shop.test/neues-passwort-aktivieren/zzz999?x=1 '
            . 'https://shop.test/newsletter/bestaetigen/tok_en-1 '
            . 'Passwort: Geheim123!';
        $masked = (string)MailLogService::mask($html, ['Geheim123!']);
        $this->assertStringNotContainsString('abc123def', $masked);
        $this->assertStringNotContainsString('zzz999', $masked);
        $this->assertStringNotContainsString('tok_en-1', $masked);
        $this->assertStringNotContainsString('Geheim123!', $masked);
        $this->assertStringContainsString('/neues-passwort-aktivieren/' . MailLogService::MASK . '?x=1', $masked);
        $this->assertEquals(['Geheim123', 'abcdef123'], MailLogService::collectMaskValues([
            'newPassword' => 'Geheim123',
            'activateNewPasswordCode' => 'abcdef123',
            'postcode' => '4020-12345',
            'shortCode' => 'abc',
            'appName' => 'FoodCoop Test',
        ]));
    }

    private function insertMailLog(DateTime $created): int
    {
        $mailLogsTable = $this->getTableLocator()->get('MailLogs');
        $mailLog = $mailLogsTable->newEntity([], ['validate' => false]);
        $mailLog->status = MailLog::STATUS_SENT;
        $mailLog->subject = 'Alt ' . $created->format('Y-m-d H:i');
        $mailLog->to_emails = 'someone@example.com';
        $mailLog->body_html = '<p>Inhalt</p>';
        $mailLog->attempts = 1;
        $mailLog->created = $created;
        $mailLog->modified = $created;
        $mailLog->transport_message_id = 'ses-alt-' . $created->format('YmdHis');
        $mailLogsTable->saveOrFail($mailLog);
        return $mailLog->id;
    }

    public function testCleanupCronjobDeletesExpiredEntries(): void
    {
        $oldId = $this->insertMailLog(DateTime::now()->subHours(73));
        $recentId = $this->insertMailLog(DateTime::now()->subHours(71));

        // SES-Meldungen zur alten Mail: Zustellmeldung läuft mit dem Protokoll ab, Bounce hat eine eigene Frist
        $mailLogsTable = $this->getTableLocator()->get('MailLogs');
        $oldSesMessageId = $mailLogsTable->get($oldId)->transport_message_id;
        $sesEventsTable = $this->getTableLocator()->get('SesEvents');
        $sesEventsTable->getConnection()->execute('DELETE FROM fcs_ses_events');
        foreach (['delivery', 'bounce_transient'] as $type) {
            $sesEventsTable->saveOrFail($sesEventsTable->newEntity([
                'type' => $type,
                'email' => 'someone@example.com',
                'raw_message_id' => 'sns-alt-' . $type,
                'ses_message_id' => $oldSesMessageId,
                'created' => DateTime::now()->subHours(73),
            ]));
        }

        $this->exec('cleanup_mail_logs');
        $this->assertExitSuccess();

        $this->assertFalse($mailLogsTable->exists(['id' => $oldId]));
        $this->assertTrue($mailLogsTable->exists(['id' => $recentId]));
        $this->assertFalse($sesEventsTable->exists(['ses_message_id' => $oldSesMessageId, 'type' => 'delivery']));
        $this->assertTrue($sesEventsTable->exists(['ses_message_id' => $oldSesMessageId, 'type' => 'bounce_transient']));
    }

    public function testCleanupRespectsConfiguredRetention(): void
    {
        $this->changeConfiguration('FCS_MAIL_LOG_RETENTION_HOURS', 2);
        $oldId = $this->insertMailLog(DateTime::now()->subHours(3));
        $recentId = $this->insertMailLog(DateTime::now()->subMinutes(30));

        $this->exec('cleanup_mail_logs');

        $mailLogsTable = $this->getTableLocator()->get('MailLogs');
        $this->assertFalse($mailLogsTable->exists(['id' => $oldId]));
        $this->assertTrue($mailLogsTable->exists(['id' => $recentId]));
    }

    public function testExpiredEntriesAreDeletedWhenNewMailIsLoggedWithoutCronjob(): void
    {
        $oldId = $this->insertMailLog(DateTime::now()->subDays(10));
        $this->queueTestMail('someone@example.com');
        $this->assertFalse($this->getTableLocator()->get('MailLogs')->exists(['id' => $oldId]));
        $this->assertCount(1, $this->getMailLogs());
    }

    public function testCleanupIsRegisteredAsCronjob(): void
    {
        $this->assertEquals(\App\Command\CleanupMailLogsCommand::class, \App\Command\CronCommandFactory::get('CleanupMailLogs'));
    }

}
