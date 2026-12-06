<?php
declare(strict_types=1);

namespace App\Model\Entity;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Statusverlauf eines Eintrags im Mail-Protokoll. Weitere Ereignisse (z. B. Zustellmeldungen von SES:
 * delivery, bounce, complaint mit source "ses") können später ohne Schemaänderung angehängt werden.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 *
 * @property int $id
 * @property int $mail_log_id
 * @property string $event
 * @property string $source
 * @property string|null $details
 * @property \Cake\I18n\DateTime $created
 */
class MailLogEvent extends AppEntity
{

    public const EVENT_QUEUED = 'queued';
    public const EVENT_ATTEMPT = 'attempt';
    public const EVENT_SENT = 'sent';
    public const EVENT_FAILED = 'failed';

    public const SOURCE_APP = 'app';

    public static function getEventLabel(string $event): string
    {
        return match ($event) {
            self::EVENT_QUEUED => __('Mail_log_event_queued'),
            self::EVENT_ATTEMPT => __('Mail_log_event_attempt'),
            self::EVENT_SENT => __('Mail_log_event_sent'),
            self::EVENT_FAILED => __('Mail_log_event_failed'),
            default => $event,
        };
    }

}
