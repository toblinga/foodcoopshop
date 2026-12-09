<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Services\Redirect\RedirectService;
use ArrayObject;
use Cake\Datasource\EntityInterface;
use Cake\Event\EventInterface;
use Cake\ORM\RulesChecker;
use Cake\Validation\Validator;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Weiterleitungen alter URLs (404-Fallback, siehe RedirectFallbackMiddleware).
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 *
 * @extends \App\Model\Table\AppTable<\App\Model\Entity\Redirect>
 */
class RedirectsTable extends AppTable
{

    public function initialize(array $config): void
    {
        $this->setTable('redirects');
        parent::initialize($config);
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
    }

    /**
     * @param \Cake\Event\EventInterface<\Cake\ORM\Table> $event
     * @param \ArrayObject<string, mixed> $data
     * @param \ArrayObject<string, mixed> $options
     */
    public function beforeMarshal(EventInterface $event, ArrayObject $data, ArrayObject $options): void
    {
        if (isset($data['source_path']) && is_string($data['source_path'])) {
            $data['source_path'] = RedirectService::normalizePath($data['source_path']);
        }
        if (isset($data['target_path']) && is_string($data['target_path'])) {
            $data['target_path'] = trim($data['target_path']);
        }
    }

    /**
     * @param \Cake\Event\EventInterface<\Cake\ORM\Table> $event
     * @param \ArrayObject<string, mixed> $options
     */
    public function afterSave(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        RedirectService::clearCache();
    }

    /**
     * @param \Cake\Event\EventInterface<\Cake\ORM\Table> $event
     * @param \ArrayObject<string, mixed> $options
     */
    public function afterDelete(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        RedirectService::clearCache();
    }

    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->add($rules->isUnique(['source_path'], 'Dieser Quellpfad existiert bereits.'));
        return $rules;
    }

    public function validationDefault(Validator $validator): Validator
    {
        $validator->requirePresence('source_path')
            ->notEmptyString('source_path', 'Bitte einen Quellpfad angeben.')
            ->maxLength('source_path', 255)
            ->add('source_path', 'startsWithSlash', [
                'rule' => fn ($value) => is_string($value) && RedirectService::isValidSource($value),
                'message' => 'Der Quellpfad muss mit "/" beginnen.',
            ]);

        $validator->requirePresence('target_path')
            ->notEmptyString('target_path', 'Bitte einen Zielpfad angeben.')
            ->maxLength('target_path', 255)
            ->add('target_path', 'pathOrHttpsUrl', [
                'rule' => fn ($value) => is_string($value) && RedirectService::isValidTarget($value),
                'message' => 'Das Ziel muss ein Pfad (beginnt mit "/") oder eine https-URL sein.',
            ]);

        $validator->requirePresence('status_code')
            ->inList('status_code', RedirectService::ALLOWED_STATUS_CODES, 'Status muss 301 oder 302 sein.');

        return $validator;
    }

}
