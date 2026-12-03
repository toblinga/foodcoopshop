<?php
declare(strict_types=1);

namespace App\Services\Newsletter\SpamCheck;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
interface LinkProbeInterface
{

    /**
     * Ziel wurde bewusst nicht abgerufen (z. B. interne Adresse), kein Fehlerbefund.
     */
    public const NOT_CHECKED = -1;

    /**
     * HTTP-Status des Linkziels (nach Weiterleitungen), 0 = nicht erreichbar, NOT_CHECKED = nicht abgerufen.
     */
    public function status(string $url, int $timeout): int;

}
