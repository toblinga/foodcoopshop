<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under The MIT License
 * For full copyright and license information, please see the LICENSE.txt
 * Redistributions of files must retain the above copyright notice.
 *
 * @link          https://www.foodcoopshop.com
 */

namespace Api\Controller;

use App\Model\Table\CustomerPermissionsTable as P;
use Cake\Http\Response;

/**
 * /api/v1/categories – product categories (read only, permission api.products.read).
 *
 * The internal categories (root, home and "all products") are left out: every product is always in
 * "all products", so it is neither listed here nor in the category_ids of a product.
 */
class CategoriesController extends ApiAppController
{
    public function index(): Response
    {
        if ($r = $this->requirePermission(P::API_PRODUCTS_READ)) {
            return $r;
        }
        $categoriesTable = $this->getTableLocator()->get('Categories');
        $q = $this->getRequest()->getQueryParams();
        $query = $categoriesTable->find()
            ->where([$categoriesTable->getExcludeCondition()])
            ->orderBy(['Categories.nleft' => 'ASC', 'Categories.name' => 'ASC']);
        if (isset($q['active'])) {
            $query->where(['Categories.active' => (int) $q['active']]);
        }
        $all = $query->all()->toList();

        // path for readable selections ("Obst > Äpfel"), also when the parent itself is filtered out
        $names = [];
        $parents = [];
        foreach ($categoriesTable->find()->select(['id_category', 'id_parent', 'name'])->where([$categoriesTable->getExcludeCondition()])->all() as $c) {
            $names[$c->id_category] = (string) $c->name;
            $parents[$c->id_category] = (int) $c->id_parent;
        }
        $path = function (int $id) use ($names, $parents): string {
            $parts = [];
            $seen = [];
            while (isset($names[$id]) && !isset($seen[$id])) {
                $seen[$id] = true;
                array_unshift($parts, $names[$id]);
                $id = $parents[$id];
            }
            return join(' > ', $parts);
        };

        $categories = array_map(fn($c) => [
            'id' => (int) $c->id_category,
            'name' => (string) $c->name,
            'parent_id' => isset($names[(int) $c->id_parent]) ? (int) $c->id_parent : null,
            'active' => (int) $c->active,
            'path' => $path((int) $c->id_category),
        ], $all);
        return $this->json(['count' => count($categories), 'categories' => $categories]);
    }
}
