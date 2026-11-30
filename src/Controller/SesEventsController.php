<?php
declare(strict_types=1);

namespace App\Controller;

use App\Services\Ses\CertificateUnavailableException;
use App\Services\Ses\SesEventProcessor;
use App\Services\Ses\SnsMessageVerifier;
use Cake\Event\EventInterface;
use Cake\Http\Client;
use Cake\Http\Response;
use Cake\Log\Log;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Rueckkanal fuer Amazon SES ueber SNS (nur POST, ohne Login und ohne CSRF-Token).
 * Jede Nachricht wird zuerst per Signatur geprueft. Unsichere Nachrichten werden mit 403 abgelehnt.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class SesEventsController extends AppController
{

    // SNS sendet kein Formular-Token; die Echtheit ergibt sich aus der Signatur
    public bool $formProtectionEnabled = false;

    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);
        $this->Authentication->allowUnauthenticated(['receive']);
    }

    public function receive(): Response
    {
        $this->getRequest()->allowMethod(['post']);

        $headerType = $this->getRequest()->getHeaderLine('x-amz-sns-message-type');
        $message = json_decode((string)$this->getRequest()->getBody(), true);
        if (!is_array($message)) {
            return $this->reject(400, 'kein gueltiges JSON');
        }

        $verifier = new SnsMessageVerifier();
        try {
            $verified = $verifier->verify($message);
        } catch (CertificateUnavailableException $e) {
            // Kein Urteil ueber die Nachricht: Zertifikat gerade nicht abrufbar. 503 laesst SNS wiederholen.
            Log::warning('SES-Rueckkanal: Zertifikat nicht abrufbar, SNS wird wiederholen: ' . $e->getMessage());
            return $this->getResponse()->withStatus(503)->withStringBody('Service Unavailable');
        }
        if (!$verified) {
            return $this->reject(403, $verifier->getLastError());
        }
        if ($headerType !== (string)$message['Type']) {
            return $this->reject(403, 'Nachrichtentyp passt nicht zum Header');
        }

        switch ($message['Type']) {
            case SnsMessageVerifier::TYPE_SUBSCRIPTION_CONFIRMATION:
                $subscribeUrl = (string)($message['SubscribeURL'] ?? '');
                if (!SnsMessageVerifier::isAllowedSubscribeUrl($subscribeUrl)) {
                    return $this->reject(403, 'SubscribeURL ist nicht erlaubt');
                }
                // Bestaetigt das Abo beim Topic; die Antwort von Amazon ist fuer uns nicht entscheidend
                $response = (new Client(['timeout' => 10, 'redirect' => false]))->get($subscribeUrl);
                Log::info('SES-Rueckkanal: Abo bestaetigt, HTTP ' . $response->getStatusCode());
                break;

            case SnsMessageVerifier::TYPE_UNSUBSCRIPTION_CONFIRMATION:
                Log::warning('SES-Rueckkanal: Abo wurde von Amazon beendet');
                break;

            case SnsMessageVerifier::TYPE_NOTIFICATION:
                $result = (new SesEventProcessor())->process($message);
                Log::info('SES-Rueckkanal: ' . json_encode($result));
                break;
        }

        return $this->getResponse()->withStatus(200)->withStringBody('OK');
    }

    private function reject(int $status, string $reason): Response
    {
        Log::warning('SES-Rueckkanal abgelehnt (' . $status . '): ' . $reason);
        return $this->getResponse()->withStatus($status)->withStringBody($status === 400 ? 'Bad Request' : 'Forbidden');
    }

}
