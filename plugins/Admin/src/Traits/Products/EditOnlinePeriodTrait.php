<?php
declare(strict_types=1);

namespace Admin\Traits\Products;

use App\Services\ProductOnlinePeriodService;
use App\Services\SanitizeService;
use Cake\Core\Configure;
use Cake\Http\Response;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 *
 * Online-Zeitraum für ein oder mehrere Produkte setzen, auf den nächsten Bestelltag setzen oder entfernen.
 * POST /admin/products/editOnlinePeriod: productIds[], mode (period | next_order_day | remove),
 * onlineFrom, onlineTo (YYYY-MM-DDTHH:MM, optional).
 * Rechte wie beim Online-/Offline-Stellen (ProductsPolicy, Standardfall): Admins und Hersteller für eigene Produkte.
 */
trait EditOnlinePeriodTrait
{

    public function editOnlinePeriod(): ?Response
    {
        $this->getRequest()->allowMethod(['post']);
        $this->request = $this->request->withParam('_ext', 'json');

        $sanitizeService = new SanitizeService();
        $this->setRequest($this->getRequest()->withParsedBody($sanitizeService->trimRecursive($this->getRequest()->getData())));
        $this->setRequest($this->getRequest()->withParsedBody($sanitizeService->stripTagsAndPurifyRecursive($this->getRequest()->getData())));

        $productIds = array_map('intval', (array) $this->getRequest()->getData('productIds'));
        $mode = (string) $this->getRequest()->getData('mode');
        $service = new ProductOnlinePeriodService();
        $messages = [];

        try {
            switch ($mode) {
                case 'period':
                    $from = ProductOnlinePeriodService::parse($this->getRequest()->getData('onlineFrom'), false);
                    $to = ProductOnlinePeriodService::parse($this->getRequest()->getData('onlineTo'), true);
                    if ($from === null && $to === null) {
                        throw new \InvalidArgumentException(__('Please_enter_online_from_or_online_until.'));
                    }
                    $products = $service->setPeriod($productIds, $from, $to);
                    foreach ($products as $product) {
                        $messages[$product->id_product] = [
                            'type' => 'product_online_period_changed',
                            'text' => __('The_online_period_of_product_{0}_from_manufacturer_{1}_was_set:_{2}.', [
                                '<b>' . h($product->name) . '</b>',
                                '<b>' . h($product->manufacturer->name ?? '') . '</b>',
                                ProductOnlinePeriodService::getPeriodText($from, $to),
                            ]),
                        ];
                    }
                    break;
                case 'next_order_day':
                    foreach ($service->setNextOrderDay($productIds) as $row) {
                        $product = $row['product'];
                        $messages[$product->id_product] = [
                            'type' => 'product_online_period_changed',
                            'text' => __('The_product_{0}_from_manufacturer_{1}_is_online_only_for_the_next_order_day:_pickup_day_{2},_online_until_{3}.', [
                                '<b>' . h($product->name) . '</b>',
                                '<b>' . h($product->manufacturer->name ?? '') . '</b>',
                                Configure::read('app.timeHelper')->getDateFormattedWithWeekday(strtotime($row['pickup_day'])),
                                ProductOnlinePeriodService::format($row['online_to']),
                            ]),
                        ];
                    }
                    break;
                case 'remove':
                    foreach ($service->setPeriod($productIds, null, null) as $product) {
                        $messages[$product->id_product] = [
                            'type' => 'product_online_period_removed',
                            'text' => __('The_online_period_of_product_{0}_from_manufacturer_{1}_was_removed.', [
                                '<b>' . h($product->name) . '</b>',
                                '<b>' . h($product->manufacturer->name ?? '') . '</b>',
                            ]),
                        ];
                    }
                    break;
                default:
                    throw new \InvalidArgumentException('mode is not valid');
            }
        } catch (\InvalidArgumentException $e) {
            $this->set([
                'status' => 0,
                'msg' => $e->getMessage(),
            ]);
            $this->viewBuilder()->setOption('serialize', ['status', 'msg']);
            return null;
        } catch (\Exception $e) {
            return $this->sendAjaxError($e);
        }

        $actionLogsTable = $this->getTableLocator()->get('ActionLogs');
        foreach ($messages as $productId => $message) {
            $actionLogsTable->customSave($message['type'], $this->identity->getId(), $productId, 'products', $message['text']);
        }
        $this->Flash->success(join('<br />', array_column($messages, 'text')));
        if (count($messages) == 1) {
            $this->getRequest()->getSession()->write('highlightedRowId', array_key_first($messages));
        }

        $this->set([
            'status' => 1,
            'msg' => __('Saving_successful.'),
        ]);
        $this->viewBuilder()->setOption('serialize', ['status', 'msg']);
        return null;
    }

}
