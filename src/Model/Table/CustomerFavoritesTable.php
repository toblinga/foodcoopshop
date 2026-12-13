<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Services\FavoriteService;
use Cake\Datasource\EntityInterface;
use Cake\I18n\DateTime;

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

/**
 * Tabelle fcs_customer_favorites (siehe Migration 20261223100000_CreateCustomerFavorites)
 *
 * @extends \App\Model\Table\AppTable<\Cake\Datasource\EntityInterface>
 */
class CustomerFavoritesTable extends AppTable
{

    public function initialize(array $config): void
    {
        $this->setTable('customer_favorites');
        parent::initialize($config);
        $this->setPrimaryKey('id');
        $this->belongsTo('Customers', [
            'foreignKey' => 'customer_id',
        ]);
        $this->belongsTo('Products', [
            'foreignKey' => 'product_id',
        ]);
    }

    /**
     * @return list<int>
     */
    public function getProductIdsByCustomerId(int $customerId): array
    {
        $productIds = $this->find('list', keyField: 'product_id', valueField: 'product_id')
            ->where([$this->aliasField('customer_id') => $customerId])
            ->orderByDesc($this->aliasField('created'))
            ->orderByDesc($this->aliasField('id'))
            ->toArray();
        return array_values(array_map('intval', $productIds));
    }

    public function isFavorite(int $customerId, int $productId): bool
    {
        return $this->exists([
            'customer_id' => $customerId,
            'product_id' => $productId,
        ]);
    }

    public function add(int $customerId, int $productId): bool
    {
        if ($this->isFavorite($customerId, $productId)) {
            return true;
        }
        FavoriteService::resetCache();
        $entity = $this->newEntity([
            'customer_id' => $customerId,
            'product_id' => $productId,
        ]);
        $entity->set('created', DateTime::now());
        // ein gleichzeitiger zweiter Eintrag wird vom eindeutigen Index (Kunde, Produkt) verhindert
        return $this->save($entity) instanceof EntityInterface;
    }

    public function remove(int $customerId, int $productId): void
    {
        FavoriteService::resetCache();
        $this->deleteAll([
            'customer_id' => $customerId,
            'product_id' => $productId,
        ]);
    }

    /**
     * @param list<int>|array<int|string> $productIds
     */
    public function deleteByProductIds(array $productIds): void
    {
        if (empty($productIds)) {
            return;
        }
        FavoriteService::resetCache();
        $this->deleteAll(['product_id IN' => array_map('intval', $productIds)]);
    }

    public function deleteByCustomerId(int $customerId): void
    {
        FavoriteService::resetCache();
        $this->deleteAll(['customer_id' => $customerId]);
    }

}
