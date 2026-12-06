<?php
declare(strict_types=1);

namespace App\Mailer\Transport;

use Cake\Mailer\Message;
use Cake\Mailer\Transport\SmtpTransport;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * SMTP-Transport wie in CakePHP, merkt sich zusätzlich die Antwort des Servers auf die Mail selbst
 * (DATA, z. B. "250 Ok 0100018c...", bei Amazon SES ist das die SES-Message-ID).
 * Cake setzt die letzte Antwort beim Verbindungsende (QUIT) zurück, deshalb wird sie hier gesichert.
 * Am Versand selbst ändert sich nichts.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class RecordingSmtpTransport extends SmtpTransport
{

    /**
     * @var array<array{code: string, message: string}>
     */
    protected array $lastDataResponse = [];

    /**
     * @return array<array{code: string, message: string}>
     */
    public function getLastDataResponse(): array
    {
        return $this->lastDataResponse;
    }

    public function send(Message $message): array
    {
        $this->lastDataResponse = [];
        return parent::send($message);
    }

    protected function _sendData(Message $message): void
    {
        parent::_sendData($message);
        $this->lastDataResponse = $this->_lastResponse;
    }

}
