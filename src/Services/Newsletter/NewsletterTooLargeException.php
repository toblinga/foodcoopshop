<?php
declare(strict_types=1);

namespace App\Services\Newsletter;

use RuntimeException;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Versand verweigert: Mail ist mindestens so gross wie die Stop-Grenze (FCS_NEWSLETTER_SIZE_STOP_KB).
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class NewsletterTooLargeException extends RuntimeException
{
}
