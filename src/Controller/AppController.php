<?php
declare(strict_types=1);

namespace App\Controller;

use App\Services\DataRetention\InactiveCustomerService;
use App\Services\OrderCustomerService;
use App\Authenticator\AppCookieAuthenticator;
use ArrayAccess;
use Authentication\AuthenticationService;
use Authentication\Authenticator\FormAuthenticator;
use App\Services\CustomerSessionService;
use Cake\Http\Cookie\Cookie;
use Cake\I18n\DateTime;
use App\Controller\Component\StringComponent;
use App\Services\OutputFilter\OutputFilterService;
use Cake\Controller\Controller;
use Cake\Core\Configure;
use Cake\Log\Log;
use Cake\Event\EventInterface;
use hisorange\BrowserDetect\Parser as Browser;
use Cake\Http\Response;
use Cake\Routing\Router;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 1.0.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @author        Mario Rothauer <office@foodcoopshop.com>
 * @copyright     Copyright (c) Mario Rothauer, https://www.rothauer-it.com
 * @link          https://www.foodcoopshop.com
 */
class AppController extends Controller
{
#
    public bool $protectEmailAddresses = false;
    public mixed $identity = null;
    public bool $formProtectionEnabled = true;

    public function initialize(): void
    {

        parent::initialize();

        $this->loadComponent('Authentication.Authentication');
        $this->loadComponent('Flash', [
            'clear' => true
        ]);
        $this->loadComponent('String');

        $this->paginate = [
            'limit' => 300000,
            'maxLimit' => 300000
        ];
    }

    public function beforeFilter(EventInterface $event): void
    {

        $identity = $this->getRequest()->getAttribute('identity');
        $this->identity = $identity;
        $this->set('identity', $identity);
        if ($this->checkLoginState()) {
            $this->redirectAfterForcedLogout($event);
        }

        if ($this->identity !== null) {
            $this->registerInactiveCustomerLogin((int)$this->identity->getId());
        }

        if ($this->formProtectionEnabled && !$this->getRequest()->is('json') && !OrderCustomerService::isOrderForDifferentCustomerMode()) {
            $this->loadComponent('FormProtection');
        }

        $isMobile = false;
        $isSafari = false;
        if (PHP_SAPI !== 'cli') {
            /** @phpstan-ignore-next-line */
            $isMobile = Browser::isMobile() && !Browser::isTablet();
            /** @phpstan-ignore-next-line */
            $isSafari = Browser::isSafari();
        }
        $this->set('isMobile', $isMobile);
        $this->set('isSafari', $isSafari);
        parent::beforeFilter($event);
    }

    /**
     * Automatische Löschung inaktiver Kund:innen: Wer nach der Ankündigung angemeldet die Seite nutzt, hat reagiert.
     * Geprüft wird höchstens alle 15 Minuten je Sitzung; Fehler (z. B. Tabelle noch nicht migriert) stören nie.
     */
    protected function registerInactiveCustomerLogin(int $customerId): void
    {
        if ($customerId <= 0) {
            return;
        }
        try {
            $session = $this->getRequest()->getSession();
            $lastCheck = (int)$session->read(InactiveCustomerService::SESSION_KEY_LOGIN_CHECKED);
            if ($lastCheck > time() - InactiveCustomerService::LOGIN_CHECK_INTERVAL_SECONDS) {
                return;
            }
            $session->write(InactiveCustomerService::SESSION_KEY_LOGIN_CHECKED, time());
            InactiveCustomerService::registerLogin($customerId);
        } catch (\Throwable $e) {
            Log::warning('Inactive customer login check failed: ' . $e->getMessage());
        }
    }

    /**
     * Anmeldezustand pruefen. Gilt fuer Passwort- und Einmal-Code-Login gleichermassen, da beide
     * ueber dieselbe Authentication-Identitaet und Session angemeldet werden.
     * - Sitzungsversion: Weicht "FCS.sessionVersion" in der Session von fcs_customer.session_version ab
     *   (Passwortwechsel), wird abgemeldet. Fehlt der Eintrag (z. B. Cookie-Anmeldung in neuer Session),
     *   wird die aktuelle Version uebernommen. Die Cookie-Anmeldung wird zusaetzlich durch den
     *   Passwort-Hash im Cookie-Token ungueltig (AppCookieAuthenticator).
     * - Neue Anmeldung (Formular, Einmal-Code): ein noch gueltiger Eintrag dieses Browsers wird weiterverwendet,
     *   damit je Browser nur ein Eintrag entsteht.
     * - Cookie abgelaufen: War die Sitzung angemeldet (FCS.loggedIn) und ist jetzt keine Identitaet
     *   mehr, erscheint ein Hinweis im aktuellen Request. Es gibt keine Weiterleitung.
     * - Gleitende Verlaengerung: Bei jedem Request mit Cookie wird der Cookie neu gesetzt.
     * Ausgenommen sind nur API-Requests (siehe isBrowserLoginRequest). Ein Authorization-Header allein zaehlt nicht:
     * webroot/.htaccess setzt ihn auf Apache immer (auch leer), und er kaeme auch vom Client.
     *
     * @return bool true, wenn die Anmeldung dieses Browsers beendet wurde (Sitzung beendet oder Passwort geaendert)
     */
    protected function checkLoginState(): bool
    {
        if (!$this->isBrowserLoginRequest()) {
            return false;
        }

        $session = $this->getRequest()->getSession();

        if ($this->identity === null) {
            if ($session->read('FCS.loggedIn') === true) {
                $session->delete('FCS.loggedIn');
                $session->delete('FCS.sessionVersion');
                // sonst meldet FrontendController::beforeFilter die Sitzung als dieses Mitglied an
                $session->delete('OrderIdentity');
                $session->delete('OriginalIdentity');
                $this->Flash->error(__('You_have_been_signed_out.'));
            }
            return false;
        }

        if (!$this->restoreOriginalIdentity()) {
            $this->endCurrentLogin((int) $this->identity->getId(), null);
            $this->Flash->error(__('You_have_been_signed_out.'));
            return true;
        }

        $customerId = (int) $this->identity->getId();
        $sessionService = new CustomerSessionService();
        $userAgent = $this->getRequest()->getHeaderLine('User-Agent');
        $token = CustomerSessionService::getCurrentToken($this->getRequest());

        // Anmeldedaten wurden in genau diesem Request geprueft (Passwort, Barcode)
        $isFormLogin = $this->Authentication->getAuthenticationService()->getAuthenticationProvider() instanceof FormAuthenticator;

        // 1. Sitzungsversion (Passwortwechsel, "alle beenden")
        $currentVersion = (int) $this->identity->get('session_version');
        $sessionVersion = $session->read(CustomerSessionService::SESSION_KEY_VERSION);
        if ($sessionVersion === null || $isFormLogin) {
            $session->write(CustomerSessionService::SESSION_KEY_VERSION, $currentVersion);
        } elseif ((int) $sessionVersion !== $currentVersion) {
            $this->endCurrentLogin($customerId, $token);
            $this->Flash->error(__('You_have_been_signed_out.'));
            return true;
        }

        // 2. Sitzungseintrag: neue Anmeldung anlegen, sonst pruefen ob der Eintrag noch gilt
        $pendingMethod = $session->read(CustomerSessionService::SESSION_KEY_PENDING_LOGIN);
        $session->delete(CustomerSessionService::SESSION_KEY_PENDING_LOGIN);
        if ($isFormLogin) {
            $pendingMethod = CustomerSessionService::METHOD_PASSWORD;
        }
        $row = $token !== null ? $sessionService->findOwnSession($customerId, $token) : null;
        if (is_string($pendingMethod) && $pendingMethod !== '') {
            if ($row !== null && !(bool) $row->get('revoked')) {
                $sessionService->renewSession($row, $pendingMethod, $userAgent);
            } else {
                $token = $sessionService->createSession($customerId, $pendingMethod, $userAgent);
                $row = $sessionService->findOwnSession($customerId, $token);
            }
        } else {
            if ($row === null) {
                // Anmeldung ohne Eintrag (z. B. Altbestand oder Cookie-Anmeldung): Eintrag nachtragen
                $token = $sessionService->createSessionForExistingLogin(
                    $customerId,
                    $userAgent,
                    $this->getRequest()->getCookieParams()[AppCookieAuthenticator::COOKIE_NAME] ?? null,
                );
                $row = $sessionService->findOwnSession($customerId, $token);
            }
            if ($row !== null && (bool) $row->get('revoked')) {
                $this->endCurrentLogin($customerId, $token);
                $this->Flash->error(__('You_have_been_signed_out.'));
                return true;
            }
        }
        if ($row !== null) {
            $sessionService->touchSession($row);
        }

        $session->write(CustomerSessionService::SESSION_KEY_TOKEN, $token);
        $session->write('FCS.loggedIn', true);
        $this->setResponse($this->getResponse()->withCookie(Cookie::create(
            CustomerSessionService::COOKIE_NAME,
            $token,
            [
                'expires' => DateTime::now()->addDays(CustomerSessionService::getRememberMeDays()),
                'path' => '/',
                'httponly' => true,
                'secure' => $this->getRequest()->getUri()->getScheme() === 'https',
                'samesite' => Cookie::SAMESITE_LAX,
            ],
        )));

        // 3. Gleitende Verlaengerung des Remember-me-Cookies
        if (isset($this->getRequest()->getCookieParams()[AppCookieAuthenticator::COOKIE_NAME])) {
            $this->refreshRememberMeCookie();
        }

        return false;
    }

    /**
     * Browser-Anmeldung (Session, Formular, Remember-me-Cookie) oder API?
     * Application::getAuthenticationService entscheidet das anhand der URL: API-Pfade kennen nur Bearer-Token bzw.
     * Basic-Auth und keine Session, alle anderen Pfade beachten den Authorization-Header gar nicht.
     */
    protected function isBrowserLoginRequest(): bool
    {
        $service = $this->getRequest()->getAttribute('authentication');
        return !$service instanceof AuthenticationService || $service->authenticators()->has('AppPrimaryKeySession');
    }

    /**
     * Bestellung fuer ein anderes Mitglied: Innerhalb eines Requests ist dieses Mitglied die Identitaet (siehe
     * FrontendController::beforeFilter). Bricht der Request vor dem Zuruecksetzen ab (Weiterleitung, Fehler), steht es
     * noch in der Session. Geprueft und protokolliert wird aber immer die Anmeldung des urspruenglichen Kontos.
     *
     * @return bool false, wenn es das urspruengliche Konto nicht mehr (aktiv) gibt
     */
    protected function restoreOriginalIdentity(): bool
    {
        $session = $this->getRequest()->getSession();
        $originalIdentity = $session->read('OriginalIdentity');
        if (!$session->check('OrderIdentity') || empty($originalIdentity)
            || (int) $originalIdentity['id_customer'] === (int) $this->identity->getId()) {
            return true;
        }
        $customersTable = $this->getTableLocator()->get('Customers');
        $customer = $customersTable->find('auth')
            ->where([$customersTable->aliasField('id_customer') => (int) $originalIdentity['id_customer']])
            ->first();
        if ($customer === null) {
            return false;
        }
        $this->Authentication->setIdentity($customer);
        Router::setRequest($this->getRequest());
        $this->identity = $this->getRequest()->getAttribute('identity');
        $this->set('identity', $this->identity);
        return true;
    }

    /**
     * Nach dem Abmelden durch checkLoginState() nicht mit der angefragten Aktion weitermachen: Seiten, die eine
     * Anmeldung brauchen, wuerden sonst nur eine Fehlerseite (401) zeigen und die geloeschten Cookies nicht mitschicken.
     * Ajax-Requests erhalten wie Gaeste ihre Fehlermeldung.
     *
     * @param EventInterface<Controller> $event
     */
    protected function redirectAfterForcedLogout(EventInterface $event): void
    {
        $request = $this->getRequest();
        if ($request->is('ajax') || $request->is('json')) {
            return;
        }
        $target = $request->getRequestTarget();
        if (!$request->is('get') || !StringComponent::isLocalRedirectPath($target)) {
            $target = Configure::read('app.slugHelper')->getLogin();
        }
        $event->setResult($this->redirect($target));
    }

    /**
     * Setzt nur den Remember-me-Cookie neu (gleitende Lebensdauer).
     * Bewusst nicht ueber $this->Authentication->setIdentity(): das ruft clearIdentity() und
     * persistIdentity() aller Authenticatoren auf, der SessionAuthenticator erneuert dabei die
     * Session-ID. Bei jedem Request eine neue Session-ID macht jedes FormProtection-Token ungueltig,
     * das mit der vorherigen Session-ID erzeugt wurde (Absenden -> "Bad Request", FormProtectionException).
     */
    protected function refreshRememberMeCookie(): void
    {
        $service = $this->Authentication->getAuthenticationService();
        if (!$service instanceof AuthenticationService || !$service->authenticators()->has('AppCookie')) {
            return;
        }
        $authenticator = $service->authenticators()->get('AppCookie');
        if (!$authenticator instanceof AppCookieAuthenticator || !$this->identity instanceof ArrayAccess) {
            return;
        }
        $result = $authenticator->persistIdentity($this->getRequest(), $this->getResponse(), $this->identity);
        $this->setResponse($result['response']);
    }

    /**
     * Beendet die Anmeldung dieses Browsers: Eintrag revoken, Cookies entfernen, abmelden.
     */
    protected function endCurrentLogin(int $customerId, ?string $token): void
    {
        if ($token !== null) {
            $sessionService = new CustomerSessionService();
            $row = $sessionService->findOwnSession($customerId, $token);
            if ($row !== null) {
                $sessionService->revokeOwnSession($customerId, (int) $row->get('id'));
            }
        }

        $this->Authentication->logout();

        $session = $this->getRequest()->getSession();
        $session->delete('FCS.loggedIn');
        $session->delete(CustomerSessionService::SESSION_KEY_VERSION);
        $session->delete(CustomerSessionService::SESSION_KEY_TOKEN);
        // sonst meldet FrontendController::beforeFilter die Sitzung als dieses Mitglied an
        $session->delete('OrderIdentity');
        $session->delete('OriginalIdentity');
        $this->setResponse($this->getResponse()->withCookie(
            Cookie::create(CustomerSessionService::COOKIE_NAME, '')->withExpired(),
        ));

        $this->identity = null;
        $this->set('identity', null);
    }

    public function afterFilter(EventInterface $event): void
    {
        parent::afterFilter($event);

        $newOutput = $this->response->getBody()->__toString();
        if ($this->protectEmailAddresses) {
            $newOutput = OutputFilterService::protectEmailAdresses($newOutput);
        }
        
        if (Configure::check('app.outputStringReplacements')) {
            $newOutput = OutputFilterService::replace($newOutput, Configure::read('app.outputStringReplacements'));
        }
        $this->response = $this->response->withStringBody($newOutput);
    }

    public function getPreparedReferer(): string
    {
        return htmlspecialchars_decode($this->getRequest()->getData('referer'));
    }

    public function setCurrentFormAsFormReferer(): void
    {
        $this->set('referer', $this->getRequest()->getUri()->getPath());
    }

    public function setFormReferer(): void
    {
        $this->set('referer', !empty($this->getRequest()->getData('referer')) ? $this->getRequest()->getData('referer') : $this->referer());
    }

    /**
     * can be used for returning exceptions as json
     * try {
     *      $this->foo->bar();
     *  } catch (Exception $e) {
     *      return $this->sendAjaxError($e);
     *  }
     */
    protected function sendAjaxError(\Exception $error): Response
    {
        if ($this->getRequest()->is('json')) {
            $this->setResponse($this->getResponse()->withStatus(500));
            $response = [
                'status' => APP_OFF,
                'msg' => $error->getMessage()
            ];
            $this->set(compact('response'));
            return $this->render('/Error/errorjson');
        }
        return $this->response;
    }

}
