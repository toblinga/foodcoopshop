<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @link          https://www.foodcoopshop.com
 */
use App\Model\Table\ActionLogsTable;
use App\Model\Table\CustomerPermissionsTable as P;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use App\Test\TestCase\Traits\LoginTrait;
use Cake\Core\Configure;

/**
 * Activities: contact exports of the contacts API / CardDAV sync are hidden by default.
 */
class ActionLogsControllerTest extends AppCakeTestCase
{

    use AppIntegrationTestTrait;
    use LoginTrait;

    private const CONTACTS_TEXT = '471 Kontakte über die API exportiert (CardDAV). (thunderbird-test)';
    private const PRODUCT_TEXT = 'Produkt über die API geändert: Testprodukt-Logeintrag';

    private function addContactsExportLog(): void
    {
        $this->getTableLocator()->get('ActionLogs')->customSave(
            ActionLogsTable::TYPE_CUSTOMER_CONTACTS_EXPORTED, Configure::read('test.adminId'), 0, 'customers', self::CONTACTS_TEXT,
        );
    }

    private function addProductChangedViaApiLog(): void
    {
        $this->getTableLocator()->get('ActionLogs')->customSave(
            'product_changed_via_api', Configure::read('test.adminId'), 346, 'products', self::PRODUCT_TEXT,
        );
    }

    public function testContactExportsHiddenByDefault(): void
    {
        $this->addContactsExportLog();
        $this->addProductChangedViaApiLog();
        $this->loginAsSuperadmin();
        $this->get($this->Slug->getActionLogsList());
        $this->assertResponseOk();
        $this->assertResponseNotContains(self::CONTACTS_TEXT);
        $this->assertResponseContains(self::PRODUCT_TEXT);
        // entries exist, so the checkbox is offered (not checked)
        $this->assertResponseContains('name="showContactExports"');
        $this->assertResponseContains('Kontakt-Exporte anzeigen');
        $this->assertResponseNotContains('Show_contact_exports');
        $this->assertResponseNotContains('checked="checked"');
    }

    public function testCheckboxShowsContactExports(): void
    {
        $this->addContactsExportLog();
        $this->addProductChangedViaApiLog();
        $this->loginAsSuperadmin();
        $this->get($this->Slug->getActionLogsList() . '?showContactExports=1');
        $this->assertResponseOk();
        $this->assertResponseContains(self::CONTACTS_TEXT);
        $this->assertResponseContains(self::PRODUCT_TEXT);
        $this->assertResponseContains('checked="checked"');
        // sorting / pagination keep the filter
        $this->assertResponseRegExp('/href="[^"]*sort=ActionLogs\.date[^"]*showContactExports=1|href="[^"]*showContactExports=1[^"]*sort=ActionLogs\.date/');
    }

    public function testExplicitTypeShowsContactExports(): void
    {
        $this->addContactsExportLog();
        $this->addProductChangedViaApiLog();
        $this->loginAsSuperadmin();
        $this->get($this->Slug->getActionLogsList() . '?types[]=' . ActionLogsTable::TYPE_CUSTOMER_CONTACTS_EXPORTED);
        $this->assertResponseOk();
        $this->assertResponseContains(self::CONTACTS_TEXT);
        $this->assertResponseNotContains(self::PRODUCT_TEXT);
    }

    public function testCheckboxOnlyIfContactsExportIsInUse(): void
    {
        $this->loginAsSuperadmin();
        $this->get($this->Slug->getActionLogsList());
        $this->assertResponseOk();
        $this->assertResponseNotContains('name="showContactExports"');

        // somebody got the permission to read contacts: checkbox is offered even without entries
        $this->getTableLocator()->get('CustomerPermissions')
            ->setForCustomer(Configure::read('test.customerId'), [P::CONTACTS_READ], null);
        $this->get($this->Slug->getActionLogsList());
        $this->assertResponseContains('name="showContactExports"');
    }

}
