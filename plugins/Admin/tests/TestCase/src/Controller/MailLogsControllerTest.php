<?php
declare(strict_types=1);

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
use App\Model\Entity\MailLog;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use App\Test\TestCase\Traits\LoginTrait;
use Cake\Core\Configure;
use Cake\I18n\DateTime;

/**
 * Mail-Protokoll: nur für Superadmins, Suche, Detailansicht.
 */
class MailLogsControllerTest extends AppCakeTestCase
{

    use AppIntegrationTestTrait;
    use LoginTrait;

    /**
     * @param array<string, mixed> $data
     */
    private function createMailLog(array $data): int
    {
        $mailLogsTable = $this->getTableLocator()->get('MailLogs');
        $mailLog = $mailLogsTable->newEntity([], ['validate' => false]);
        foreach (array_merge([
            'status' => MailLog::STATUS_SENT,
            'mail_type' => 'order_successful',
            'from_email' => 'FoodCoop Test <shop@example.com>',
            'to_emails' => Configure::read('test.loginEmailCustomer'),
            'customer_id' => Configure::read('test.customerId'),
            'subject' => 'Bestellbestätigung',
            'body_html' => '<p>Danke für deine Bestellung</p><script>alert(1)</script>',
            'body_text' => 'Danke für deine Bestellung',
            'attempts' => 1,
            'sent_at' => DateTime::now(),
        ], $data) as $field => $value) {
            $mailLog->set($field, $value);
        }
        $mailLogsTable->saveOrFail($mailLog);
        return (int)$mailLog->id;
    }

    public function testAccessOnlyForSuperadmin(): void
    {
        $id = $this->createMailLog([]);

        $this->get($this->Slug->getMailLogs());
        $this->assertRedirectContains($this->Slug->getLogin());

        $this->loginAsCustomer();
        $this->get($this->Slug->getMailLogs());
        $this->assertRedirectContains($this->Slug->getLogin());

        $this->loginAsAdmin();
        $this->get($this->Slug->getMailLogs());
        $this->assertRedirectContains($this->Slug->getLogin());
        $this->get($this->Slug->getMailLogDetail($id));
        $this->assertRedirectContains($this->Slug->getLogin());

        $this->loginAsSuperadmin();
        $this->get($this->Slug->getMailLogs());
        $this->assertResponseOk();
        $this->assertResponseContains('Bestellbestätigung');
        $this->assertResponseContains('72 Stunden');
    }

    public function testSearchByEmailAndName(): void
    {
        $this->createMailLog(['subject' => 'Mail an Mitglied']);
        $this->createMailLog([
            'subject' => 'Mail an jemand anderen',
            'to_emails' => 'jemand@example.com',
            'customer_id' => null,
        ]);
        $this->loginAsSuperadmin();

        $this->get($this->Slug->getMailLogs() . '?q=jemand%40example');
        $this->assertResponseContains('Mail an jemand anderen');
        $this->assertResponseNotContains('Mail an Mitglied');

        $this->get($this->Slug->getMailLogs() . '?q=' . urlencode('Demo Mitglied'));
        $this->assertResponseContains('Mail an Mitglied');
        $this->assertResponseNotContains('Mail an jemand anderen');

        $this->get($this->Slug->getMailLogs() . '?q=' . urlencode('Mitglied Demo'));
        $this->assertResponseContains('Mail an Mitglied');

        $this->get($this->Slug->getMailLogs() . '?status=failed');
        $this->assertResponseContains('Keine Mails gefunden.');
    }

    public function testSesFeedbackIsLinkedByMessageId(): void
    {
        $sesMessageId = '0100018c-linktest-000000';
        $id = $this->createMailLog([
            'subject' => 'Mail mit SES-Rückmeldung',
            'transport' => 'ses',
            'transport_response' => '250 Ok ' . $sesMessageId,
            'transport_message_id' => $sesMessageId,
        ]);
        $otherId = $this->createMailLog(['subject' => 'Mail ohne Rückmeldung', 'transport_message_id' => '0100018c-other-000000']);

        $this->getTableLocator()->get('SesEvents')->getConnection()->execute('DELETE FROM fcs_ses_events');
        $processor = new \App\Services\Ses\SesEventProcessor();
        $processor->process([
            'Type' => 'Notification',
            'MessageId' => 'sns-link-1',
            'Message' => json_encode([
                'eventType' => 'Delivery',
                'mail' => ['messageId' => $sesMessageId],
                'delivery' => ['timestamp' => '2026-12-06T09:00:02.000Z', 'recipients' => ['a@example.test'], 'smtpResponse' => '250 2.0.0 OK'],
            ]),
        ]);
        $processor->process([
            'Type' => 'Notification',
            'MessageId' => 'sns-link-2',
            'Message' => json_encode([
                'notificationType' => 'Bounce',
                'mail' => ['messageId' => $sesMessageId, 'tags' => ['mail_type' => ['newsletter']]],
                'bounce' => [
                    'bounceType' => 'Permanent',
                    'bounceSubType' => 'NoEmail',
                    'timestamp' => '2026-12-06T09:00:05.000Z',
                    'bouncedRecipients' => [['emailAddress' => 'b@example.test', 'diagnosticCode' => 'smtp; 550 5.1.1 user unknown']],
                ],
            ]),
        ]);
        $this->loginAsSuperadmin();

        $this->get($this->Slug->getMailLogDetail($id));
        $this->assertResponseOk();
        $this->assertResponseContains('Rückmeldungen von SES');
        $this->assertResponseContains('Zugestellt');
        $this->assertResponseContains('Bounce dauerhaft');
        $this->assertResponseContains('NoEmail');
        $this->assertResponseContains('smtp; 550 5.1.1 user unknown');
        $this->assertResponseContains('b@example.test');

        $this->get($this->Slug->getMailLogDetail($otherId));
        $this->assertResponseContains('Noch keine Rückmeldung von SES.');
        $this->assertResponseNotContains('Bounce dauerhaft');

        // Liste: Markierungen nur bei der zugeordneten Mail
        $this->get($this->Slug->getMailLogs());
        $this->assertResponseOk();
        $this->assertResponseContains('<span class="ml-badge ses-bad" title="Rückmeldungen von SES">Bounce dauerhaft</span>');
        $this->assertResponseContains('<span class="ml-badge ses-ok" title="Rückmeldungen von SES">Zugestellt</span>');
        $this->assertEquals(1, substr_count((string)$this->_response->getBody(), 'class="ml-ses-markers"'));

        // Seite "Rückmeldungen" bleibt bei Bounce/Complaint
        $this->get('/admin/newsletter-ses-events');
        $this->assertResponseOk();
        $this->assertResponseContains('b@example.test');
        $this->assertResponseNotContains('a@example.test');
    }

    public function testDetailRendersContentInSandboxedIframe(): void
    {
        $id = $this->createMailLog([
            'status' => MailLog::STATUS_FAILED,
            'error_message' => 'SMTP Error: 554 rejected',
            'sent_at' => null,
            'failed_at' => DateTime::now(),
        ]);
        $this->loginAsSuperadmin();

        $this->get($this->Slug->getMailLogDetail($id));
        $this->assertResponseOk();
        $this->assertResponseContains('sandbox=""');
        $this->assertResponseContains('Content-Security-Policy');
        // HTML of the mail is only inside the srcdoc attribute (escaped), never as live markup
        $this->assertResponseNotContains('<script>alert(1)</script>');
        $this->assertResponseContains('&lt;script&gt;alert(1)&lt;/script&gt;');
        $this->assertResponseContains('SMTP Error: 554 rejected');
        $this->assertResponseContains('Demo Mitglied');

        $this->get($this->Slug->getMailLogDetail($id) . '?show=text');
        $this->assertResponseOk();
        $this->assertResponseContains('<pre class="ml-text">Danke für deine Bestellung</pre>');
        $this->assertResponseNotContains('<iframe');
    }

    public function testExpiredEntryIsNotShown(): void
    {
        $id = $this->createMailLog(['subject' => 'Uralte Mail']);
        $this->getTableLocator()->get('MailLogs')->updateAll(['created' => DateTime::now()->subHours(100)], ['id' => $id]);
        $this->loginAsSuperadmin();

        $this->get($this->Slug->getMailLogDetail($id));
        $this->assertResponseCode(404);
        $this->resetLogs();

        $this->get($this->Slug->getMailLogs());
        $this->assertResponseNotContains('Uralte Mail');
        $this->assertFalse($this->getTableLocator()->get('MailLogs')->exists(['id' => $id]));
    }

    public function testRetentionSettingCanBeChanged(): void
    {
        $this->loginAsSuperadmin();
        $this->post($this->Slug->getConfigurationEdit('FCS_MAIL_LOG_RETENTION_HOURS'), [
            'Configurations' => ['value' => '5000'],
            'referer' => '/',
        ]);
        $this->assertResponseContains('Bitte gib eine Zahl zwischen 0 und 2.160 an.');

        $this->post($this->Slug->getConfigurationEdit('FCS_MAIL_LOG_RETENTION_HOURS'), [
            'Configurations' => ['value' => '24'],
            'referer' => '/',
        ]);
        $this->assertEquals('24', $this->getTableLocator()->get('Configurations')->get('FCS_MAIL_LOG_RETENTION_HOURS')->value);
        $this->get($this->Slug->getMailLogs());
        $this->assertResponseContains('24 Stunden');
    }

    public function testSesFeedbackRetentionSettingCanBeChanged(): void
    {
        $this->loginAsSuperadmin();
        $this->post($this->Slug->getConfigurationEdit('FCS_SES_FEEDBACK_RETENTION_DAYS'), [
            'Configurations' => ['value' => '3'],
            'referer' => '/',
        ]);
        $this->assertResponseContains('Bitte gib eine Zahl zwischen 7 und 3.650 an.');

        $this->post($this->Slug->getConfigurationEdit('FCS_SES_FEEDBACK_RETENTION_DAYS'), [
            'Configurations' => ['value' => '60'],
            'referer' => '/',
        ]);
        $this->assertEquals('60', $this->getTableLocator()->get('Configurations')->get('FCS_SES_FEEDBACK_RETENTION_DAYS')->value);
        $this->get('/admin/newsletter-ses-events');
        $this->assertResponseContains('Angezeigt werden die Rückmeldungen der letzten 60 Tage.');
    }

    public function testMenuEntryOnlyForSuperadmin(): void
    {
        $this->loginAsAdmin();
        $this->get($this->Slug->getActionLogsList());
        $this->assertResponseNotContains($this->Slug->getMailLogs());

        $this->loginAsSuperadmin();
        $this->get($this->Slug->getActionLogsList());
        $this->assertResponseContains($this->Slug->getMailLogs());
    }

}
