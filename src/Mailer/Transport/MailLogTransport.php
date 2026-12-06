<?php
declare(strict_types=1);

namespace App\Mailer\Transport;

use App\Services\MailLog\MailLogService;
use Cake\Mailer\AbstractTransport;
use Cake\Mailer\Message;
use Throwable;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Hülle um jeden Mail-Transport (siehe MailLogTransportRegistry): leitet den Versand unverändert an den
 * eigentlichen Transport weiter und schreibt danach ins Mail-Protokoll. Damit wird jede Mail erfasst,
 * egal ob sie über die Queue (AppEmailTask), den Newsletter-Versand oder direkt über einen Mailer geht.
 * Fehler beim Protokollieren werden im MailLogService abgefangen und verhindern den Versand nie.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class MailLogTransport extends AbstractTransport
{

    public function __construct(protected AbstractTransport $transport, protected string $transportName)
    {
        parent::__construct($transport->getConfig());
    }

    public function getInnerTransport(): AbstractTransport
    {
        return $this->transport;
    }

    public function getTransportName(): string
    {
        return $this->transportName;
    }

    public function send(Message $message): array
    {
        try {
            $result = $this->transport->send($message);
        } catch (Throwable $e) {
            MailLogService::onTransportFailure($message, $this->transportName, $e);
            throw $e;
        }

        $responseLines = [];
        if ($this->transport instanceof RecordingSmtpTransport) {
            $responseLines = $this->transport->getLastDataResponse();
        }
        MailLogService::onTransportSuccess($message, $this->transportName, $responseLines);

        return $result;
    }

    /**
     * Weitere Methoden des eigentlichen Transports (z. B. SmtpTransport::getLastResponse()) bleiben erreichbar.
     *
     * @param array<mixed> $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->transport->{$method}(...$arguments);
    }

}
