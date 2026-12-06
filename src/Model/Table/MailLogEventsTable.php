<?php
declare(strict_types=1);

namespace App\Model\Table;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Statusverlauf zum Mail-Protokoll (queued, attempt, sent, failed; später Zustellmeldungen).
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 *
 * @extends \App\Model\Table\AppTable<\App\Model\Entity\MailLogEvent>
 */
class MailLogEventsTable extends AppTable
{

    public function initialize(array $config): void
    {
        $this->setTable('mail_log_events');
        parent::initialize($config);
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp', [
            'events' => [
                'Model.beforeSave' => [
                    'created' => 'new',
                ],
            ],
        ]);
        $this->belongsTo('MailLogs', [
            'foreignKey' => 'mail_log_id',
        ]);
    }

}
