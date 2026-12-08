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
use Cake\Core\Configure;
use Cake\Http\Response;

/**
 * /api/v1/taxes – tax rates of the shop (read only, permission api.products.read).
 *
 * `tax_rate` of PATCH/POST /products accepts exactly these rates. 0 % has no row in the table (id 0) and is listed
 * only when the shop allows it (app.isZeroTaxEnabled).
 */
class TaxesController extends ApiAppController
{
    public function index(): Response
    {
        if ($r = $this->requirePermission(P::API_PRODUCTS_READ)) {
            return $r;
        }
        $taxes = [];
        if (Configure::read('app.isZeroTaxEnabled')) {
            $taxes[] = ['id' => 0, 'rate' => 0.0, 'active' => 1];
        }
        $rows = $this->getTableLocator()->get('Taxes')->find()
            ->where(['Taxes.deleted' => APP_OFF])
            ->orderBy(['Taxes.rate' => 'ASC'])
            ->all();
        foreach ($rows as $tax) {
            $taxes[] = ['id' => (int) $tax->id_tax, 'rate' => (float) $tax->rate, 'active' => (int) $tax->active];
        }
        return $this->json(['count' => count($taxes), 'taxes' => $taxes]);
    }
}
