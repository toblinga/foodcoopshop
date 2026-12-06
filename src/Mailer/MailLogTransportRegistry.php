<?php
declare(strict_types=1);

namespace App\Mailer;

use App\Mailer\Transport\MailLogTransport;
use App\Mailer\Transport\RecordingSmtpTransport;
use Cake\Mailer\AbstractTransport;
use Cake\Mailer\Transport\SmtpTransport;
use Cake\Mailer\TransportRegistry;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Registry für TransportFactory (gesetzt in config/bootstrap.php): jeder Transport, den die
 * TransportFactory baut, wird in MailLogTransport gehüllt. Alle Mails laufen über TransportFactory
 * (Mailer::deliver(), Queue-EmailTask, Newsletter-Versand), damit ist das Mail-Protokoll an einer Stelle.
 * Smtp wird durch RecordingSmtpTransport ersetzt (gleiches Verhalten, merkt sich die Serverantwort).
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class MailLogTransportRegistry extends TransportRegistry
{

    /**
     * @param array<string, mixed> $config
     */
    protected function _create(object|string $class, string $alias, array $config): AbstractTransport
    {
        if ($class === SmtpTransport::class) {
            $class = RecordingSmtpTransport::class;
        }
        $transport = parent::_create($class, $alias, $config);
        if ($transport instanceof MailLogTransport) {
            return $transport;
        }
        return new MailLogTransport($transport, $alias);
    }

}
