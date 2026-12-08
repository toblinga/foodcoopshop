<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Hauptschalter der Löschfristen (FCS_DATA_RETENTION_ENABLED, Standard aus).
 * Solange er aus ist, löscht der Cronjob "Löschfristen" nichts und verschickt nichts; Vorschau und Trockenlauf
 * zeigen trotzdem, was gelöscht würde. Das Mail-Protokoll (Cronjob CleanupMailLogs) hängt nicht daran.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */

namespace App\Services\DataRetention;

use App\Services\MailTransportService;

class DataRetentionSettings
{

    public const SETTING = 'FCS_DATA_RETENTION_ENABLED';

    public static function isEnabled(): bool
    {
        return (bool)(int)MailTransportService::readSetting(self::SETTING);
    }

}
