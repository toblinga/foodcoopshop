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

    public function testDetailRendersContentInSandboxedIframe(): void
    {
        $id = $this->createMailLog([
            'status' => MailLog::STATUS_FAILED,
            'error_message' => 'SMTP Error: 554 rejected',
            'sent_at' => null,
            'failed_at' => DateTime::now(),
        ]);
        $this->getTableLocator()->get('MailLogEvents')->saveOrFail(
            $this->getTableLocator()->get('MailLogEvents')->newEntity(['mail_log_id' => $id, 'event' => 'failed', 'source' => 'app', 'details' => 'SMTP Error: 554 rejected'], ['accessibleFields' => ['*' => true]])
        );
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
