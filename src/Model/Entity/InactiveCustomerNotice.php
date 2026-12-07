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
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 *
 * @property int $id
 * @property int $customer_id
 * @property \Cake\I18n\DateTime|null $notified
 * @property \Cake\I18n\DateTime|null $mail_sent
 * @property \Cake\I18n\DateTime|null $reacted
 * @property string|null $reaction
 * @property string|null $blocked_reason
 * @property \Cake\I18n\DateTime|null $blocked_since
 * @property \Cake\I18n\DateTime|null $blocked_reported
 * @property \Cake\I18n\DateTime $created
 * @property \Cake\I18n\DateTime $modified
 */
class InactiveCustomerNotice extends AppEntity
{

    public const REACTION_LOGIN = 'login';
    public const REACTION_ORDER = 'order';
    public const REACTION_REACTIVATED = 'reactivated';

    /**
     * @var array<string, bool>
     */
    protected array $_accessible = [
        '*' => true,
        'id' => false,
    ];

    /**
     * Ankündigung offen: verschickt bzw. eingereiht und noch keine Reaktion.
     */
    public function isPending(): bool
    {
        return $this->notified !== null && $this->reacted === null;
    }

}
