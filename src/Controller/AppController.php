<?php
declare(strict_types=1);

namespace App\Controller;

use App\Services\DataRetention\InactiveCustomerService;
use App\Services\OrderCustomerService;
use App\Services\OutputFilter\OutputFilterService;
use Cake\Controller\Controller;
use Cake\Core\Configure;
use Cake\Log\Log;
use Cake\Event\EventInterface;
use hisorange\BrowserDetect\Parser as Browser;
use Cake\Http\Response;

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
        $this->enforceSessionInactivityTimeout();

        if ($identity !== null) {
            $this->registerInactiveCustomerLogin((int)$identity->getId());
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
     * Sitzungs-Inaktivitaet (gilt fuer Passwort- und Einmal-Code-Login gleichermassen, da beide
     * ueber denselben Authentication-Service und dieselbe Session angemeldet werden).
     * Jeder Request eines angemeldeten Kontos setzt "FCS.lastActivity" in der Session neu.
     * Ist der Zeitstempel aelter als FCS_SESSION_INACTIVITY_MINUTES (Standard 60, 0 = aus),
     * wird abgemeldet (Session-Eintrag und Remember-me-Cookie werden entfernt).
     * API-Requests mit Authorization-Header sind ausgenommen.
     */
    protected function enforceSessionInactivityTimeout(): void
    {
        if ($this->identity === null || $this->getRequest()->hasHeader('Authorization')) {
            return;
        }

        $rawMinutes = Configure::read('appDb.FCS_SESSION_INACTIVITY_MINUTES');
        $inactivityMinutes = $rawMinutes === null ? 60 : (int) $rawMinutes;

        $session = $this->getRequest()->getSession();
        $now = time();
        $lastActivity = $session->read('FCS.lastActivity');

        if ($inactivityMinutes > 0 && is_int($lastActivity) && ($now - $lastActivity) > $inactivityMinutes * 60) {
            $this->Authentication->logout();
            $this->identity = null;
            $this->set('identity', null);
            return;
        }

        $session->write('FCS.lastActivity', $now);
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
