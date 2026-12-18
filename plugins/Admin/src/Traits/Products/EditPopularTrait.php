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
 * Kennzeichen "Beliebt" für ein oder mehrere Produkte manuell setzen oder entfernen (Muster wie EditDiscountTrait).
 * POST /admin/products/editPopular: productIds[], popularFrom, popularTo (YYYY-MM-DD, optional), end=1 entfernt es.
 */
trait EditPopularTrait
{

    public function editPopular(): ?Response
    {
        $this->request = $this->request->withParam('_ext', 'json');

        $sanitizeService = new SanitizeService();
        $this->setRequest($this->getRequest()->withParsedBody($sanitizeService->trimRecursive($this->getRequest()->getData())));
        $this->setRequest($this->getRequest()->withParsedBody($sanitizeService->stripTagsAndPurifyRecursive($this->getRequest()->getData())));

        $productIds = array_values(array_unique(array_map('intval', (array) $this->getRequest()->getData('productIds'))));
        $productIds = array_values(array_filter($productIds, fn($id) => $id > 0));
        $end = (bool) $this->getRequest()->getData('end');
        $keepPeriods = !$end && (bool) $this->getRequest()->getData('keepPeriods');

        try {
            $from = null;
            $to = null;
            if (!$end) {
                $from = $this->parsePopularDate((string) $this->getRequest()->getData('popularFrom'));
                $to = $this->parsePopularDate((string) $this->getRequest()->getData('popularTo'));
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

            if ($keepPeriods) {
                // leere Felder: der bisherige Zeitraum des jeweiligen Produkts bleibt erhalten
                $periods = [];
                foreach ($products as $product) {
                    $periodFrom = $from ?? ProductDiscountService::toDate($product->popular_from ?? null);
                    $periodTo = $to ?? ProductDiscountService::toDate($product->popular_to ?? null);
                    if ($periodFrom !== null && $periodTo !== null && $periodFrom->greaterThan($periodTo)) {
                        throw new \InvalidArgumentException(__('The_popular_end_date_must_not_be_before_the_start_date.'));
                    }
                    $periods[] = [(int) $product->id_product, $periodFrom, $periodTo];
                }
                foreach ($periods as [$productId, $periodFrom, $periodTo]) {
                    $productsTable->changePopular([$productId], true, $periodFrom, $periodTo);
                }
            } else {
                $productsTable->changePopular($productIds, !$end, $from, $to);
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

        $productNames = [];
        foreach ($products as $product) {
            $productNames[] = '<b>' . h($product->name) . '</b>' . (!empty($product->manufacturer) ? ' (' . h($product->manufacturer->name) . ')' : '');
        }

        if ($end) {
            $actionLogType = 'product_popular_ended';
            $message = __('The_popular_mark_of_{0,plural,=1{1_product} other{#_products}}_was_removed:_{1}', [
                count($productIds),
                join(', ', $productNames),
            ]);
        } else {
            $actionLogType = 'product_popular_changed';
            $message = __('{0,plural,=1{1_product_was} other{#_products_were}}_marked_as_popular:_{1}', [
                count($productIds),
                join(', ', $productNames),
            ]);
            $message .= ' ' . ($keepPeriods ? __('Popular_period_kept_per_product') : $this->getPopularPeriodText($from, $to));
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

    private function parsePopularDate(string $value): ?Date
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

    private function getPopularPeriodText(?Date $from, ?Date $to): string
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
