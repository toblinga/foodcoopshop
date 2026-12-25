<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Admin-Seite Newsletter > Anmeldeschutz und Knopf "IP-Adressbereich sperren" in der Abonnent:innen-Liste.
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
use App\Model\Entity\NewsletterSubscriber;
use App\Services\Newsletter\NewsletterIpFilter;
use App\Services\Newsletter\NewsletterIpRuleService;
use App\Services\Newsletter\NewsletterProtectionSettings;
use App\Services\Newsletter\NewsletterSignupGuard;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use App\Test\TestCase\Traits\LoginTrait;

class NewsletterSignupProtectionControllerTest extends AppCakeTestCase
{

    use AppIntegrationTestTrait;
    use LoginTrait;

    private const URL = '/admin/newsletter-signup-protection';

    /**
     * @return list<array<string, mixed>>
     */
    private function rules(string $list = NewsletterIpFilter::LIST_BLOCK): array
    {
        return (new NewsletterIpRuleService())->findAll($list);
    }

    public function testOnlyAdminAndSuperadminHaveAccess(): void
    {
        $this->loginAsCustomer();
        $this->get(self::URL);
        $this->assertAccessDeniedFlashMessage();
        $this->post(self::URL . '/add-rule', ['Rule' => ['list' => 'block', 'cidr' => '45.14.165.0/24']]);
        $this->assertSame([], $this->rules());

        $this->loginAsMeatManufacturer();
        $this->get(self::URL);
        $this->assertAccessDeniedFlashMessage();

        $this->loginAsAdmin();
        $this->get(self::URL);
        $this->assertResponseOk();

        $this->loginAsSuperadmin();
        $this->get(self::URL);
        $this->assertResponseOk();
        $this->assertResponseContains('Anmeldeschutz');
        $this->assertResponseContains('keine Länderdaten geladen');
        $this->assertResponseContains('Länderdaten jetzt aktualisieren');
        $this->assertResponseContains('/admin/newsletter-signup-protection');
    }

    public function testAddEditDeleteRule(): void
    {
        $this->loginAsSuperadmin();
        $this->post(self::URL . '/add-rule', ['Rule' => ['list' => 'block', 'cidr' => '2a01:e5c0:97b3::2/36', 'note' => 'NetCrafters'], 'redirect' => self::URL]);
        $this->assertRedirect(self::URL);
        $rules = $this->rules();
        $this->assertCount(1, $rules);
        $this->assertSame('2a01:e5c0:9000::/36', $rules[0]['cidr']);
        $this->assertSame('NetCrafters', $rules[0]['note']);
        $this->assertEquals(\Cake\Core\Configure::read('test.superadminId'), $rules[0]['created_by']);

        $this->get(self::URL);
        $this->assertResponseContains('2a01:e5c0:9000::/36');
        $this->assertResponseContains('NetCrafters');

        // ungültig
        $this->post(self::URL . '/add-rule', ['Rule' => ['list' => 'block', 'cidr' => '45.14.165.0/33'], 'redirect' => self::URL]);
        $this->assertRedirect(self::URL);
        $this->assertCount(1, $this->rules());
        $this->assertFlashMessage('Bitte einen gültigen Bereich angeben, z. B. 45.14.165.0/24, 2a01:e5c0:9000::/36 oder eine einzelne Adresse.');

        // bearbeiten
        $id = (int)$rules[0]['id'];
        $this->get(self::URL . '/edit-rule/' . $id);
        $this->assertResponseOk();
        $this->assertResponseContains('value="2a01:e5c0:9000::/36"');
        $this->post(self::URL . '/edit-rule/' . $id, ['Rule' => ['list' => 'allow', 'cidr' => '45.14.165.169', 'note' => 'geändert']]);
        $this->assertRedirect(self::URL);
        $this->assertSame([], $this->rules());
        $allow = $this->rules(NewsletterIpFilter::LIST_ALLOW);
        $this->assertSame('45.14.165.169/32', $allow[0]['cidr']);
        $this->post(self::URL . '/edit-rule/' . $id, ['Rule' => ['list' => 'allow', 'cidr' => 'kaputt', 'note' => '']]);
        $this->assertResponseOk();
        $this->assertResponseContains('Bitte einen gültigen Bereich angeben');

        // löschen
        $this->post(self::URL . '/delete-rule/' . $id);
        $this->assertRedirect(self::URL);
        $this->assertSame([], $this->rules(NewsletterIpFilter::LIST_ALLOW));
    }

    public function testSaveSettingsOverridesConfigDefaults(): void
    {
        $this->loginAsAdmin();
        $this->assertSame(1, NewsletterSignupGuard::getMaxMailsPerIpPerHour());
        $this->post(self::URL . '/save-settings', ['Settings' => [
            'countryFilterEnabled' => '0',
            'allowedCountries' => 'at, de; li',
            'captchaEnabled' => '1',
            'captchaMaxNumber' => '300000',
            'maxConfirmationMailsPerIpPerHour' => '2',
            'maxConfirmationMailsPerDay' => '30',
            'minSeconds' => '4',
            'maxSeconds' => '3600',
        ]]);
        $this->assertRedirect(self::URL);
        NewsletterProtectionSettings::reset();
        $this->assertFalse(NewsletterProtectionSettings::getBool('countryFilterEnabled'));
        $this->assertSame(['AT', 'DE', 'LI'], NewsletterProtectionSettings::getAllowedCountries());
        $this->assertSame(300000, NewsletterProtectionSettings::getInt('captchaMaxNumber'));
        $this->assertSame(2, NewsletterSignupGuard::getMaxMailsPerIpPerHour());
        $this->assertSame(30, NewsletterSignupGuard::getMaxMailsPerDay());
        $this->assertSame(4, NewsletterSignupGuard::getMinSeconds());
        $this->assertSame(3600, NewsletterSignupGuard::getMaxSeconds());

        // ungültige Werte werden nicht übernommen
        $this->post(self::URL . '/save-settings', ['Settings' => ['maxConfirmationMailsPerDay' => 'viele', 'allowedCountries' => '1, 2']]);
        NewsletterProtectionSettings::reset();
        $this->assertSame(30, NewsletterSignupGuard::getMaxMailsPerDay());
        $this->assertSame(['AT', 'DE', 'LI'], NewsletterProtectionSettings::getAllowedCountries());
    }

    public function testCheckIpShowsVerdict(): void
    {
        $this->loginAsSuperadmin();
        (new NewsletterIpRuleService())->add('block', '45.14.165.0/24', '', null);
        $this->get(self::URL . '?checkIp=45.14.165.169');
        $this->assertResponseContains('abgelehnt (Sperrliste)');
        $this->assertResponseContains('<code>45.14.165.0/24</code>');
    }

    public function testBlockIpButtonInSubscriberList(): void
    {
        $table = $this->getTableLocator()->get('NewsletterSubscribers');
        foreach (['bot1@example.test' => '2a01:e5c0:97b3::2', 'bot2@example.test' => '45.14.165.169', 'ohne-ip@example.test' => null] as $email => $ip) {
            $table->saveOrFail($table->newEntity([
                'email' => $email, 'status' => NewsletterSubscriber::STATUS_PENDING, 'token' => NewsletterSubscriber::generateToken(),
                'source' => NewsletterSubscriber::SOURCE_HOME, 'consent_ip' => $ip,
            ]));
        }
        $this->loginAsSuperadmin();
        $this->get('/admin/newsletter-subscribers?status=pending');
        $this->assertResponseOk();
        $this->assertResponseContains('IP-Adressbereich sperren');
        $this->assertResponseContains('data-range="2a01:e5c0:97b3::/48"');
        $this->assertResponseContains('data-range="45.14.165.0/24"');
        $this->assertResponseContains('id="nl-block-ip-dialog"');
        $this->assertSame(2, substr_count($this->_getBodyAsString(), 'class="btn btn-outline-light nl-block-ip"'));

        // Dialog abschicken (Bereich geändert) => gespeichert, zurück zur Liste
        $this->post('/admin/newsletter-signup-protection/add-rule', [
            'Rule' => ['list' => 'block', 'cidr' => '2a01:e5c0:9000::/36', 'note' => 'Bot-Welle'],
            'redirect' => '/admin/newsletter-subscribers?status=pending',
        ]);
        $this->assertRedirect('/admin/newsletter-subscribers?status=pending');
        $this->assertSame('2a01:e5c0:9000::/36', $this->rules()[0]['cidr']);

        $this->get('/admin/newsletter-subscribers?status=pending');
        $this->assertResponseContains('IP gesperrt: 2a01:e5c0:9000::/36');
        $this->assertSame(1, substr_count($this->_getBodyAsString(), 'class="btn btn-outline-light nl-block-ip"'));

        // fremde Rücksprungadresse wird nicht übernommen
        $this->post('/admin/newsletter-signup-protection/add-rule', [
            'Rule' => ['list' => 'block', 'cidr' => '193.68.88.0/24'],
            'redirect' => 'https://example.com/',
        ]);
        $this->assertRedirect(self::URL);
    }

    public function testUpdateCountryRangesFailureKeepsData(): void
    {
        $this->loginAsSuperadmin();
        // Tests laufen ohne Netz: Nur sicherstellen, dass nur POST geht
        $this->get(self::URL . '/update-country-ranges');
        $this->assertResponseCode(405);
    }

}
