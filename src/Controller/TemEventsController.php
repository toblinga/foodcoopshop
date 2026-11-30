<?php
declare(strict_types=1);

namespace App\Controller;

use App\Services\Ses\SesEventProcessor;
use App\Services\Tem\TemEventAdapter;
use App\Services\Tem\TemWebhookVerifier;
use Cake\Event\EventInterface;
use Cake\Http\Response;
use Cake\Log\Log;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Rückkanal für Scaleway Transactional Email (nur POST, ohne Login und ohne CSRF-Token).
 * Die Signatur wird vor jeder Auswertung geprüft (siehe TemWebhookVerifier, Signaturverfahren noch offen).
 * Die eigentliche Sperrlogik liegt im SesEventProcessor, hierher kommen Ereignisse über TemEventAdapter.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class TemEventsController extends AppController
{

    // Webhooks senden kein Formular-Token; die Echtheit ergibt sich aus der Signatur
    public bool $formProtectionEnabled = false;

    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);
        $this->Authentication->allowUnauthenticated(['receive']);
    }

    public function receive(): Response
    {
        $this->getRequest()->allowMethod(['post']);

        $rawBody = (string)$this->getRequest()->getBody();
        $verifier = new TemWebhookVerifier();
        if (!$verifier->verify($rawBody, $this->getRequest()->getHeaderLine(TemWebhookVerifier::SIGNATURE_HEADER))) {
            return $this->reject(403, (string)$verifier->getLastError());
        }

        $event = json_decode($rawBody, true);
        if (!is_array($event)) {
            return $this->reject(400, 'kein gueltiges JSON');
        }

        $snsMessage = (new TemEventAdapter())->toSnsMessage($event, $rawBody);
        if ($snsMessage !== null) {
            $result = (new SesEventProcessor())->process($snsMessage);
            Log::info('TEM-Rueckkanal: ' . json_encode($result));
        }

        return $this->getResponse()->withStatus(200)->withStringBody('OK');
    }

    private function reject(int $status, string $reason): Response
    {
        Log::warning('TEM-Rueckkanal abgelehnt (' . $status . '): ' . $reason);
        return $this->getResponse()->withStatus($status)->withStringBody($status === 400 ? 'Bad Request' : 'Forbidden');
    }

}
