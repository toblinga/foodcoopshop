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
 * - nie gelöscht: Hersteller-Logins (E-Mail des Kontos = E-Mail einer Herstelleradresse, wie Customer::isManufacturer())
 *   und Ansprechpersonen von Herstellern (fcs_manufacturer.id_customer), delete() prüft das unmittelbar vorher.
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

    public const PROTECTED_MANUFACTURER_LOGIN = 'manufacturer_login';
    public const PROTECTED_CONTACT_PERSON = 'contact_person';

    /**
     * @var array<string, true>|null getrimmte, kleingeschriebene E-Mail-Adressen aller Herstelleradressen
     */
    protected ?array $manufacturerEmails = null;

    public static function normalizeEmail(?string $email): string
    {
        return mb_strtolower(trim((string)$email));
    }

    /**
     * @return array<string, true>
     */
    public function getNormalizedManufacturerEmails(): array
    {
        if ($this->manufacturerEmails === null) {
            $emails = TableRegistry::getTableLocator()->get('AddressManufacturers')->find()
                ->select(['email'])
                ->where(['AddressManufacturers.id_manufacturer > ' . APP_OFF])
                ->disableHydration()
                ->all()
                ->extract('email')
                ->map(fn($email): string => self::normalizeEmail((string)$email))
                ->filter(fn(string $email): bool => $email !== '')
                ->toList();
            $this->manufacturerEmails = array_fill_keys($emails, true);
        }
        return $this->manufacturerEmails;
    }

    /**
     * Hersteller-Login wie in FCS (Customer::isManufacturer(), AppMailer): Es gibt eine Herstelleradresse
     * (fcs_address mit id_manufacturer > 0) mit derselben E-Mail-Adresse. Geprüft wird zweimal:
     * getrimmt und kleingeschrieben in PHP (unabhängig von der Kollation) und genau mit der FCS-Abfrage,
     * also mit dem Vergleich der Datenbank (Kollation der Adress-Tabelle).
     */
    public function isManufacturerLogin(?string $email): bool
    {
        $normalized = self::normalizeEmail($email);
        if ($normalized === '') {
            return false;
        }
        if (isset($this->getNormalizedManufacturerEmails()[$normalized])) {
            return true;
        }
        return TableRegistry::getTableLocator()->get('AddressManufacturers')->find('all',
            conditions: [
                'AddressManufacturers.email' => (string)$email,
                'AddressManufacturers.id_manufacturer > ' . APP_OFF,
            ],
        )->count() > 0;
    }

    /**
     * Ansprechperson eines Herstellers (fcs_manufacturer.id_customer), FCS-eigene Zuordnung.
     */
    public function isManufacturerContactPerson(int $customerId): bool
    {
        return TableRegistry::getTableLocator()->get('Manufacturers')->exists(['Manufacturers.id_customer' => $customerId]);
    }

    /**
     * Grund, warum das Konto nie gelöscht werden darf, oder null.
     */
    public function getProtectionReason(int $customerId, ?string $email): ?string
    {
        if ($this->isManufacturerLogin($email)) {
            return self::PROTECTED_MANUFACTURER_LOGIN;
        }
        if ($this->isManufacturerContactPerson($customerId)) {
            return self::PROTECTED_CONTACT_PERSON;
        }
        return null;
    }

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

        if ($this->isManufacturerLogin($customer->email)) {
            $errors[] = __('Customer_deletion_manufacturer_login');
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
     * Löscht das Konto (vorher getBlockers() aufrufen). Schreibt keinen Eintrag ins Aktionsprotokoll, das macht
     * der Aufrufer mit dem passenden Typ. Hersteller-Logins und Ansprechpersonen werden nie gelöscht: Das wird
     * hier unmittelbar vorher noch einmal frisch geprüft, sonst gibt es eine Exception.
     *
     * @throws \RuntimeException
     */
    public function delete(Customer $customer): void
    {
        $customerId = $customer->id_customer;
        $this->manufacturerEmails = null;
        $reason = $this->getProtectionReason($customerId, $customer->email);
        if ($reason !== null) {
            throw new \RuntimeException('customer ' . $customerId . ' is protected from deletion: ' . $reason);
        }
        $locator = TableRegistry::getTableLocator();

        $locator->get('Customers')->deleteAll(['id_customer' => $customerId]);
        $locator->get('AddressCustomers')->deleteAll(['id_customer' => $customerId]);
        $locator->get('Feedbacks')->deleteAll(['customer_id' => $customerId]);
        $locator->get('CustomerFavorites')->deleteByCustomerId($customerId);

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
