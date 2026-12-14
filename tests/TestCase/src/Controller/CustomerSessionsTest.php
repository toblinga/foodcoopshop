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

use App\Authenticator\AppCookieAuthenticator;
use App\Services\CustomerSessionService;
use App\Services\LoginOtpService;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use App\Test\TestCase\Traits\LoginTrait;
use Cake\Core\Configure;
use Cake\Datasource\EntityInterface;
use Cake\I18n\DateTime;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Aktive Sitzungen. Ein "Browser" ist hier ein Array mit eigener Session, eigenen Cookies und eigenem User-Agent.
 * webroot/.htaccess setzt auf Apache immer HTTP_AUTHORIZATION, auch leer: Die Pruefung muss trotzdem laufen.
 *
 * @phpstan-type Browser array{session: array<string, mixed>, cookies: array<string, string>, userAgent: string, authorization: string|null}
 */
class CustomerSessionsTest extends AppCakeTestCase
{

    use AppIntegrationTestTrait;
    use LoginTrait;

    private const PROFILE_URL = '/admin/customers/profile';

    public function setUp(): void
    {
        parent::setUp();
        $this->getTableLocator()->get('CustomerSessions')->deleteAll([]);
        $_SESSION = [];
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function authorizationHeaders(): array
    {
        return [
            'ohne Header' => [null],
            'leerer Header (Apache)' => [''],
            'ungueltiges Bearer-Token' => ['Bearer unsinn'],
            'ungueltiges Basic-Auth' => ['Basic ' . base64_encode('x:y')],
        ];
    }

    #[DataProvider('authorizationHeaders')]
    public function testLoginCreatesExactlyOneSessionShownAsCurrent(?string $authorization): void
    {
        $browser = $this->loginByForm($this->newBrowser($authorization));
        $this->assertCount(1, $this->rows());

        $browser = $this->request($browser, self::PROFILE_URL);
        $this->assertResponseOk();
        $this->assertResponseContains('class="current-session"');
        $this->assertResponseContains('(' . __('Session_overview_current') . ')');
        $this->assertResponseNotContains(__('Session_overview_none'));

        $this->request($browser, self::PROFILE_URL);
        $this->assertCount(1, $this->rows());
    }

    /**
     * Wer beim Update schon angemeldet ist, hat keinen Eintrag und keine Sitzungsversion in der Session.
     */
    #[DataProvider('authorizationHeaders')]
    public function testExistingLoginWithoutSessionRowStaysLoggedIn(?string $authorization): void
    {
        $this->setCustomerFields(['session_version' => 3]);
        $browser = $this->newBrowser($authorization);
        $browser['session'] = ['Auth' => Configure::read('test.superadminId')];

        for ($i = 0; $i < 3; $i++) {
            $browser = $this->request($browser, self::PROFILE_URL);
            $this->assertResponseOk();
        }
        $this->assertCount(1, $this->rows());
        $this->assertSame(Configure::read('test.superadminId'), $browser['session']['Auth']);
    }

    #[DataProvider('authorizationHeaders')]
    public function testRevokedSessionIsLoggedOut(?string $authorization): void
    {
        $own = $this->loginByForm($this->newBrowser(null, 'Chrome Windows'));
        $other = $this->loginByForm($this->newBrowser($authorization, 'Firefox Linux'), rememberMe: true);
        $this->assertNotEmpty($other['cookies'][AppCookieAuthenticator::COOKIE_NAME]);

        $otherRow = $this->rows()[1];
        $own = $this->request($own, '/customers/revoke-own-customer-session/' . $otherRow->get('id'), []);
        $this->assertResponseCode(302);

        $this->assertIsLoggedOut($other);
        $this->assertIsLoggedIn($own);
    }

    #[DataProvider('authorizationHeaders')]
    public function testPasswordChangeLogsOutOtherDevice(?string $authorization): void
    {
        $own = $this->loginByForm($this->newBrowser($authorization, 'Chrome Windows'));
        $other = $this->loginByForm($this->newBrowser($authorization, 'Firefox Linux'), rememberMe: true);

        $own = $this->request($own, $this->Slug->getChangePassword(), [
            'Customers' => [
                'passwd_old' => Configure::read('test.loginPassword'),
                'passwd_1' => 'Neues-Passwort-2026',
                'passwd_2' => 'Neues-Passwort-2026',
            ],
            'referer' => '/',
        ]);
        $this->assertFlashMessage(__('Your_new_password_has_been_saved_successfully.'));

        $this->assertIsLoggedOut($other);
        $this->assertIsLoggedIn($own);
    }

    public function testEndAllSessions(): void
    {
        $own = $this->loginByForm($this->newBrowser(''));
        $other = $this->loginByForm($this->newBrowser('', 'Firefox Linux'), rememberMe: true);
        $own = $this->request($own, '/customers/revoke-all-own-customer-sessions', []);
        $this->assertRedirectContains($this->Slug->getLogin());

        $this->assertIsLoggedOut($other);
        $this->request($own, self::PROFILE_URL);
        $this->assertRedirectContains($this->Slug->getLogin());

        // danach ist eine neue Anmeldung im selben Browser moeglich
        $this->assertIsLoggedIn($this->loginByForm($own));
    }

    /**
     * Remember-me ohne PHP-Session (z. B. nach dem Update, mehrere Tabs gleichzeitig): gleicher Cookie, ein Eintrag.
     */
    public function testRememberMeLoginWithoutSessionCreatesOneRow(): void
    {
        $browser = $this->loginByForm($this->newBrowser(''), rememberMe: true);
        $this->getTableLocator()->get('CustomerSessions')->deleteAll([]);
        $browser['session'] = [];
        unset($browser['cookies'][CustomerSessionService::COOKIE_NAME]);

        $firstTab = $this->request($browser, self::PROFILE_URL);
        $this->assertResponseOk();
        $secondTab = $this->request($browser, self::PROFILE_URL);
        $this->assertResponseOk();

        $this->assertCount(1, $this->rows());
        $this->assertSame(
            $firstTab['cookies'][CustomerSessionService::COOKIE_NAME],
            $secondTab['cookies'][CustomerSessionService::COOKIE_NAME],
        );
    }

    public function testLoginAgainReusesOwnRowButNeverARevokedOne(): void
    {
        $browser = $this->loginByForm($this->newBrowser(''));
        $browser['session'] = []; // PHP-Session abgelaufen, Cookie FCS_SESSION noch da
        $browser = $this->loginByForm($browser);
        $this->assertCount(1, $this->rows());

        $this->getTableLocator()->get('CustomerSessions')->updateAll(['revoked' => true], []);
        $browser['session'] = [];
        $browser = $this->loginByForm($browser);
        $this->assertCount(2, $this->rows());
        $this->assertIsLoggedIn($browser);
    }

    public function testLogoutRevokesRow(): void
    {
        $browser = $this->loginByForm($this->newBrowser(''), rememberMe: true);
        $this->request($browser, $this->Slug->getLogout());
        $this->assertTrue((bool) $this->rows()[0]->get('revoked'));
    }

    public function testOtpLoginIsShownWithItsMethod(): void
    {
        $customerId = Configure::read('test.customerId');
        $service = new LoginOtpService();
        $otpTable = $this->getTableLocator()->get('LoginOtps');
        $otpTable->deleteAll([]);
        $otpTable->saveOrFail($otpTable->newEntity([
            'id_customer' => $customerId,
            'code_hash' => $service->hashCode('123456'),
            'created' => DateTime::now(),
            'expires' => DateTime::now()->addMinutes(5),
            'attempts' => 0,
        ]));

        $browser = $this->newBrowser('');
        $browser['session'] = [LoginOtpService::SESSION_KEY_CUSTOMER_ID => $customerId];
        $browser = $this->request($browser, '/login-einmal-code/eingeben', ['code' => '123456']);
        $this->assertResponseCode(302);
        $browser = $this->request($browser, self::PROFILE_URL);
        $this->assertResponseOk();
        $this->request($browser, '/');

        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertSame(CustomerSessionService::METHOD_OTP, $rows[0]->get('login_method'));
    }

    /**
     * Sofortbestellung: Eintrag und Pruefung gehoeren zum Konto, das angemeldet ist, nicht zum Mitglied.
     * Nach einer Weiterleitung (Warenkorb leeren) steht das Mitglied noch in der Session.
     */
    public function testInstantOrderKeepsOriginalLogin(): void
    {
        $customerId = Configure::read('test.customerId');
        $this->setCustomerFields(['session_version' => 5], $customerId);

        $browser = $this->loginByForm($this->newBrowser(''));
        $browser = $this->request($browser, '/admin/order-details/initInstantOrder/' . $customerId);
        $browser = $this->request($browser, '/');
        $this->assertResponseOk();
        $browser = $this->request($browser, '/' . __('route_cart') . '/emptyCart');
        $this->assertResponseCode(302);
        $browser = $this->request($browser, '/');
        $this->assertResponseOk();

        $this->assertSame(Configure::read('test.superadminId'), $browser['session']['Auth']);
        $this->assertSame(Configure::read('test.superadminId'), $browser['session']['OriginalIdentity']['id_customer']);
        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertSame(Configure::read('test.superadminId'), $rows[0]->get('id_customer'));
    }

    /**
     * Wird die Sitzung waehrend einer Sofortbestellung beendet, darf sie nicht als das andere Mitglied weiterlaufen.
     */
    public function testRevokedSessionInInstantOrderModeIsLoggedOut(): void
    {
        $browser = $this->loginByForm($this->newBrowser(''));
        $browser = $this->request($browser, '/admin/order-details/initInstantOrder/' . Configure::read('test.customerId'));
        $browser = $this->request($browser, '/');
        $this->getTableLocator()->get('CustomerSessions')->updateAll(['revoked' => true], []);

        $browser = $this->request($browser, '/');
        $this->assertArrayNotHasKey('Auth', $browser['session']);
        $this->assertArrayNotHasKey('OrderIdentity', $browser['session']);
        $this->assertIsLoggedOut($browser);
    }

    public function testRevokedSessionAjaxAndPost(): void
    {
        $browser = $this->loginByForm($this->newBrowser(''));
        $this->getTableLocator()->get('CustomerSessions')->updateAll(['revoked' => true], []);

        $cartProducts = $this->getTableLocator()->get('CartProducts');
        $countBefore = $cartProducts->find()->count();
        $this->request($browser, '/' . __('route_cart') . '/ajaxAdd/', ['productId' => '346', 'amount' => 1], true);
        $this->assertSame(0, json_decode((string) $this->_response->getBody())->status);
        $this->assertSame($countBefore, $cartProducts->find()->count());

        $this->request($browser, self::PROFILE_URL, ['Customers' => ['firstname' => 'Neu']]);
        $this->assertRedirectContains($this->Slug->getLogin());
    }

    public function testApiWithBearerTokenCreatesNoSession(): void
    {
        $token = $this->getTableLocator()->get('ApiTokens')->generate(Configure::read('test.customerId'), 'phone', null);
        $browser = $this->newBrowser('Bearer ' . $token);
        $this->request($browser, '/api/v1/me');
        $this->assertResponseOk();
        $this->request($browser, '/api/v1/me');
        $this->assertResponseOk();
        $this->assertCount(0, $this->rows());

        // auf normalen Seiten meldet das Token niemanden an
        $this->request($browser, self::PROFILE_URL);
        $this->assertRedirectContains($this->Slug->getLogin());
        $this->assertCount(0, $this->rows());
    }

    /**
     * @return Browser
     */
    private function newBrowser(?string $authorization, string $userAgent = 'Chrome Windows'): array
    {
        return ['session' => [], 'cookies' => [], 'userAgent' => $userAgent, 'authorization' => $authorization];
    }

    /**
     * @param Browser $browser
     * @return Browser
     */
    private function loginByForm(array $browser, bool $rememberMe = false): array
    {
        $browser = $this->request($browser, $this->Slug->getLogin(), [
            'email' => Configure::read('test.loginEmailSuperadmin'),
            'passwd' => Configure::read('test.loginPassword'),
            'remember_me' => $rememberMe ? 1 : 0,
        ]);
        $this->assertResponseCode(302);
        $browser = $this->request($browser, '/');
        $this->assertResponseOk();
        return $browser;
    }

    /**
     * @param Browser $browser
     * @param array<string, mixed>|null $postData null = GET
     * @return Browser
     */
    private function request(array $browser, string $url, ?array $postData = null, bool $isAjax = false): array
    {
        $_SESSION = [];
        $this->_session = [];
        $this->_cookie = $browser['cookies'];
        $this->session($browser['session']);

        $headers = ['User-Agent' => $browser['userAgent']];
        if ($browser['authorization'] !== null) {
            $headers['Authorization'] = $browser['authorization'];
        }
        if ($isAjax) {
            $headers += ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];
        }
        $this->_request = [];
        $this->configRequest(['headers' => $headers]);

        if ($postData === null) {
            $this->get($url);
        } else {
            $this->post($url, $postData);
        }

        $browser['session'] = $_SESSION;
        /** @var \Cake\Http\Response $response */
        $response = $this->_response;
        $setCookies = $response->getHeader('Set-Cookie');
        foreach ($response->getCookieCollection() as $cookie) {
            $setCookies[] = $cookie->toHeaderValue();
        }
        foreach ($setCookies as $header) {
            [$name, $value] = explode('=', explode(';', $header)[0], 2);
            if ($value === '' || str_contains($header, '1970')) {
                unset($browser['cookies'][$name]);
            } else {
                $browser['cookies'][$name] = rawurldecode($value);
            }
        }
        return $browser;
    }

    /**
     * @param Browser $browser
     */
    private function assertIsLoggedIn(array $browser): void
    {
        $this->request($browser, self::PROFILE_URL);
        $this->assertResponseOk();
        $this->assertResponseContains('class="current-session"');
    }

    /**
     * Erster Request meldet ab (Weiterleitung auf dieselbe Seite), danach sind auch die Cookies weg.
     *
     * @param Browser $browser
     */
    private function assertIsLoggedOut(array $browser): void
    {
        $browser = $this->request($browser, self::PROFILE_URL);
        $this->assertResponseCode(302);
        $this->assertArrayNotHasKey('Auth', $browser['session']);

        $browser = $this->request($browser, self::PROFILE_URL);
        $this->assertRedirectContains($this->Slug->getLogin());
        $this->assertArrayNotHasKey('Auth', $browser['session']);
        $this->assertArrayNotHasKey(AppCookieAuthenticator::COOKIE_NAME, $browser['cookies']);
        $this->assertArrayNotHasKey(CustomerSessionService::COOKIE_NAME, $browser['cookies']);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function setCustomerFields(array $data, ?int $customerId = null): void
    {
        $this->getTableLocator()->get('Customers')->updateAll($data, [
            'id_customer' => $customerId ?? Configure::read('test.superadminId'),
        ]);
    }

    /**
     * @return array<int, EntityInterface>
     */
    private function rows(): array
    {
        return array_values($this->getTableLocator()->get('CustomerSessions')->find()->orderByAsc('id')->toArray());
    }
}
