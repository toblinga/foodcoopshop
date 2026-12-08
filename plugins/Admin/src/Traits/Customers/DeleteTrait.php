<?php
declare(strict_types=1);

namespace Admin\Traits\Customers;

use Cake\Datasource\Exception\RecordNotFoundException;
use Cake\Core\Configure;
use Cake\Http\Exception\ForbiddenException;
use App\Services\CustomerDeletionService;
use Cake\Http\Response;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 4.1.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @author        Mario Rothauer <office@foodcoopshop.com>
 * @copyright     Copyright (c) Mario Rothauer, https://www.rothauer-it.com
 * @link          https://www.foodcoopshop.com
 */

trait DeleteTrait
{

    public function delete(int $customerId): ?Response
    {
        $this->request = $this->request->withParam('_ext', 'json');

        $isOwnProfile = $this->identity->getId() == $customerId;

        if (!$this->identity->isSuperadmin()) {
            throw new ForbiddenException('deleting user ' . $customerId . 'denied');
        }

        $customersTable = $this->getTableLocator()->get('Customers');
        $deletionService = new CustomerDeletionService();

        try {

            $customer = $customersTable->find('all',
            conditions: [
                'Customers.id_customer' => $customerId
            ])->first();

            if (empty($customer)) {
                throw new RecordNotFoundException('customer ' . $customerId . ' not found');
            }

            // Prüfungen in CustomerDeletionService (auch für die automatische Löschung inaktiver Konten)
            $errors = $deletionService->getBlockers($customerId);

            if (!empty($errors)) {
                $errorString = '<ul><li>' . join('</li><li>', $errors) . '</li></ul>';
                throw new \Exception($errorString);
            }

            $deletionService->delete($customer);
        } catch (\Exception $e) {
            return $this->sendAjaxError($e);
        }

        $actionLogsTable = $this->getTableLocator()->get('ActionLogs');
        if ($isOwnProfile) {
            $message = __('Your_account_has_been_deleted_successfully.');
            $redirectUrl = Configure::read('app.slugHelper')->getHome();
        } else {
            $message = __('{0}_has_deleted_an_account.', [$this->identity->name]);
            $redirectUrl = $this->getRequest()->getData('referer');
        }
        $actionLogsTable->customSave('customer_deleted', $this->identity->getId(), $customer->id_customer, 'customers', $message);
        $this->Flash->success($message);

        if ($isOwnProfile) {
            $this->identity->logout();
        }

        $this->set([
            'status' => 1,
            'msg' => 'ok',
            'redirectUrl' => $redirectUrl
        ]);
        $this->viewBuilder()->setOption('serialize', ['status', 'msg', 'redirectUrl']);
        return null;
    }

}