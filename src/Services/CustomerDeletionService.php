<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Löschen eines Kontos (Kund:in bzw. Mitglied). Die Prüfungen und Schritte sind aus
 * Admin\Traits\Customers\DeleteTrait herausgelöst, damit das Löschen im Admin und die automatische
 * Löschung inaktiver Konten (InactiveCustomerService) dieselbe Logik verwenden.
 *
 * Was beim Löschen passiert (unverändert gegenüber dem Original):
 * - gelöscht: Zeile in fcs_customer, Adresse (fcs_address mit id_customer), Feedback (fcs_feedbacks), Profilbild
 * - im Aktionsprotokoll werden Name (beide Reihenfolgen) und E-Mail-Adresse durch Platzhalter ersetzt
 * - bleibt: Bestellpositionen (fcs_order_detail mit id_customer), Rechnungen (fcs_invoices und PDFs),
 *   Zahlungen (fcs_payments), Newsletter-Anmeldung (eigene Einwilligung) – wegen Aufbewahrungspflichten bzw.
 *   weil sie nicht am Konto hängen.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */

namespace App\Services;

use App\Model\Entity\Customer;
use App\Model\Entity\Payment;
use Cake\Core\Configure;
use Cake\Datasource\Exception\RecordNotFoundException;
use Cake\ORM\TableRegistry;

class CustomerDeletionService
{

    /**
     * Gründe, die das Löschen verhindern (leer = darf gelöscht werden). Texte wie im Admin.
     *
     * @return list<string>
     */
    public function getBlockers(int $customerId): array
    {
        $customersTable = TableRegistry::getTableLocator()->get('Customers');
        $paymentsTable = TableRegistry::getTableLocator()->get('Payments');

        $customer = $customersTable->find('all',
            conditions: [
                'Customers.id_customer' => $customerId,
            ],
            contain: [
                'Manufacturers',
                'ActiveOrderDetails',
            ])->first();

        if (empty($customer)) {
            throw new RecordNotFoundException('customer ' . $customerId . ' not found');
        }

        $errors = [];

        if (Configure::read('app.applyOrdersNotYetBilledCheckOnDeletingCustomers')) {
            $openOrderDetails = count($customer->active_order_details);
            if ($openOrderDetails > 0) {
                $errors[] = __('Amount_of_orders_where_the_invoice_has_not_been_sent_yet_to_the_manufacturer:'). ' '. $openOrderDetails . '.';
            }
        }

        if (Configure::read('app.htmlHelper')->paymentIsCashless()) {
            $creditBalance = $customersTable->getCreditBalance($customerId);
            if ($creditBalance != 0) {
                $errors[] = __('The_credit_is') . ' ' . Configure::read('app.numberHelper')->formatAsCurrency($creditBalance) . '. ' . __('It_needs_to_be_zero.');
            }
        }

        if (Configure::read('app.applyPaymentsOkCheckOnDeletingCustomers')) {
            $notApprovedPaymentsCount = $paymentsTable->find('all', conditions: [
                'id_customer' => $customerId,
                'approval < ' => APP_ON,
                'status' => APP_ON,
                'type' => Payment::TYPE_PRODUCT,
                'DATE_FORMAT(date_add, \'%Y\') >= DATE_FORMAT(NOW(), \'%Y\') - 2' // check only last full 2 years (eg. payment of 02.02.2018 is checked on 12.11.2020)
            ])->count();
            if ($notApprovedPaymentsCount > 0) {
                $errors[] = __('Amount_of_not_approved_payments_within_the_last_2_years:'). ' '. $notApprovedPaymentsCount . '.';
            }
        }

        if (!empty($customer->manufacturers)) {
            $manufacturerNames = [];
            foreach($customer->manufacturers as $manufacturer) {
                $manufacturerNames[] = $manufacturer->name;
            }
            $errors[] = __('The_member_is_still_associated_to_the_following_manufacturers:') . ' ' . join(', ', $manufacturerNames);
        }

        return $errors;
    }

    /**
     * Löscht das Konto ohne weitere Prüfung (vorher getBlockers() aufrufen). Schreibt keinen Eintrag ins
     * Aktionsprotokoll, das macht der Aufrufer mit dem passenden Typ.
     */
    public function delete(Customer $customer): void
    {
        $customerId = $customer->id_customer;
        $locator = TableRegistry::getTableLocator();

        $locator->get('Customers')->deleteAll(['id_customer' => $customerId]);
        $locator->get('AddressCustomers')->deleteAll(['id_customer' => $customerId]);
        $locator->get('Feedbacks')->deleteAll(['customer_id' => $customerId]);

        $actionLogsTable = $locator->get('ActionLogs');
        $actionLogsTable->removeCustomerNameFromAllActionLogs($customer->firstname . ' ' . $customer->lastname);
        $actionLogsTable->removeCustomerNameFromAllActionLogs($customer->lastname . ' ' . $customer->firstname);
        $actionLogsTable->removeCustomerEmailFromAllActionLogs($customer->email);

        $this->deleteProfileImage($customerId);
    }

    /**
     * Wie UploadTrait::deleteUploadedImage: alle Bildgrößen "{id}-…" im Ordner der Profilbilder.
     */
    protected function deleteProfileImage(int $customerId): void
    {
        $thumbsPath = Configure::read('app.htmlHelper')->getCustomerThumbsPath();
        if (!is_dir($thumbsPath)) {
            return;
        }
        $dir = new \DirectoryIterator($thumbsPath);
        foreach ($dir as $fileinfo) {
            if (!$fileinfo->isDot()) {
                $filename = $fileinfo->getFilename();
                if (preg_match('/^' . $customerId . '-/', $filename)) {
                    unlink($thumbsPath . DS . $filename);
                }
            }
        }
    }

}
