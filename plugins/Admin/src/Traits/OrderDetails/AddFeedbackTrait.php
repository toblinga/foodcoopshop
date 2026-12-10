<?php
declare(strict_types=1);

namespace Admin\Traits\OrderDetails;

use App\Mailer\AppMailer;
use Cake\Core\Configure;
use Cake\Http\Response;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 4.0.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @author        Mario Rothauer <office@foodcoopshop.com>
 * @copyright     Copyright (c) Mario Rothauer, https://www.rothauer-it.com
 * @link          https://www.foodcoopshop.com
 */

trait AddFeedbackTrait 
{

    public function addFeedback(): ?Response
    {
        $this->request = $this->request->withParam('_ext', 'json');

        $orderDetailId = (int) $this->getRequest()->getData('orderDetailId');
        $orderDetailFeedback = htmlspecialchars_decode(strip_tags(trim($this->getRequest()->getData('orderDetailFeedback')), '<strong><b><i><img>'));

        $orderDetailsTable = $this->getTableLocator()->get('OrderDetails');
        $orderDetailFeedbacksTable = $this->getTableLocator()->get('OrderDetailFeedbacks');

        $orderDetail = $orderDetailsTable->find('all',
            conditions: [
                'OrderDetails.id_order_detail' => $orderDetailId
            ],
            contain: [
                'Customers',
                'Products.Manufacturers.AddressManufacturers',
                'OrderDetailFeedbacks'
            ]
        )->first();

        try {
            if (empty($orderDetail)) {
                throw new \Exception('orderDetail not found: ' . $orderDetailId);
            }
            if (!empty($orderDetail->order_detail_feedback)) {
                throw new \Exception('orderDetail already has a feedback: ' . $orderDetailId);
            }

            $entity = $orderDetailFeedbacksTable->newEntity(
                [
                    'customer_id' => $this->identity->getId(),
                    'id_order_detail' => $orderDetailId,
                    'text' => $orderDetailFeedback,
                ]
            );
            if ($entity->hasErrors()) {
                throw new \Exception(join(' ', $orderDetailFeedbacksTable->getAllValidationErrors($entity)));
            }

        } catch (\Exception $e) {
            return $this->sendAjaxError($e);
        }

        $result = $orderDetailFeedbacksTable->save($entity);

        $sendToShop = Configure::read('appDb.FCS_FEEDBACK_TO_PRODUCTS_RECIPIENT') === 'shop';
        if ($sendToShop) {
            $recipientEmail = Configure::read('appDb.FCS_APP_EMAIL');
            $recipientName = Configure::read('appDb.FCS_APP_NAME') ?: __('Shop');
        } else {
            $recipientEmail = $orderDetail->product->manufacturer->address_manufacturer->email;
            $recipientName = $orderDetail->product->manufacturer->name;
        }

        $email = new AppMailer();
        $email->viewBuilder()->setTemplate('Admin.order_detail_feedback_add');
        $email->setTo($recipientEmail)
            ->setSubject(__('{0}_has_written_a_feedback_to_product_{1}.', [
                $orderDetail->customer->name,
                '"' . $orderDetail->product_name . '"',
            ])
        )
        ->setViewVars([
            'orderDetail' => $orderDetail,
            'identity' => $this->identity,
            'orderDetailFeedback' => $orderDetailFeedback,
            'sendToShop' => $sendToShop,
        ]);
        $email->customerAnonymizationForManufacturers = false;

        $email->addToQueue();

        $this->Flash->success(__('The_feedback_was_saved_successfully_and_sent_to_{0}.', ['<b>' . $recipientName . '</b>']));

        $actionLogsTable = $this->getTableLocator()->get('ActionLogs');
        $actionLogMessage = __('{0}_has_written_a_feedback_to_product_{1}.', [
            '<b>' . $orderDetail->customer->name . '</b>',
            '<b>' . $orderDetail->product_name . '</b>',
        ]);
        $actionLogsTable->customSave('order_detail_feedback_added', $this->identity->getId(), $orderDetail->id_order_detail, 'order_details', $actionLogMessage . ' <div class="changed">' . $orderDetailFeedback . ' </div>');

        $this->set([
            'result' => $result,
            'status' => !empty($result),
            'msg' => 'ok',
        ]);
        $this->viewBuilder()->setOption('serialize', ['result', 'status', 'msg']);
        return null;
    }

}
