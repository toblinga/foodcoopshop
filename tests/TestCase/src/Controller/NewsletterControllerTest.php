<?php
declare(strict_types=1);

use App\Model\Entity\NewsletterSubscriber;
use App\Services\MailLog\MailLogService;
use App\Services\Newsletter\NewsletterCaptchaService;
use App\Services\Newsletter\NewsletterProtectionSettings;
use App\Services\Newsletter\NewsletterIpFilter;
use App\Services\Newsletter\NewsletterCampaignService;
use App\Services\Newsletter\NewsletterSignupGuard;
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
        Cache::clear(); // Zähler (Abmeldelinks je IP, Tageslimit-Warnung) zurücksetzen
        $this->changeConfiguration('FCS_NEWSLETTER_ENABLED', 1);
        NewsletterProtectionSettings::reset();
    }

    /**
     * Gültige ALTCHA-Lösung, wie sie das Widget im Browser mitschickt (kleine Schwierigkeit, damit der Test schnell ist).
     */
    public static function solvedCaptcha(): string
    {
        return (string)NewsletterCaptchaService::solve(NewsletterCaptchaService::createChallenge(50));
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
                // Formular vor 10 Sekunden geladen
                'ts' => NewsletterSignupGuard::createTimestampToken(time() - 10),
                NewsletterCaptchaService::FIELD => self::solvedCaptcha(),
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

    private function countSubscribers(): int
    {
        return $this->getTableLocator()->get('NewsletterSubscribers')->find()->count();
    }

    public function testFormContainsSignedTimestampAndInvisibleHoneypot(): void
    {
        foreach (['/' => 'teaser', '/newsletter' => 'page'] as $url => $variant) {
            $this->get($url);
            $this->assertResponseOk();
            $body = (string)$this->_response->getBody();
            $this->assertMatchesRegularExpression('/name="Newsletter\[ts\]"[^>]*value="\d+\.[a-f0-9]{64}"|value="\d+\.[a-f0-9]{64}"[^>]*name="Newsletter\[ts\]"/', $body, $url);
            $this->assertMatchesRegularExpression('/<div class="newsletter-hp" aria-hidden="true">/', $body, $url);
            $this->assertMatchesRegularExpression('/id="newsletter-' . $variant . '-website"[^>]*tabindex="-1"|tabindex="-1"[^>]*id="newsletter-' . $variant . '-website"/', $body, $url);
        }
    }

    public function testHoneypotIsLogged(): void
    {
        $this->postSubscribe(['website' => 'http://spam.example.com']);
        $this->assertRedirect('/newsletter/danke');
        $this->assertEquals(0, $this->countSubscribers());
        $this->assertLogContains(NewsletterSignupGuard::LOG_PREFIX . ': honeypot');
    }

    public function testMissingOrForgedTimestampPretendsSuccessButStoresNothing(): void
    {
        $this->postSubscribe(['ts' => '']);
        $this->assertRedirect('/newsletter/danke');

        // Zeitstempel ohne passende Signatur (z. B. selbst gebaut oder Zeit verändert)
        $valid = NewsletterSignupGuard::createTimestampToken(time() - 10);
        [$time, $hmac] = explode('.', $valid);
        $this->postSubscribe(['ts' => ((int)$time - 100) . '.' . $hmac]);
        $this->assertRedirect('/newsletter/danke');
        $this->postSubscribe(['ts' => 'kaputt']);
        $this->assertRedirect('/newsletter/danke');

        $this->assertEquals(0, $this->countSubscribers());
        $this->runAndAssertQueue();
        $this->assertNoMailSent();
        $this->assertLogContains('timestamp_missing');
        $this->assertLogContains('timestamp_invalid');
    }

    public function testTooFastSubmitPretendsSuccessButStoresNothing(): void
    {
        $this->postSubscribe(['ts' => NewsletterSignupGuard::createTimestampToken(time() - 1)]);
        $this->assertRedirect('/newsletter/danke');
        // Zeitstempel aus der Zukunft zählt auch als zu schnell
        $this->postSubscribe(['ts' => NewsletterSignupGuard::createTimestampToken(time() + 600)]);
        $this->assertRedirect('/newsletter/danke');
        $this->assertEquals(0, $this->countSubscribers());
        $this->assertLogContains('too_fast');
    }

    public function testExpiredFormAsksToSubmitAgainAndKeepsInput(): void
    {
        $this->postSubscribe(['ts' => NewsletterSignupGuard::createTimestampToken(time() - 7201)]);
        $this->assertResponseOk();
        $this->assertResponseContains('Das Formular war zu lange geöffnet. Bitte schicke es noch einmal ab.');
        $this->assertResponseContains('value="Jürgen"');
        $this->assertEquals(0, $this->countSubscribers());

        // neues Formular mit frischem Zeitstempel => klappt
        $this->postSubscribe();
        $this->assertRedirect('/newsletter/danke');
        $this->assertEquals(1, $this->countSubscribers());
    }

    public function testNameTestIsNotBlocked(): void
    {
        $this->postSubscribe(['first_name' => 'Test']);
        $this->assertRedirect('/newsletter/danke');
        $this->assertEquals('Test', $this->getSubscriber('neue.abonnentin@example.test')->first_name);
    }

    public function testConfirmationMailsPerIpDefaultIsOne(): void
    {
        $this->configRequest(['environment' => ['REMOTE_ADDR' => '192.0.2.11']]);
        $this->postSubscribe(['email' => 'eins@example.test']);
        $this->postSubscribe(['email' => 'zwei@example.test']);
        $this->assertNotNull($this->getSubscriber('eins@example.test'));
        $this->assertNull($this->getSubscriber('zwei@example.test'));
        $this->assertLogContains(NewsletterSignupGuard::LOG_PREFIX . ': ip_limit');
    }

    public function testConfirmationMailsPerIpAreLimited(): void
    {
        // Wert von der Admin-Seite (Datenbank) geht dem Standard 1 vor
        NewsletterProtectionSettings::set('maxConfirmationMailsPerIpPerHour', '3');
        $this->configRequest(['environment' => ['REMOTE_ADDR' => '192.0.2.10']]);
        for ($i = 1; $i <= 5; $i++) {
            $this->postSubscribe(['email' => 'ip' . $i . '@example.test']);
            $this->assertRedirect('/newsletter/danke');
        }
        // 3 je IP und Stunde, der Rest still verworfen
        $this->assertEquals(3, $this->countSubscribers());
        $this->assertNull($this->getSubscriber('ip4@example.test'));
        $this->runAndAssertQueue();
        $this->assertMailCount(3);
        $this->assertLogContains(NewsletterSignupGuard::LOG_PREFIX . ': ip_limit');

        // andere IP darf weiter
        $this->configRequest(['environment' => ['REMOTE_ADDR' => '203.0.113.7']]);
        $this->postSubscribe(['email' => 'andere-ip@example.test']);
        $this->assertNotNull($this->getSubscriber('andere-ip@example.test'));

        // nach einer Stunde wieder frei
        $this->getTableLocator()->get('NewsletterSubscribers')->updateAll(
            ['confirmation_sent_at' => DateTime::now()->subMinutes(61)],
            ['email LIKE' => 'ip%@example.test'],
        );
        $this->configRequest(['environment' => ['REMOTE_ADDR' => '192.0.2.10']]);
        $this->postSubscribe(['email' => 'ip4@example.test']);
        $this->assertNotNull($this->getSubscriber('ip4@example.test'));
    }

    public function testConfirmationMailsPerDayAreLimitedAndWarnedOnce(): void
    {
        Configure::write('app.newsletterSignupProtection.maxConfirmationMailsPerDay', 4);
        for ($i = 1; $i <= 6; $i++) {
            // jede Anmeldung von einer anderen IP, damit nur das Tageslimit greift
            $this->configRequest(['environment' => ['REMOTE_ADDR' => '198.51.100.' . $i]]);
            $this->postSubscribe(['email' => 'tag' . $i . '@example.test']);
            $this->assertRedirect('/newsletter/danke');
        }
        $this->assertEquals(4, $this->countSubscribers());
        $this->assertNull($this->getSubscriber('tag5@example.test'));
        $this->assertLogContains(NewsletterSignupGuard::LOG_PREFIX . ': daily_limit');
        $this->assertLogContains('Tageslimit von 4 Bestätigungsmails');

        // Anmeldungen aus dem Kundenkonto zählen nicht mit und sind nicht betroffen
        $this->getTableLocator()->get('NewsletterSubscribers')->updateAll(
            ['source' => NewsletterSubscriber::SOURCE_CUSTOMER_ACCOUNT],
            ['email' => 'tag1@example.test'],
        );
        $this->configRequest(['environment' => ['REMOTE_ADDR' => '198.51.100.99']]);
        $this->postSubscribe(['email' => 'tag7@example.test']);
        $this->assertNotNull($this->getSubscriber('tag7@example.test'));
    }

    public function testPendingAddressIsNotMailedAgainWithin24Hours(): void
    {
        $this->postSubscribe();
        $subscribersTable = $this->getTableLocator()->get('NewsletterSubscribers');
        $subscriber = $this->getSubscriber('neue.abonnentin@example.test');

        // nach 2 Stunden (früher: neue Mail nach 60 Minuten) weiterhin keine zweite Mail
        $subscribersTable->updateAll(['confirmation_sent_at' => DateTime::now()->subHours(2)], ['id' => $subscriber->id]);
        $this->postSubscribe();
        $this->assertRedirect('/newsletter/danke');
        $this->assertLogContains(NewsletterSignupGuard::LOG_PREFIX . ': recently_mailed');
        $this->runAndAssertQueue();
        $this->assertMailCount(1);

        // nach 25 Stunden darf die Bestätigung erneut verschickt werden
        $subscribersTable->updateAll(['confirmation_sent_at' => DateTime::now()->subHours(25)], ['id' => $subscriber->id]);
        $this->postSubscribe();
        $this->runAndAssertQueue();
        $this->assertMailCount(2);
    }

    public function testRejectedAttemptsDoNotLogPersonalData(): void
    {
        $this->postSubscribe(['ts' => '']);
        $this->postSubscribe(['website' => 'x']);
        $log = $this->readLogs();
        $this->assertStringContainsString(NewsletterSignupGuard::LOG_PREFIX . ': timestamp_missing (Formular: Startseite)', $log);
        foreach (['abonnentin', 'Jürgen', '127.0.0.1'] as $needle) {
            $this->assertStringNotContainsStringIgnoringCase($needle, $log);
        }
    }

    private function readLogs(): string
    {
        $log = '';
        foreach (['debug', 'error', 'cli-debug', 'cli-error'] as $name) {
            $file = ROOT . DS . 'logs' . DS . $name . '.log';
            $log .= is_file($file) ? (string)file_get_contents($file) : '';
        }
        return $log;
    }

    private function assertLogContains(string $needle): void
    {
        $this->assertStringContainsString($needle, $this->readLogs());
    }

    public function testConsentAndValidEmailAreRequired(): void
    {
        $this->postSubscribe(['consent' => '0', 'email' => 'kein-at-zeichen']);
        $this->assertResponseOk();
        $this->assertResponseContains('Bitte gib eine gültige E-Mail-Adresse ein.');
        $this->assertResponseContains('Bitte bestätige die Einwilligung.');
        $this->assertEquals(0, $this->getTableLocator()->get('NewsletterSubscribers')->find()->count());
    }

    public function testManySubmitsShowNoVisibleLimitAndActiveAddressGetsNoMail(): void
    {
        // keine sichtbare Sperre "zu viele Anmeldungen": Bots sollen nicht merken, dass sie gebremst werden
        NewsletterProtectionSettings::set('maxConfirmationMailsPerIpPerHour', '3');
        $this->configRequest(['environment' => ['REMOTE_ADDR' => '192.0.2.20']]);
        for ($i = 0; $i < 15; $i++) {
            $this->postSubscribe(['email' => 'rate' . $i . '@example.test']);
            $this->assertRedirect('/newsletter/danke');
        }
        // gebremst wird still über die Bestätigungsmails (3 je IP und Stunde)
        $this->assertEquals(3, $this->countSubscribers());

        // eine bereits aktive Adresse immer wieder abschicken löst keine Mail aus und ändert nichts
        $subscribersTable = $this->getTableLocator()->get('NewsletterSubscribers');
        $subscribersTable->updateAll(['status' => NewsletterSubscriber::STATUS_ACTIVE], ['email' => 'rate0@example.test']);
        $before = $this->getSubscriber('rate0@example.test');
        $this->runAndAssertQueue();
        $this->cleanupEmailTrait();
        \Cake\TestSuite\TestEmailTransport::replaceAllTransports();
        for ($i = 0; $i < 15; $i++) {
            $this->configRequest(['environment' => ['REMOTE_ADDR' => '198.51.100.' . ($i + 1)]]);
            $this->postSubscribe(['email' => 'rate0@example.test']);
            $this->assertRedirect('/newsletter/danke');
        }
        $this->runAndAssertQueue();
        $this->assertNoMailSent();
        $after = $this->getSubscriber('rate0@example.test');
        $this->assertEquals(NewsletterSubscriber::STATUS_ACTIVE, $after->status);
        $this->assertEquals($before->consent_ip, $after->consent_ip);
        $this->assertEquals($before->token, $after->token);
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
        $this->post('/newsletter/abmelden', ['Newsletter' => ['email' => $email, 'website' => $website, NewsletterCaptchaService::FIELD => self::solvedCaptcha()]]);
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

    public function testUnsubscribeRequestLinksPerIpAreLimitedSilently(): void
    {
        $cacheWasEnabled = Cache::enabled();
        Cache::enable(); // im Debug-Modus ist der Cache aus
        Cache::clear();
        try {
            $this->assertUnsubscribeRequestLinksPerIpAreLimitedSilently();
        } finally {
            Cache::clear();
            if (!$cacheWasEnabled) {
                Cache::disable();
            }
        }
    }

    private function assertUnsubscribeRequestLinksPerIpAreLimitedSilently(): void
    {
        $countMails = fn(): int => $this->getTableLocator()->get('Queue.QueuedJobs')->find()->where(['job_task' => 'AppEmail'])->count();
        for ($i = 1; $i <= 5; $i++) {
            $this->createSubscriber('aktiv' . $i . '@example.test', NewsletterSubscriber::STATUS_ACTIVE);
        }
        $this->configRequest(['environment' => ['REMOTE_ADDR' => '192.0.2.30']]);
        // Anfragen ohne Mail (unbekannte Adressen) zählen nicht
        for ($i = 0; $i < 15; $i++) {
            $this->postUnsubscribeRequest('unbekannt' . $i . '@example.test');
            $this->assertResponseContains(self::UNSUBSCRIBE_ANSWER);
        }
        $answers = [];
        for ($i = 1; $i <= 5; $i++) {
            $this->postUnsubscribeRequest('aktiv' . $i . '@example.test');
            $this->assertResponseCode(200);
            // keine sichtbare Sperre, immer dieselbe Antwort
            $this->assertResponseContains(self::UNSUBSCRIBE_ANSWER);
            $this->assertResponseNotContains('Zu viele');
            $answers[] = $this->getAnswerHtml();
        }
        $this->assertCount(1, array_unique($answers));
        // 3 Abmeldelinks je IP und Stunde, der Rest still verworfen
        $this->assertEquals(3, $countMails());
        $this->assertLogContains(NewsletterSignupGuard::LOG_PREFIX . ': unsubscribe_link_ip_limit');

        // andere IP darf weiter
        $this->configRequest(['environment' => ['REMOTE_ADDR' => '203.0.113.7']]);
        $this->postUnsubscribeRequest('aktiv5@example.test');
        $this->assertEquals(4, $countMails());

        // Anmeldung ist davon unabhängig
        $this->postSubscribe();
        $this->assertRedirect('/newsletter/danke');
        $this->assertNotNull($this->getSubscriber('neue.abonnentin@example.test'));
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

    /**
     * configRequest() mischt Arrays (array_merge_recursive): mehrere Aufrufe ergäben ein Array aus Adressen.
     */
    private function setClientIp(string $ip): void
    {
        $this->_request['environment']['REMOTE_ADDR'] = $ip;
    }

    private function importCountrySample(): void
    {
        (new \App\Services\Newsletter\NewsletterCountryRangeImporter())->import(TESTS . 'config' . DS . 'data' . DS . 'ripe-delegated-sample.txt', 1);
    }

    public function testBlockedIpRangeIsSilentlyDiscardedBeforeEverythingElse(): void
    {
        (new \App\Services\Newsletter\NewsletterIpRuleService())->add('block', '2a01:e5c0:9000::/36', 'Bot', null);
        $this->setClientIp('2a01:e5c0:97b3::2');
        // auch ohne Zeitstempel und Captcha: die IP-Sperre kommt zuerst
        $this->postSubscribe(['ts' => '', NewsletterCaptchaService::FIELD => '']);
        $this->assertRedirect('/newsletter/danke');
        $this->assertEquals(0, $this->countSubscribers());
        $this->runAndAssertQueue();
        $this->assertNoMailSent();
        $log = $this->readLogs();
        $this->assertStringContainsString(NewsletterSignupGuard::LOG_PREFIX . ': ip_blocked (Formular: Startseite)', $log);
        $this->assertStringNotContainsString('timestamp_missing', $log);
        $this->assertStringNotContainsString('2a01', $log);
        $this->assertStringNotContainsString('abonnentin', $log);
    }

    public function testOnlyDachAddressesMaySubscribe(): void
    {
        $this->importCountrySample();
        foreach (['2a01:e5c0:97b3::2', '45.14.165.169', '193.68.88.118', '193.148.57.106'] as $i => $ip) {
            $this->setClientIp($ip);
            $this->postSubscribe(['email' => 'ausland' . $i . '@example.test']);
            $this->assertRedirect('/newsletter/danke');
        }
        $this->assertEquals(0, $this->countSubscribers());
        $this->assertStringContainsString(NewsletterSignupGuard::LOG_PREFIX . ': country_not_allowed', $this->readLogs());

        // Österreich (A1-Bereich laut RIPE) darf
        $this->setClientIp('80.122.33.44');
        $this->postSubscribe(['email' => 'aus-wien@example.test']);
        $this->assertNotNull($this->getSubscriber('aus-wien@example.test'));

        // Ausnahmeliste
        (new \App\Services\Newsletter\NewsletterIpRuleService())->add('allow', '193.148.57.0/24', 'Partner', null);
        $this->setClientIp('193.148.57.106');
        $this->postSubscribe(['email' => 'ausnahme@example.test']);
        $this->assertNotNull($this->getSubscriber('ausnahme@example.test'));

        // Filter aus
        NewsletterProtectionSettings::set('countryFilterEnabled', '0');
        $this->setClientIp('2a01:e5c0:95f2::2');
        $this->postSubscribe(['email' => 'ohne-filter@example.test']);
        $this->assertNotNull($this->getSubscriber('ohne-filter@example.test'));
    }

    public function testWithoutCountryDataSignupStillWorks(): void
    {
        NewsletterIpFilter::resetNoCountryDataWarning();
        $this->setClientIp('2a01:e5c0:97b3::2');
        $this->postSubscribe();
        $this->assertNotNull($this->getSubscriber('neue.abonnentin@example.test'));
        $this->assertStringContainsString('keine Länderdaten geladen', $this->readLogs());
    }

    public function testCaptchaIsRequiredAndRenderedInBothForms(): void
    {
        $this->get('/');
        $this->assertResponseContains('<altcha-widget');
        $this->assertResponseContains('vendor/altcha/altcha.min.js');
        $this->assertResponseContains('auto="onsubmit"');
        $this->get('/newsletter');
        $this->assertResponseContains('<altcha-widget');
        $this->get('/newsletter/abmelden');
        $this->assertResponseContains('<altcha-widget');

        $this->postSubscribe([NewsletterCaptchaService::FIELD => '']);
        $this->assertRedirect('/newsletter/danke');
        $this->postSubscribe([NewsletterCaptchaService::FIELD => base64_encode('{"algorithm":"SHA-256"}')]);
        $this->assertRedirect('/newsletter/danke');
        $this->assertEquals(0, $this->countSubscribers());
        $this->assertStringContainsString(NewsletterSignupGuard::LOG_PREFIX . ': captcha_failed (Formular: Startseite)', $this->readLogs());

        // dieselbe Lösung zweimal: nur einmal gültig
        $payload = self::solvedCaptcha();
        $this->postSubscribe([NewsletterCaptchaService::FIELD => $payload]);
        $this->assertEquals(1, $this->countSubscribers());
        $this->postSubscribe(['email' => 'zweite@example.test', NewsletterCaptchaService::FIELD => $payload]);
        $this->assertNull($this->getSubscriber('zweite@example.test'));

        // ausgeschaltet: kein Widget, keine Prüfung
        NewsletterProtectionSettings::set('captchaEnabled', '0');
        $this->get('/newsletter');
        $this->assertResponseNotContains('<altcha-widget');
        $this->postSubscribe(['email' => 'ohne-captcha@example.test', NewsletterCaptchaService::FIELD => '']);
        $this->assertNotNull($this->getSubscriber('ohne-captcha@example.test'));
    }

    public function testUnsubscribeLinkRequestWithoutCaptchaIsSilentlyDiscarded(): void
    {
        $this->createSubscriber('aktiv-ohne-captcha@example.test', NewsletterSubscriber::STATUS_ACTIVE);
        $this->post('/newsletter/abmelden', ['Newsletter' => ['email' => 'aktiv-ohne-captcha@example.test', 'website' => '']]);
        $this->assertResponseCode(200);
        $this->assertResponseContains(self::UNSUBSCRIBE_ANSWER);
        $this->runAndAssertQueue();
        $this->assertNoMailSent();
        $this->assertStringContainsString(NewsletterSignupGuard::LOG_PREFIX . ': captcha_failed (Formular: Abmeldelink anfordern)', $this->readLogs());
    }

    public function testBouncedOrSuppressedAddressNeverGetsConfirmationMailAgain(): void
    {
        $this->createSubscriber('unzustellbar-neu@example.test', NewsletterSubscriber::STATUS_BOUNCED);
        (new \App\Model\Table\NewsletterSuppressionsTable())->suppress('beschwerde@example.test', \App\Model\Table\NewsletterSuppressionsTable::REASON_COMPLAINT);
        $this->createSubscriber('beschwerde@example.test', NewsletterSubscriber::STATUS_ACTIVE);
        $this->getTableLocator()->get('NewsletterSubscribers')->updateAll(['status' => NewsletterSubscriber::STATUS_UNSUBSCRIBED], ['email' => 'beschwerde@example.test']);
        (new \App\Model\Table\NewsletterSuppressionsTable())->suppress('nur-gesperrt@example.test', \App\Model\Table\NewsletterSuppressionsTable::REASON_BOUNCE);

        NewsletterProtectionSettings::set('maxConfirmationMailsPerIpPerHour', '10');
        foreach (['unzustellbar-neu@example.test', 'BESCHWERDE@example.test', 'nur-gesperrt@example.test'] as $email) {
            $this->postSubscribe(['email' => $email]);
            $this->assertRedirect('/newsletter/danke');
        }
        $this->runAndAssertQueue();
        $this->assertNoMailSent();
        $this->assertEquals(NewsletterSubscriber::STATUS_BOUNCED, $this->getSubscriber('unzustellbar-neu@example.test')->status);
        $this->assertEquals(NewsletterSubscriber::STATUS_UNSUBSCRIBED, $this->getSubscriber('beschwerde@example.test')->status);
        $this->assertNull($this->getSubscriber('nur-gesperrt@example.test'));
        $log = $this->readLogs();
        $this->assertStringContainsString(NewsletterSignupGuard::LOG_PREFIX . ': undeliverable (Quelle: startseite)', $log);
        $this->assertStringNotContainsString('beschwerde@', $log);

        // auch über das Kundenkonto keine Bestätigungsmail an eine unzustellbare Adresse
        $result = (new \App\Services\Newsletter\NewsletterSubscriberService())->subscribe('unzustellbar-neu@example.test', 'X', NewsletterSubscriber::SOURCE_CUSTOMER_ACCOUNT, null, 'Kundenkonto');
        $this->assertSame(\App\Services\Newsletter\NewsletterSubscriberService::RESULT_UNDELIVERABLE, $result);
    }

    public function testUnsubscribedAddressMaySubscribeAgain(): void
    {
        $old = $this->createSubscriber('wieder-da@example.test', NewsletterSubscriber::STATUS_UNSUBSCRIBED);
        $this->postSubscribe(['email' => 'wieder-da@example.test']);
        $subscriber = $this->getSubscriber('wieder-da@example.test');
        $this->assertEquals(NewsletterSubscriber::STATUS_PENDING, $subscriber->status);
        $this->assertNotEquals($old->token, $subscriber->token);
        $this->runAndAssertQueue();
        $this->assertMailCount(1);
    }

}
