<?php
declare(strict_types=1);

namespace Admin\Traits\Products;

use App\Services\ProductDiscountService;
use App\Services\SanitizeService;
use Cake\Core\Configure;
use Cake\Http\Response;
use Cake\I18n\Date;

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
 * Aktion (Rabatt in Prozent) für ein oder mehrere Produkte setzen oder beenden.
 * POST /admin/products/editDiscount: productIds[], discountPercent, discountFrom, discountTo (YYYY-MM-DD, optional),
 * end=1 beendet die Aktion.
 */
trait EditDiscountTrait
{

    public function editDiscount(): ?Response
    {
        $this->request = $this->request->withParam('_ext', 'json');

        $sanitizeService = new SanitizeService();
        $this->setRequest($this->getRequest()->withParsedBody($sanitizeService->trimRecursive($this->getRequest()->getData())));
        $this->setRequest($this->getRequest()->withParsedBody($sanitizeService->stripTagsAndPurifyRecursive($this->getRequest()->getData())));

        $productIds = array_values(array_unique(array_map('intval', (array) $this->getRequest()->getData('productIds'))));
        $productIds = array_values(array_filter($productIds, fn($id) => $id > 0));
        $end = (bool) $this->getRequest()->getData('end');

        try {
            $percent = null;
            $from = null;
            $to = null;
            if (!$end) {
                $percent = Configure::read('app.numberHelper')->parseFloatRespectingLocale((string) $this->getRequest()->getData('discountPercent'));
                if ($percent === false) {
                    throw new \InvalidArgumentException(__('The_discount_needs_to_be_between_{0}_and_{1}_percent.', [
                        Configure::read('app.numberHelper')->formatAsDecimal(ProductDiscountService::MIN_PERCENT),
                        Configure::read('app.numberHelper')->formatAsDecimal(ProductDiscountService::MAX_PERCENT),
                    ]));
                }
                $from = $this->parseDiscountDate((string) $this->getRequest()->getData('discountFrom'));
                $to = $this->parseDiscountDate((string) $this->getRequest()->getData('discountTo'));
            }

            $productsTable = $this->getTableLocator()->get('Products');
            $products = [];
            if (!empty($productIds)) {
                $products = $productsTable->find('all',
                    conditions: [
                        'Products.id_product IN' => $productIds,
                    ],
                    contain: [
                        'Manufacturers',
                    ],
                )->toArray();
            }
            if (count($products) != count($productIds)) {
                throw new \InvalidArgumentException(__('No_products_selected.'));
            }

            $productsTable->changeDiscount($productIds, $percent, $from, $to);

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

        $productNames = [];
        foreach ($products as $product) {
            $productNames[] = '<b>' . h($product->name) . '</b>' . (!empty($product->manufacturer) ? ' (' . h($product->manufacturer->name) . ')' : '');
        }

        if ($end) {
            $actionLogType = 'product_discount_ended';
            $message = __('The_discount_of_{0,plural,=1{1_product} other{#_products}}_was_ended:_{1}', [
                count($productIds),
                join(', ', $productNames),
            ]);
        } else {
            $actionLogType = 'product_discount_changed';
            $message = __('The_discount_{0}_was_set_for_{1,plural,=1{1_product} other{#_products}}:_{2}', [
                '<b>' . ProductDiscountService::formatPercentLabel($percent) . '</b>',
                count($productIds),
                join(', ', $productNames),
            ]);
            $message .= ' ' . $this->getDiscountPeriodText($from, $to);
        }

        $actionLogsTable = $this->getTableLocator()->get('ActionLogs');
        $objectId = count($productIds) == 1 ? $productIds[0] : 0;
        $actionLogsTable->customSave($actionLogType, $this->identity->getId(), $objectId, 'products', $message . (count($productIds) > 1 ? '<br />Ids: ' . join(',', $productIds) : ''));
        $this->Flash->success($message);
        if (count($productIds) == 1) {
            $this->getRequest()->getSession()->write('highlightedRowId', $productIds[0]);
        }

        $this->set([
            'status' => 1,
            'msg' => __('Saving_successful.'),
        ]);
        $this->viewBuilder()->setOption('serialize', ['status', 'msg']);
        return null;
    }

    private function parseDiscountDate(string $value): ?Date
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        foreach (['Y-m-d', 'd.m.Y'] as $format) {
            $date = \DateTime::createFromFormat('!' . $format, $value);
            if ($date !== false && $date->format($format) === $value) {
                return new Date($date->format('Y-m-d'));
            }
        }
        throw new \InvalidArgumentException(__('The_date_{0}_is_not_valid.', [h($value)]));
    }

    private function getDiscountPeriodText(?Date $from, ?Date $to): string
    {
        $format = Configure::read('app.timeHelper')->getI18Format('DateLong2');
        if ($from === null && $to === null) {
            return __('Discount_period_unlimited');
        }
        if ($from !== null && $to !== null) {
            return __('Discount_period_from_{0}_to_{1}', [$from->i18nFormat($format), $to->i18nFormat($format)]);
        }
        if ($from !== null) {
            return __('Discount_period_from_{0}', [$from->i18nFormat($format)]);
        }
        return __('Discount_period_until_{0}', [$to->i18nFormat($format)]);
    }

}
