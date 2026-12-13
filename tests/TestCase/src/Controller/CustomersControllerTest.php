<?php
declare(strict_types=1);

/**
 *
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
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\LoginTrait;
use Cake\Core\Configure;
use App\Model\Entity\Customer;
use PHPUnit\Framework\Attributes\DataProvider;

class CustomersControllerTest extends AppCakeTestCase
{

    use AppIntegrationTestTrait;
    use LoginTrait;

    public function testExportCustomers(): void
    {
        $this->loginAsSuperadmin();
        $this->get('/admin/customers/export?active=1');

        $this->assertResponseOk();
        $this->assertResponseContains('Id;Name;PLZ;Ort;"Straße + Nummer";Adresszusatz;Handy;Telefon;Gruppe;E-Mail;Status;Guthaben;Bestell-Erinnerung;Guthaben-Erinnerung;Reg.-Datum;"Letzter Abholtag";Kommentar');
        $this->assertResponseContains('87;"Demo Mitglied";4644;Scharnstein;"Demostrasse 4";;0664/000000000;;Mitglied;fcs-demo-mitglied@mailinator.com;1;100.000,00;1;1;02.12.2014;;');
    }

    public function testGetCustomersForDropdownAsSuperadminWithAllManufacturers(): void
    {
        $this->loginAsSuperadmin();
        $this->ajaxGet('/admin/customers/getCustomersForDropdown/1');
        $response = $this->getJsonDecodedResponse();
        $expectedDropdownData = json_decode(json_encode([
            ['value' => '', 'text' => 'alle Mitglieder'],
            ['label' => 'Mitglieder: aktiv', 'options' => [
                ['value' => '88', 'text' => 'Demo Admin'],
                ['value' => '87', 'text' => 'Demo Mitglied'],
                ['value' => '92', 'text' => 'Demo Superadmin'],
            ]],
            ['label' => 'Hersteller: aktiv', 'options' => [
                ['value' => '91', 'text' => 'Demo Fleisch-Hersteller'],
                ['value' => '89', 'text' => 'Demo Gemüse-Hersteller'],
                ['value' => '90', 'text' => 'Demo Milch-Hersteller'],
            ]],
            ['label' => 'Mitglieder: inaktiv', 'options' => [
                ['value' => '93', 'text' => 'Demo SB-Kunde'],
            ]],
        ]));
        $this->assertEquals($expectedDropdownData, $response->dropdownData);
    }

    public function testGetCustomersForDropdownAsCustomerWithAllManufacturers(): void
    {
        $this->loginAsCustomer();
        $this->ajaxGet('/admin/customers/getCustomersForDropdown/1');
        $response = $this->getJsonDecodedResponse();
        $expectedDropdownData = json_decode(json_encode([
            ['value' => '', 'text' => 'alle Mitglieder'],
            ['label' => 'Mitglieder: aktiv', 'options' => [
                ['value' => '87', 'text' => 'Demo Mitglied'],
            ]],
        ]));
        $this->assertEquals($expectedDropdownData, $response->dropdownData);
    }

    public function testGetCustomersForDropdownAsManufacturerIsForbidden(): void
    {
        $this->loginAsVegetableManufacturer();
        $this->ajaxGet('/admin/customers/getCustomersForDropdown/1');
        $this->assertAccessDeniedFlashMessage();
    }

    public function testEditGroupAsSuperadmin(): void
    {
        $customersTable = $this->getTableLocator()->get('Customers');
        $this->loginAsSuperadmin();
        $customerId = Configure::read('test.customerId');
        $this->ajaxPost('/admin/customers/editGroup', [
            'customerId' => $customerId,
            'groupId' => Customer::GROUP_ADMIN,
        ]);
        $customer = $customersTable->find('all',
            conditions: [
                'Customers.id_customer' => $customerId,
            ],
        )->first();
        $this->assertEquals(Customer::GROUP_ADMIN, $customer->id_default_group);
    }

    public function testEditGroupAsAdmin(): void
    {
        $customersTable = $this->getTableLocator()->get('Customers');
        $this->loginAsAdmin();
        $customerId = Configure::read('test.customerId');
        $this->ajaxPost('/admin/customers/editGroup', [
            'customerId' => $customerId,
            'groupId' => Customer::GROUP_SUPERADMIN,
        ]);
        $customer = $customersTable->find('all',
            conditions: [
                'Customers.id_customer' => $customerId,
            ],
        )->first();
        $this->assertEquals(Customer::GROUP_MEMBER, $customer->id_default_group);
    }

    public function testCustomerEdit(): void
    {
        $customersTable = $this->getTableLocator()->get('Customers');
        $this->loginAsSuperadmin();
        $data = [
            'Customers' => [
                'firstname' => 'John',
                'lastname' => 'Doe',
                'address_customer' => [
                    'email' => Configure::read('test.loginEmailSuperadmin'),
                    'postcode' => 5555,
                    'city' => 'Demo City',
                    'phone_mobile' => '06604343434',
                    'phone' => '06604343434',
                    'address2' => 'Top 2',
                ],
            ],
            'referer' => '/',
        ];
        $this->post($this->Slug->getCustomerEdit(Configure::read('test.superadminId')), $data);

        $customer = $customersTable->find('all',
            conditions: [
                'Customers.id_customer' => Configure::read('test.superadminId'),
            ],
            contain: [
                'AddressCustomers',
            ],
        )->first();

        $this->assertEquals($data['Customers']['firstname'], $customer->firstname);
        $this->assertEquals($data['Customers']['lastname'], $customer->lastname);
        $this->assertEquals($data['Customers']['address_customer']['email'], $customer->email);
        $this->assertEquals($data['Customers']['address_customer']['postcode'], $customer->address_customer->postcode);
        $this->assertEquals($data['Customers']['address_customer']['address2'], $customer->address_customer->address2);
        $this->assertEquals($data['Customers']['address_customer']['city'], $customer->address_customer->city);
        $this->assertEquals($data['Customers']['address_customer']['phone'], $customer->address_customer->phone);
        $this->assertEquals($data['Customers']['address_customer']['phone_mobile'], $customer->address_customer->phone_mobile);

    }

    public function testCustomerEditCannotSetApiUser(): void
    {
        $customersTable = $this->getTableLocator()->get('Customers');
        $this->loginAsSuperadmin();
        $customerId = Configure::read('test.customerId');
        $data = [
            'Customers' => [
                'firstname' => 'John',
                'lastname' => 'Doe',
                'is_api_user' => 1,
                'address_customer' => [
                    'email' => Configure::read('test.loginEmailCustomer'),
                    'postcode' => 5555,
                    'city' => 'Demo City',
                    'phone_mobile' => '06604343434',
                    'phone' => '06604343434',
                    'address2' => 'Top 2',
                ],
            ],
            'referer' => '/',
        ];
        $this->post($this->Slug->getCustomerEdit($customerId), $data);
        $customer = $customersTable->get($customerId);
        $this->assertFalse((bool) $customer->is_api_user);
    }

    /**
     * @return array<string, mixed>
     */
    private function getProfileData(int $customerId): array
    {
        $customer = $this->getTableLocator()->get('Customers')->get($customerId, contain: ['AddressCustomers']);
        return [
            'Customers' => [
                'firstname' => $customer->firstname,
                'lastname' => $customer->lastname,
                'address_customer' => [
                    'email' => $customer->email,
                    'postcode' => '5555',
                    'city' => 'Demo City',
                    'phone_mobile' => '06604343434',
                    'phone' => '06604343434',
                    'address2' => 'Top 2',
                ],
            ],
            'referer' => '/',
        ];
    }

    private function isExcludedFromRecommendations(int $customerId): bool
    {
        return (bool) $this->getTableLocator()->get('Customers')->get($customerId)->exclude_from_recommendations;
    }

    private function assertProfileSaved(int $customerId): void
    {
        $customer = $this->getTableLocator()->get('Customers')->get($customerId, contain: ['AddressCustomers']);
        $this->assertSame('Demo City', $customer->address_customer->city);
    }

    public function testExcludeFromRecommendationsIsHiddenInProfileOfCustomer(): void
    {
        $this->loginAsCustomer();
        $this->get($this->Slug->getCustomerProfile());
        $this->assertResponseOk();
        $this->assertResponseContains('Customers[send_cancellation_email]');
        $this->assertResponseNotContains('exclude_from_recommendations');
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function excludeFromRecommendationsProvider(): array
    {
        return [
            'excluded' => [true],
            'not excluded' => [false],
        ];
    }

    #[DataProvider('excludeFromRecommendationsProvider')]
    public function testExcludeFromRecommendationsCannotBeChangedByCustomer(bool $excluded): void
    {
        $customerId = Configure::read('test.customerId');
        $this->changeCustomer($customerId, 'exclude_from_recommendations', $excluded);
        $this->loginAsCustomer();

        // regular request without the field
        $this->post($this->Slug->getCustomerProfile(), $this->getProfileData($customerId));
        $this->assertFlashMessage('Dein Profil wurde geändert.');
        $this->assertProfileSaved($customerId);
        $this->assertSame($excluded, $this->isExcludedFromRecommendations($customerId));

        // manipulated requests, the marshaller also accepts fields outside of "Customers"
        $manipulatedValue = $excluded ? '0' : '1';
        $data = $this->getProfileData($customerId);
        $data['Customers']['exclude_from_recommendations'] = $manipulatedValue;
        $this->post($this->Slug->getCustomerProfile(), $data);
        $this->assertFlashMessage('Dein Profil wurde geändert.');
        $this->assertSame($excluded, $this->isExcludedFromRecommendations($customerId));

        $data = $this->getProfileData($customerId);
        $data['exclude_from_recommendations'] = $manipulatedValue;
        $this->post($this->Slug->getCustomerProfile(), $data);
        $this->assertFlashMessage('Dein Profil wurde geändert.');
        $this->assertSame($excluded, $this->isExcludedFromRecommendations($customerId));

        // admin form is not accessible for customers
        $data = $this->getProfileData($customerId);
        $data['Customers']['exclude_from_recommendations'] = $manipulatedValue;
        $this->post($this->Slug->getCustomerEdit($customerId), $data);
        $this->assertSame($excluded, $this->isExcludedFromRecommendations($customerId));
    }

    #[DataProvider('excludeFromRecommendationsProvider')]
    public function testExcludeFromRecommendationsCannotBeChangedByChangePassword(bool $excluded): void
    {
        $customerId = Configure::read('test.customerId');
        $this->changeCustomer($customerId, 'exclude_from_recommendations', $excluded);
        $this->loginAsCustomer();
        $this->post($this->Slug->getChangePassword(), [
            'Customers' => [
                'passwd_old' => 'foodcoopshop',
                'passwd_1' => '12345678',
                'passwd_2' => '12345678',
                'exclude_from_recommendations' => $excluded ? '0' : '1',
            ],
        ]);
        $this->assertFlashMessage('Dein neues Passwort wurde erfolgreich gespeichert.');
        $this->assertSame($excluded, $this->isExcludedFromRecommendations($customerId));
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function excludeFromRecommendationsAdminProvider(): array
    {
        return [
            'admin changes other member' => ['adminId', 'customerId', false],
            'admin changes own profile' => ['adminId', 'adminId', true],
            'superadmin changes other member' => ['superadminId', 'customerId', false],
            'superadmin changes own profile' => ['superadminId', 'superadminId', true],
        ];
    }

    #[DataProvider('excludeFromRecommendationsAdminProvider')]
    public function testExcludeFromRecommendationsCanBeChangedByAdmins(string $loginKey, string $customerKey, bool $ownProfile): void
    {
        $customerId = Configure::read('test.' . $customerKey);
        $loginKey == 'adminId' ? $this->loginAsAdmin() : $this->loginAsSuperadmin();
        $url = $ownProfile ? $this->Slug->getCustomerProfile() : $this->Slug->getCustomerEdit($customerId);

        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseContains('Customers[exclude_from_recommendations]');

        foreach (['1' => true, '0' => false] as $value => $expected) {
            $data = $this->getProfileData($customerId);
            $data['Customers']['exclude_from_recommendations'] = (string) $value;
            $this->post($url, $data);
            $this->assertProfileSaved($customerId);
            $this->assertSame($expected, $this->isExcludedFromRecommendations($customerId));
        }
    }

    public function testChangePasswordNotOk(): void
    {

        $this->loginAsSuperadmin();

        $data = [
            'Customers' => [
                'passwd_old' => 'test',
                'passwd_1' => '1234567',
                'passwd_2' => '123',
            ],
        ];
        $this->post($this->Slug->getChangePassword(), $data);
        $this->assertResponseContains('Dein altes Passwort ist leider falsch.');
        $this->assertResponseContains('Die Passwörter stimmen nicht überein.');
        $this->assertResponseContains('Das Passwort muss aus mindestens 8 Zeichen bestehen.');

    }

    public function testChangePasswordOk(): void
    {

        $this->loginAsSuperadmin();

        $customersTable = $this->getTableLocator()->get('Customers');
        $oldCustomer = $customersTable->find('all',
        conditions: [
            'Customers.id_customer' => Configure::read('test.superadminId'),
        ],
        )->first();

        $newPassword = '12345678';
        $data = [
            'Customers' => [
                'passwd_old' => 'foodcoopshop',
                'passwd_1' => $newPassword,
                'passwd_2' => $newPassword,
            ],
        ];
        $this->post($this->Slug->getChangePassword(), $data);
        $this->assertFlashMessage('Dein neues Passwort wurde erfolgreich gespeichert.');

        $newCustomer = $customersTable->find('all',
            conditions: [
                'Customers.id_customer' => Configure::read('test.superadminId'),
            ],
        )->first();

        $this->assertNotEquals($oldCustomer->passwd, $newCustomer->passwd);

    }

}
