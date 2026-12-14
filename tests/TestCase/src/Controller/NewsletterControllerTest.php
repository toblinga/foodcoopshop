<?php
declare(strict_types=1);

use App\Model\Entity\NewsletterSubscriber;
use App\Services\MailLog\MailLogService;
use App\Services\Newsletter\NewsletterCampaignService;
use App\Services\Newsletter\NewsletterWebviewService;
use App\Test\TestCase\AppCakeTestCase;
use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\TestSuite\EmailTrait;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Öffentliche Newsletter-Seiten: Anmeldung mit Double-Opt-in, Bestätigung, Abmeldung, Abmeldelink anfordern.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class NewsletterControllerTest extends AppCakeTestCase
{

    use EmailTrait;

    public function setUp(): void
    {
        parent::setUp();
        Cache::clear(); // Rate-Limit pro IP zurücksetzen
        $this->changeConfiguration('FCS_NEWSLETTER_ENABLED', 1);
    }

    /**
     * @param array<string, mixed> $override
     */
    private function postSubscribe(array $override = []): void
    {
        $this->post('/newsletter', [
            'Newsletter' => array_merge([
                'form' => 'teaser',
                'email' => '  Neue.Abonnentin@Example.TEST ',
                'first_name' => 'Jürgen',
                'website' => '',
                'consent' => '1',
            ], $override),
        ]);
    }

    private function getSubscriber(string $email): ?NewsletterSubscriber
    {
        /** @var NewsletterSubscriber|null $subscriber */
        $subscriber = $this->getTableLocator()->get('NewsletterSubscribers')->find()->where(['email' => $email])->first();
        return $subscriber;
    }

    public function testPagesAreNotAvailableWhenNewsletterDisabled(): void
    {
        $this->changeConfiguration('FCS_NEWSLETTER_ENABLED', 0);
        $this->get('/newsletter');
        $this->assertResponseCode(404);
    }

    public function testFormIsShownOnHomeAndOwnPage(): void
    {
        $this->get('/');
        $this->assertResponseOk();
        $this->assertResponseContains('id="newsletter-teaser-form"');
        $this->get('/newsletter');
        $this->assertResponseOk();
        $this->assertResponseContains('id="newsletter-page-form"');
    }

    public function testSubscribeCreatesPendingSubscriberAndSendsConfirmationMail(): void
    {
        $this->postSubscribe();
        $this->assertRedirect('/newsletter/danke');

        $subscriber = $this->getSubscriber('neue.abonnentin@example.test');
        $this->assertNotNull($subscriber);
        $this->assertEquals(NewsletterSubscriber::STATUS_PENDING, $subscriber->status);
        $this->assertEquals(NewsletterSubscriber::SOURCE_HOME, $subscriber->source);
        $this->assertEquals('Jürgen', $subscriber->first_name);
        $this->assertNotEmpty($subscriber->consent_at);
        $this->assertStringContainsString('Startseite', (string)$subscriber->consent_text);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $subscriber->token);

        $this->runAndAssertQueue();
        $this->assertMailCount(1);
        $this->assertMailSentTo('neue.abonnentin@example.test');
        $this->assertMailContains('/newsletter/bestaetigen/' . $subscriber->token);
    }

    public function testSubscribeSameAddressTwiceCreatesNoDuplicateAndRevealsNothing(): void
    {
        $this->postSubscribe();
        $this->assertRedirect('/newsletter/danke');
        $this->postSubscribe(['email' => 'NEUE.ABONNENTIN@example.test']);
        $this->assertRedirect('/newsletter/danke');

        $this->assertEquals(1, $this->getTableLocator()->get('NewsletterSubscribers')->find()->count());
        $this->runAndAssertQueue();
        // zweite Bestätigungsmail erst nach einer Stunde
        $this->assertMailCount(1);
    }

    public function testSubscribeActiveAddressSendsNoMail(): void
    {
        $this->postSubscribe();
        $subscriber = $this->getSubscriber('neue.abonnentin@example.test');
        $subscriber->status = NewsletterSubscriber::STATUS_ACTIVE;
        $this->getTableLocator()->get('NewsletterSubscribers')->save($subscriber);
        $this->runAndAssertQueue();
        $this->cleanupEmailTrait();
        \Cake\TestSuite\TestEmailTransport::replaceAllTransports();

        $this->postSubscribe();
        $this->assertRedirect('/newsletter/danke');
        $this->runAndAssertQueue();
        $this->assertNoMailSent();
        $this->assertEquals(NewsletterSubscriber::STATUS_ACTIVE, $this->getSubscriber('neue.abonnentin@example.test')->status);
    }

    public function testHoneypotPretendsSuccessButStoresNothing(): void
    {
        $this->postSubscribe(['website' => 'http://spam.example.com']);
        $this->assertRedirect('/newsletter/danke');
        $this->assertEquals(0, $this->getTableLocator()->get('NewsletterSubscribers')->find()->count());
    }

    public function testConsentAndValidEmailAreRequired(): void
    {
        $this->postSubscribe(['consent' => '0', 'email' => 'kein-at-zeichen']);
        $this->assertResponseOk();
        $this->assertResponseContains('Bitte gib eine gültige E-Mail-Adresse ein.');
        $this->assertResponseContains('Bitte bestätige die Einwilligung.');
        $this->assertEquals(0, $this->getTableLocator()->get('NewsletterSubscribers')->find()->count());
    }

    public function testRateLimitPerIp(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postSubscribe(['email' => 'rate' . $i . '@example.test']);
            $this->assertRedirect('/newsletter/danke');
        }
        $this->postSubscribe(['email' => 'rate-zu-viel@example.test']);
        $this->assertResponseOk();
        $this->assertResponseContains('Zu viele Anmeldungen');
        $this->assertNull($this->getSubscriber('rate-zu-viel@example.test'));
    }

    public function testConfirmActivatesAndLinksCustomer(): void
    {
        $customerEmail = 'fcs-demo-mitglied@mailinator.com';
        $this->postSubscribe(['email' => strtoupper($customerEmail)]);
        $subscriber = $this->getSubscriber($customerEmail);

        // GET (Link-Scanner, Vorschau): zeigt nur den Button, ändert nichts
        $this->get('/newsletter/bestaetigen/' . $subscriber->token);
        $this->assertResponseOk();
        $this->assertResponseContains('Anmeldung bestätigen</button>');
        $this->assertResponseNotContains('deine Anmeldung ist bestätigt');
        $this->get('/newsletter/bestaetigen/' . $subscriber->token);
        $this->assertEquals(NewsletterSubscriber::STATUS_PENDING, $this->getSubscriber($customerEmail)->status);
        $this->assertEquals(0, $this->getTableLocator()->get('Customers')->get(87)->newsletter_enabled);

        // POST (Button): bestätigt
        $this->post('/newsletter/bestaetigen/' . $subscriber->token);
        $this->assertResponseOk();
        $this->assertResponseContains('deine Anmeldung ist bestätigt');

        $subscriber = $this->getSubscriber($customerEmail);
        $this->assertEquals(NewsletterSubscriber::STATUS_ACTIVE, $subscriber->status);
        $this->assertNotEmpty($subscriber->confirmed_at);
        $this->assertEquals(87, $subscriber->id_customer);
        $customer = $this->getTableLocator()->get('Customers')->get(87);
        $this->assertEquals(1, $customer->newsletter_enabled);

        // zweiter Klick: weiterhin ok
        $this->post('/newsletter/bestaetigen/' . $subscriber->token);
        $this->assertResponseContains('deine Anmeldung ist bestätigt');
    }

    public function testExpiredConfirmationLinkAndPurge(): void
    {
        $this->postSubscribe();
        $subscribersTable = $this->getTableLocator()->get('NewsletterSubscribers');
        $subscriber = $this->getSubscriber('neue.abonnentin@example.test');
        $subscribersTable->updateAll(['confirmation_sent_at' => DateTime::now()->subDays(8)], ['id' => $subscriber->id]);

        $this->get('/newsletter/bestaetigen/' . $subscriber->token);
        $this->assertResponseContains('abgelaufen');
        $this->assertEquals(NewsletterSubscriber::STATUS_PENDING, $this->getSubscriber('neue.abonnentin@example.test')->status);

        // Link abgelaufen, aber die Anmeldung bleibt bis zum Ende der Frist (FCS_NEWSLETTER_PENDING_RETENTION_DAYS, 30 Tage)
        $this->exec('newsletter purge_pending');
        $this->assertOutputContains('Gelöscht: 0');
        $subscribersTable->updateAll(['confirmation_sent_at' => DateTime::now()->subDays(31)], ['id' => $subscriber->id]);
        $this->exec('newsletter purge_pending');
        $this->assertOutputContains('Gelöscht: 1');
        $this->assertNull($this->getSubscriber('neue.abonnentin@example.test'));
    }

    public function testInvalidConfirmationToken(): void
    {
        $this->get('/newsletter/bestaetigen/' . str_repeat('a', 64));
        $this->assertResponseOk();
        $this->assertResponseContains('nicht gültig');
    }

    public function testUnsubscribeByLinkAndOneClickPost(): void
    {
        $customerEmail = 'fcs-demo-mitglied@mailinator.com';
        $this->postSubscribe(['email' => $customerEmail]);
        $subscriber = $this->getSubscriber($customerEmail);
        $this->post('/newsletter/bestaetigen/' . $subscriber->token);
        $this->assertEquals(1, $this->getTableLocator()->get('Customers')->get(87)->newsletter_enabled);

        // GET (Link-Scanner, Vorschau): nur Formular, keine Abmeldung
        $this->get('/newsletter/abmelden/' . $subscriber->token);
        $this->assertResponseOk();
        $this->assertResponseContains('Jetzt abmelden');
        $this->assertEquals(NewsletterSubscriber::STATUS_ACTIVE, $this->getSubscriber($customerEmail)->status);
        $this->assertEquals(1, $this->getTableLocator()->get('Customers')->get(87)->newsletter_enabled);

        // RFC 8058: One-Click-POST ohne CSRF- und Formular-Token
        $this->_csrfToken = false;
        $this->_securityToken = false;
        $this->post('/newsletter/abmelden/' . $subscriber->token, ['List-Unsubscribe' => 'One-Click']);
        $this->assertResponseOk();
        $this->assertResponseContains('Du bist abgemeldet.');
        $subscriber = $this->getSubscriber($customerEmail);
        $this->assertEquals(NewsletterSubscriber::STATUS_UNSUBSCRIBED, $subscriber->status);
        $this->assertNotEmpty($subscriber->unsubscribed_at);
        $this->assertEquals(0, $this->getTableLocator()->get('Customers')->get(87)->newsletter_enabled);

        // Formular-POST (Button): HTML-Seite "abgemeldet"; gleiche Antwort bei unbekanntem Token
        $this->post('/newsletter/abmelden/' . $subscriber->token);
        $this->assertResponseOk();
        $this->assertResponseContains('Du bist abgemeldet</h1>');
        $this->post('/newsletter/abmelden/' . str_repeat('b', 64));
        $this->assertResponseOk();
        $this->assertResponseContains('Du bist abgemeldet</h1>');
    }

    private const UNSUBSCRIBE_ANSWER = 'Falls diese Adresse angemeldet ist, bekommst du gleich eine E-Mail mit deinem Abmeldelink.';

    private function createSubscriber(string $email, string $status): NewsletterSubscriber
    {
        $table = $this->getTableLocator()->get('NewsletterSubscribers');
        /** @var NewsletterSubscriber $subscriber */
        $subscriber = $table->newEntity([
            'email' => $email,
            'status' => $status,
            'token' => NewsletterSubscriber::generateToken(),
            'source' => NewsletterSubscriber::SOURCE_IMPORT,
        ]);
        $table->saveOrFail($subscriber);
        return $subscriber;
    }

    private function postUnsubscribeRequest(string $email, string $website = ''): void
    {
        $this->post('/newsletter/abmelden', ['Newsletter' => ['email' => $email, 'website' => $website]]);
    }

    /**
     * Inhalt der Seite ohne Werte, die sich bei jedem Aufruf ändern (CSRF-Token, Zeitstempel).
     */
    private function getAnswerHtml(): string
    {
        $this->assertSame(1, preg_match('#<div class="newsletter-page.*?</div>#s', $this->_getBodyAsString(), $matches));
        return $matches[0] ?? '';
    }

    public function testUnsubscribePageShowsForm(): void
    {
        $this->get('/newsletter/abmelden');
        $this->assertResponseOk();
        $this->assertResponseContains('<h1>Vom Newsletter abmelden</h1>');
        $this->assertResponseContains('Abmeldelink zuschicken</button>');
        $this->assertResponseContains('Helper.init()');

        $this->changeConfiguration('FCS_NEWSLETTER_ENABLED', 0);
        $this->get('/newsletter/abmelden');
        $this->assertResponseCode(404);
    }

    public function testUnsubscribeRequestAnswersAlwaysTheSameAndMailsOnlyActive(): void
    {
        $addresses = [
            'aktiv@example.test' => NewsletterSubscriber::STATUS_ACTIVE,
            'offen@example.test' => NewsletterSubscriber::STATUS_PENDING,
            'weg@example.test' => NewsletterSubscriber::STATUS_UNSUBSCRIBED,
            'unzustellbar@example.test' => NewsletterSubscriber::STATUS_BOUNCED,
        ];
        $tokens = [];
        foreach ($addresses as $email => $status) {
            $tokens[$email] = $this->createSubscriber($email, $status)->token;
        }

        $answers = [];
        foreach (['unbekannt@example.test', 'weg@example.test', 'offen@example.test', 'unzustellbar@example.test', '  AKTIV@Example.TEST '] as $email) {
            $this->postUnsubscribeRequest($email);
            $this->assertResponseCode(200);
            $this->assertResponseContains(self::UNSUBSCRIBE_ANSWER);
            foreach ($tokens as $token) {
                $this->assertResponseNotContains($token);
            }
            $answers[] = $this->getAnswerHtml();
        }
        $this->assertCount(1, array_unique($answers));

        // niemand wird durch die Eingabe abgemeldet
        foreach ($addresses as $email => $status) {
            $this->assertEquals($status, $this->getSubscriber($email)->status);
        }

        // Mail-Protokoll: eigener Typ, Token geschwärzt
        $mailLogs = $this->getTableLocator()->get('MailLogs')->find()->where(['mail_type' => 'newsletter_unsubscribe_link'])->all()->toList();
        $this->assertCount(1, $mailLogs);
        $content = $mailLogs[0]->subject . $mailLogs[0]->body_html . $mailLogs[0]->body_text;
        $this->assertStringContainsString('/newsletter/abmelden/' . MailLogService::MASK, $content);
        $this->assertStringNotContainsString($tokens['aktiv@example.test'], $content);

        $this->runAndAssertQueue();
        $this->assertMailCount(1);
        $this->assertMailSentTo('aktiv@example.test');
        $this->assertMailSubjectContainsAt(0, 'Dein Abmeldelink');
        $this->assertMailContains('/newsletter/abmelden/' . $tokens['aktiv@example.test']);

        // erst die Tokenseite aus der Mail meldet ab
        $this->post('/newsletter/abmelden/' . $tokens['aktiv@example.test']);
        $this->assertResponseContains('Du bist abgemeldet</h1>');
        $this->assertEquals(NewsletterSubscriber::STATUS_UNSUBSCRIBED, $this->getSubscriber('aktiv@example.test')->status);
    }

    public function testUnsubscribeRequestMailsSameAddressOnlyOnceInTenMinutes(): void
    {
        $this->createSubscriber('aktiv@example.test', NewsletterSubscriber::STATUS_ACTIVE);
        $countMails = fn(): int => $this->getTableLocator()->get('Queue.QueuedJobs')->find()->where(['job_task' => 'AppEmail'])->count();

        $this->postUnsubscribeRequest('aktiv@example.test');
        $this->postUnsubscribeRequest('AKTIV@example.test');
        $this->assertResponseCode(200);
        $this->assertResponseContains(self::UNSUBSCRIBE_ANSWER);
        $this->assertEquals(1, $countMails());

        $now = DateTime::now();
        try {
            DateTime::setTestNow($now->addMinutes(9));
            $this->postUnsubscribeRequest('aktiv@example.test');
            $this->assertEquals(1, $countMails());
            DateTime::setTestNow($now->addMinutes(11));
            $this->postUnsubscribeRequest('aktiv@example.test');
            $this->assertEquals(2, $countMails());
        } finally {
            DateTime::setTestNow(null);
        }
    }

    public function testUnsubscribeRequestRateLimitPerIp(): void
    {
        $cacheWasEnabled = Cache::enabled();
        Cache::enable(); // im Debug-Modus ist der Cache aus
        Cache::clear();
        try {
            $this->assertUnsubscribeRequestRateLimitPerIp();
        } finally {
            Cache::clear();
            if (!$cacheWasEnabled) {
                Cache::disable();
            }
        }
    }

    private function assertUnsubscribeRequestRateLimitPerIp(): void
    {
        $this->createSubscriber('aktiv@example.test', NewsletterSubscriber::STATUS_ACTIVE);
        for ($i = 0; $i < 10; $i++) {
            $this->postUnsubscribeRequest('rate' . $i . '@example.test');
            $this->assertResponseContains(self::UNSUBSCRIBE_ANSWER);
        }
        foreach (['aktiv@example.test', 'unbekannt@example.test'] as $email) {
            $this->postUnsubscribeRequest($email);
            $this->assertResponseCode(200);
            $this->assertResponseContains('Zu viele Anfragen');
            $this->assertResponseNotContains(self::UNSUBSCRIBE_ANSWER);
        }
        $this->assertEquals(0, $this->getTableLocator()->get('Queue.QueuedJobs')->find()->where(['job_task' => 'AppEmail'])->count());

        // Anmeldung zählt getrennt
        $this->postSubscribe();
        $this->assertRedirect('/newsletter/danke');
    }

    public function testUnsubscribeRequestHoneypotAndInvalidEmail(): void
    {
        $this->createSubscriber('aktiv@example.test', NewsletterSubscriber::STATUS_ACTIVE);
        $this->postUnsubscribeRequest('aktiv@example.test', 'http://spam.example.com');
        $this->assertResponseCode(200);
        $this->assertResponseContains(self::UNSUBSCRIBE_ANSWER);
        $this->postUnsubscribeRequest('kein-at-zeichen');
        $this->assertResponseCode(200);
        $this->assertResponseContains('Bitte gib eine gültige E-Mail-Adresse ein.');
        $this->assertEquals(0, $this->getTableLocator()->get('Queue.QueuedJobs')->find()->where(['job_task' => 'AppEmail'])->count());
    }

    /**
     * Die CSRF-Ausnahme gilt nur für One-Click-POSTs mit Token, nicht für das Formular.
     */
    public function testUnsubscribeRequestNeedsCsrfToken(): void
    {
        $this->createSubscriber('aktiv@example.test', NewsletterSubscriber::STATUS_ACTIVE);
        $this->_csrfToken = false;
        $this->_securityToken = false;
        foreach (['/newsletter/abmelden', '/newsletter/abmelden/', '/newsletter/abmelden//'] as $url) {
            $this->post($url, ['Newsletter' => ['email' => 'aktiv@example.test', 'website' => '']]);
            $this->assertResponseCode(403, $url);
        }
        $this->assertEquals(0, $this->getTableLocator()->get('Queue.QueuedJobs')->find()->where(['job_task' => 'AppEmail'])->count());

        // mit CSRF-, aber ohne Formular-Token greift FormProtection
        $this->enableCsrfToken();
        $this->postUnsubscribeRequest('aktiv@example.test');
        $this->assertResponseCode(400);
        $this->assertEquals(0, $this->getTableLocator()->get('Queue.QueuedJobs')->find()->where(['job_task' => 'AppEmail'])->count());
    }

    public function testWebviewLinksToUnsubscribePageWithoutToken(): void
    {
        $subscriber = $this->createSubscriber('aktiv@example.test', NewsletterSubscriber::STATUS_ACTIVE);
        $service = new NewsletterCampaignService();
        $campaign = $service->create(['subject' => 'Webansicht', 'blocks' => [['type' => 'text', 'html' => '<p>Inhalt</p>']]]);
        $service->start($campaign);
        $service->processBatch($campaign->id, false);

        $this->get('/newsletter/online/' . $campaign->id . '/' . NewsletterWebviewService::token($campaign->id));
        $this->assertResponseOk();
        $baseUrl = rtrim((string)Configure::read('App.fullBaseUrl'), '/');
        $this->assertResponseContains('href="' . $baseUrl . '/newsletter/abmelden"');
        $this->assertResponseNotContains('href="' . $baseUrl . '/newsletter"');
        $this->assertResponseNotContains($subscriber->token);
    }

}
