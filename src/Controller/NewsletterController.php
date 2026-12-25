<?php
declare(strict_types=1);

namespace App\Controller;

use App\Model\Entity\NewsletterCampaign;
use App\Model\Entity\NewsletterSubscriber;
use App\Services\Newsletter\NewsletterCaptchaService;
use App\Services\Newsletter\NewsletterIpFilter;
use App\Services\Newsletter\NewsletterProtectionSettings;
use App\Services\Newsletter\NewsletterRenderService;
use App\Services\Newsletter\NewsletterSignupGuard;
use App\Services\Newsletter\NewsletterSubscriberService;
use App\Services\Newsletter\NewsletterWebviewService;
use Cake\Event\EventInterface;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;
use Cake\ORM\TableRegistry;
use Cake\Validation\Validation;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Öffentliche Newsletter-Seiten: Anmeldung (/newsletter), Danke-Seite, Bestätigung, Abmeldung,
 * Abmeldelink anfordern (/newsletter/abmelden).
 * Keine Auskunft, ob eine Adresse bereits in der Liste steht.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class NewsletterController extends FrontendController
{

    public const HONEYPOT_FIELD = 'website';
    public const TIMESTAMP_FIELD = 'ts';

    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);
        NewsletterProtectionSettings::reset();
        $this->Authentication->allowUnauthenticated([
            'index',
            'thanks',
            'confirm',
            'unsubscribe',
            'requestUnsubscribeLink',
            'online',
        ]);
        if ($this->components()->has('FormProtection')) {
            // One-Click-POST aus dem Mailprogramm (RFC 8058) hat kein Formular-Token
            $this->FormProtection->setConfig('unlockedActions', ['confirm', 'unsubscribe']);
        }
        if (!NewsletterSubscriberService::isEnabled()) {
            throw new NotFoundException();
        }
    }

    public function index(): ?Response
    {
        $this->set('title_for_layout', 'Newsletter');
        $this->set('consentText', NewsletterSubscriberService::getConsentText());
        $errors = [];

        if ($this->getRequest()->is('post')) {
            $data = (array)$this->getRequest()->getData('Newsletter');

            $form = $this->getFormSource((string)($data['form'] ?? ''));

            // zuerst: IP-Sperrliste und Länderfilter (nur DACH). Still verwerfen, Danke-Seite wie bei Erfolg
            $ipRejectReason = (new NewsletterIpFilter())->getRejectReason($this->getRequest()->clientIp());
            if ($ipRejectReason !== null) {
                NewsletterSignupGuard::logRejected($ipRejectReason, $form);
                return $this->redirect('/newsletter/danke');
            }

            // Honeypot: Bots füllen das versteckte Feld aus => so tun, als wäre alles gut
            if (trim((string)($data[self::HONEYPOT_FIELD] ?? '')) !== '') {
                NewsletterSignupGuard::logRejected(NewsletterSignupGuard::REASON_HONEYPOT, $form);
                return $this->redirect('/newsletter/danke');
            }

            // Zeitstempel: zu schnell, fehlt oder manipuliert => still verwerfen. Zu alt => freundlich neu abschicken
            // lassen (z. B. Startseite stundenlang offen), das verrät Bots nichts und kostet keine Mail.
            $timestampState = NewsletterSignupGuard::checkTimestampToken((string)($data[self::TIMESTAMP_FIELD] ?? ''));
            if (in_array($timestampState, [
                NewsletterSignupGuard::TIMESTAMP_MISSING,
                NewsletterSignupGuard::TIMESTAMP_INVALID,
                NewsletterSignupGuard::TIMESTAMP_TOO_FAST,
            ], true)) {
                NewsletterSignupGuard::logRejected($timestampState, $form);
                return $this->redirect('/newsletter/danke');
            }

            // ALTCHA (Proof-of-Work im Browser): fehlende oder falsche Lösung => still verwerfen
            if ($timestampState === NewsletterSignupGuard::TIMESTAMP_OK && NewsletterCaptchaService::isEnabled()) {
                $captchaResult = (new NewsletterCaptchaService())->verify((string)($data[NewsletterCaptchaService::FIELD] ?? ''));
                if ($captchaResult !== NewsletterCaptchaService::RESULT_OK) {
                    NewsletterSignupGuard::logRejected(NewsletterSignupGuard::REASON_CAPTCHA_FAILED, $form);
                    return $this->redirect('/newsletter/danke');
                }
            }

            $email = NewsletterSubscriber::normalizeEmail((string)($data['email'] ?? ''));
            $firstName = trim(strip_tags((string)($data['first_name'] ?? '')));
            if ($timestampState === NewsletterSignupGuard::TIMESTAMP_EXPIRED) {
                $errors['form'] = 'Das Formular war zu lange geöffnet. Bitte schicke es noch einmal ab.';
            }
            if ($email === '' || !Validation::email($email) || mb_strlen($email) > 255) {
                $errors['email'] = 'Bitte gib eine gültige E-Mail-Adresse ein.';
            }
            if (empty($data['consent'])) {
                $errors['consent'] = 'Bitte bestätige die Einwilligung.';
            }
            if (mb_strlen($firstName) > 100) {
                $errors['first_name'] = 'Bitte höchstens 100 Zeichen.';
            }

            if (empty($errors)) {
                // Grenzwerte für Bestätigungsmails: still verwerfen, Antwort wie bei echter Anmeldung
                $rejectReason = (new NewsletterSignupGuard())->getRejectReason($email, $this->getRequest()->clientIp());
                if ($rejectReason !== null) {
                    NewsletterSignupGuard::logRejected($rejectReason, $form);
                    return $this->redirect('/newsletter/danke');
                }
            }

            if (empty($errors)) {
                (new NewsletterSubscriberService())->subscribe(
                    $email,
                    $firstName,
                    NewsletterSubscriber::SOURCE_HOME,
                    $this->getRequest()->clientIp(),
                    NewsletterSubscriberService::getConsentText() . ' (Formular: ' . $form . ')',
                );
                // gleiche Antwort, egal ob neu, schon aktiv oder noch offen
                return $this->redirect('/newsletter/danke');
            }
            $this->set('formData', [
                'email' => (string)($data['email'] ?? ''),
                'first_name' => $firstName,
                'consent' => !empty($data['consent']),
            ]);
        }

        $this->set('errors', $errors);
        return null;
    }

    public function thanks(): void
    {
        $this->set('title_for_layout', 'Fast geschafft');
    }

    /**
     * Webansicht: "Diese Mail im Browser ansehen". Nur für versendete Kampagnen mit gültiger Signatur.
     */
    public function online(): ?Response
    {
        $campaignId = (int)$this->getRequest()->getParam('campaignId');
        $token = (string)$this->getRequest()->getParam('token');
        if (!NewsletterWebviewService::isValid($campaignId, $token)) {
            throw new NotFoundException();
        }
        $campaign = TableRegistry::getTableLocator()->get('NewsletterCampaigns')->find()
            ->where(['id' => $campaignId, 'status IN' => [NewsletterCampaign::STATUS_SENDING, NewsletterCampaign::STATUS_SENT]])
            ->first();
        if ($campaign === null) {
            throw new NotFoundException();
        }
        $renderService = new NewsletterRenderService();
        // Ohne Empfänger:in: Platzhalter bekommen die Ersatztexte. Der Link ist weitergebbar, darum kein
        // persönlicher Token: Abmelden führt zur Seite, auf der man sich den Abmeldelink zuschicken lässt
        $html = $renderService->personalize(
            $renderService->render($campaign),
            null,
            NewsletterSubscriberService::getUnsubscribePageUrl(),
            NewsletterWebviewService::url($campaignId),
        );

        return $this->response
            ->withType('html')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow')
            ->withStringBody($html);
    }

    /**
     * GET zeigt nur die Bestätigungsseite mit Button. Erst der POST ändert etwas,
     * damit Link-Scanner von Mailanbietern die Anmeldung nicht auslösen.
     */
    public function confirm(): void
    {
        $token = (string)$this->getRequest()->getParam('token');
        $service = new NewsletterSubscriberService();
        if ($this->getRequest()->is('post')) {
            $result = $service->confirm($token);
        } else {
            $result = $service->checkConfirmable($token);
        }
        $this->set('result', $result);
        $this->set('actionUrl', '/newsletter/bestaetigen/' . $token);
        $this->set('title_for_layout', 'Newsletter bestätigen');
    }

    /**
     * GET zeigt nur das Abmelde-Formular (ohne Änderung). POST meldet ab: der One-Click-POST aus dem
     * Mailprogramm (RFC 8058, Body "List-Unsubscribe=One-Click") bekommt Text, das Formular eine HTML-Seite.
     */
    public function unsubscribe(): ?Response
    {
        $token = (string)$this->getRequest()->getParam('token');
        $service = new NewsletterSubscriberService();

        if ($this->getRequest()->is('post')) {
            // unbekannte Tokens bekommen dieselbe Antwort (keine Auskunft nach außen)
            $service->unsubscribeByToken($token);
            if ((string)$this->getRequest()->getData('List-Unsubscribe') === 'One-Click') {
                return $this->getResponse()
                    ->withType('text/plain')
                    ->withStringBody('Du bist abgemeldet.');
            }
            $this->set('done', true);
        } else {
            $this->set('done', false);
        }
        $this->set('actionUrl', '/newsletter/abmelden/' . $token);
        $this->set('title_for_layout', 'Vom Newsletter abmelden');
        return null;
    }

    /**
     * Abmelden ohne persönlichen Link (Webansicht, Testmail): schickt den Abmeldelink an die eingegebene Adresse.
     * Trägt niemanden aus, sonst könnte man fremde Adressen abmelden. Antwort immer gleich, egal ob die Adresse
     * angemeldet ist.
     */
    public function requestUnsubscribeLink(): void
    {
        $this->set('title_for_layout', 'Vom Newsletter abmelden');
        $done = false;
        $error = '';
        $formEmail = '';

        if ($this->getRequest()->is('post')) {
            $data = (array)$this->getRequest()->getData('Newsletter');
            $formEmail = (string)($data['email'] ?? '');
            $email = NewsletterSubscriber::normalizeEmail($formEmail);

            if (trim((string)($data[self::HONEYPOT_FIELD] ?? '')) !== '') {
                // Honeypot: Bots füllen das versteckte Feld aus => so tun, als wäre alles gut
                $done = true;
            } elseif (NewsletterCaptchaService::isEnabled()
                && (new NewsletterCaptchaService())->verify((string)($data[NewsletterCaptchaService::FIELD] ?? '')) !== NewsletterCaptchaService::RESULT_OK) {
                // still verwerfen, Antwort wie bei echter Anfrage
                NewsletterSignupGuard::logRejected(NewsletterSignupGuard::REASON_CAPTCHA_FAILED, 'Abmeldelink anfordern');
                $done = true;
            } elseif ($email === '' || !Validation::email($email) || mb_strlen($email) > 255) {
                $error = 'Bitte gib eine gültige E-Mail-Adresse ein.';
            } elseif (NewsletterSignupGuard::isUnsubscribeLinkIpLimitReached($this->getRequest()->clientIp())) {
                // still verwerfen, Antwort wie bei echter Anfrage
                NewsletterSignupGuard::logRejected(NewsletterSignupGuard::REASON_UNSUBSCRIBE_LINK_IP_LIMIT, 'Abmeldelink anfordern');
                $done = true;
            } else {
                $result = (new NewsletterSubscriberService())->requestUnsubscribeLink($email);
                if ($result === NewsletterSubscriberService::RESULT_UNSUBSCRIBE_LINK_SENT) {
                    NewsletterSignupGuard::countUnsubscribeLinkMail($this->getRequest()->clientIp());
                }
                $done = true;
            }
        }

        $this->set('done', $done);
        $this->set('error', $error);
        $this->set('formEmail', $formEmail);
    }

    private function getFormSource(string $form): string
    {
        return $form === 'teaser' ? 'Startseite' : 'Seite /newsletter';
    }

}
