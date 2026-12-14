<?php
declare(strict_types=1);

use App\Authenticator\AppCookieAuthenticator;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use App\Test\TestCase\Traits\LoginTrait;
use Cake\Controller\Controller;
use Cake\Core\Configure;
use Cake\Event\EventInterface;
use Cake\Event\EventManager;
use Cake\Http\Session;
use Cake\I18n\DateTime;
use Cake\TestSuite\EmailTrait;
use Cake\TestSuite\TestEmailTransport;
use Cake\I18n\Date;
use App\Model\Entity\Customer;
use Psr\Http\Message\ResponseInterface;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 1.0.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @author        Mario Rothauer <office@foodcoopshop.com>
 * @copyright     Copyright (c) Mario Rothauer, https://www.rothauer-it.com
 * @link          https://www.foodcoopshop.com
 */
class CustomersFrontendControllerTest extends AppCakeTestCase
{

    use AppIntegrationTestTrait;
    use EmailTrait;
    use LoginTrait;

    /**
     * @var array<string, mixed>
     */
    protected array $registrationDataEmpty = [
        'Customers' => [
            'firstname' => '',
            'lastname' => '',
            'email_order_reminder_enabled' => 1,
            'terms_of_use_accepted_date_checkbox' => 0,
            'id_default_group' => Customer::GROUP_SUPERADMIN, //must not be applied!
            'active' => APP_ON, // must not be applied!
            'address_customer' => [
                'email' => '',
                'address1' => '',
                'address2' => '',
                'postcode' => '',
                'city' => '',
                'phone_mobile' => '',
                'phone' => ''
            ]
        ]
    ];

    private function setUpProfileImageTests(): string
    {
        $profileImageSrcFileAndPath = WWW_ROOT . 'img/tests/test-image.jpg';
        $profileImageTargetFilename = Configure::read('test.customerId') . '-small.jpg';
        copy($profileImageSrcFileAndPath, Configure::read('app.customerImagesDir') . '/' . $profileImageTargetFilename);
        return $profileImageTargetFilename;
    }

    private function tearDownProfileImageTests(string $profileImageTargetFilename): void
    {
        unlink(Configure::read('app.customerImagesDir') . '/' . $profileImageTargetFilename);

    }

    public function testMaxlengthAttributeExistsInRegistrationPage(): void
    {
        $this->get($this->Slug->getLogin());
        $this->assertResponseContains('maxlength="32"');
    }

    public function testProfileImagePrivacyForGuests(): void
    {
        $profileImageTargetFilename = $this->setUpProfileImageTests();
        $imageSrc = '/photos/profile-images/customers/' . $profileImageTargetFilename;
        $this->get($imageSrc);
        $this->assertResponseCode(404);
        $this->tearDownProfileImageTests($profileImageTargetFilename);
    }

    public function testProfileImagePrivacyForManufacturers(): void
    {
        $profileImageTargetFilename = $this->setUpProfileImageTests();
        $imageSrc = '/photos/profile-images/customers/' . $profileImageTargetFilename;
        $this->loginAsMeatManufacturer();
        $this->get($imageSrc);
        $this->assertResponseCode(404);
        $this->tearDownProfileImageTests($profileImageTargetFilename);
    }

    public function testProfileImagePrivacyForSuperadmins(): void
    {
        $profileImageTargetFilename = $this->setUpProfileImageTests();
        $imageSrc = '/photos/profile-images/customers/' . $profileImageTargetFilename;
        $this->loginAsSuperadmin();
        $this->get($imageSrc);
        $this->assertResponseOk();
        $this->assertContentType('image/jpeg');
        $this->tearDownProfileImageTests($profileImageTargetFilename);
    }

    public function testProfileImagePrivacyForDeletedMember(): void
    {
        $this->resetCustomerCreditBalance();
        $profileImageTargetFilename = $this->setUpProfileImageTests();
        $imageSrc = '/photos/profile-images/customers/' . $profileImageTargetFilename;

        $this->loginAsSuperadmin();
        $this->ajaxPost('/admin/customers/delete/' . Configure::read('test.customerId'), [
            'referer' => '/'
        ]);

        $this->get($imageSrc);
        $this->assertResponseCode(404);
    }

    public function testNewPasswordRequestWithWrongEmail(): void
    {
        $this->doPostNewPasswordRequest('this-is-no-email-address');
        $this->assertResponseContains('Die E-Mail-Adresse ist nicht gültig.');
    }

    public function testNewPasswordRequestWithNonExistingEmail(): void
    {
        $this->doPostNewPasswordRequest('no-member-of-this-foodcoop@mailinator.com');
        $this->assertFlashMessage('Falls diese E-Mail-Adresse zu einem aktiven Mitgliedskonto gehört, haben wir dir soeben den Aktivierungslink für dein neues Passwort gesendet.');
        $this->runAndAssertQueue();
        $this->assertMailCount(0);
    }

    public function testActivateNewPasswordWithExpiredCode(): void
    {
        $this->doPostNewPasswordRequest(Configure::read('test.loginEmailCustomer'));
        $customersTable = $this->getTableLocator()->get('Customers');
        $customer = $customersTable->find('all',
            conditions: [
                $customersTable->aliasField('email') => Configure::read('test.loginEmailCustomer')
            ]
        )->first();
        $customersTable->updateAll([
            'activate_new_password_code_created' => DateTime::now()->subHours(25),
        ], ['id_customer' => $customer->id_customer]);

        $this->get($this->Slug->getActivateNewPassword($customer->activate_new_password_code));
        $this->assertFlashMessage('Dein neues Passwort wurde bereits aktiviert oder der Aktivierungscode war nicht gültig.');
        $this->assertEquals($customer->passwd, $customersTable->get($customer->id_customer)->passwd);
    }

    public function testNewPasswordRequestWithValidEmail(): void
    {
        $this->doPostNewPasswordRequest(Configure::read('test.loginEmailCustomer'));
        $this->assertFlashMessage('Falls diese E-Mail-Adresse zu einem aktiven Mitgliedskonto gehört, haben wir dir soeben den Aktivierungslink für dein neues Passwort gesendet.');

        $customersTable = $this->getTableLocator()->get('Customers');
        $customer = $customersTable->find('all',
            conditions: [
                $customersTable->aliasField('email') => Configure::read('test.loginEmailCustomer')
            ]
        )->first();

        $this->get($this->Slug->getActivateNewPassword('non-existing-code'));
        $this->assertFlashMessage('Dein neues Passwort wurde bereits aktiviert oder der Aktivierungscode war nicht gültig.');

        $this->get($this->Slug->getActivateNewPassword($customer->activate_new_password_code));
        $this->assertFlashMessage('Du hast dein neues Passwort erfolgreich aktiviert, es wurde dir soeben per E-Mail geschickt.');

        $this->runAndAssertQueue();
        $this->assertMailSubjectContainsAt(0, 'Neues Passwort für FoodCoop Test');
        $this->assertMailContainsHtmlAt(0, 'Bitte klicke auf folgenden Link, um dein neues Passwort zu aktivieren');
        $this->assertMailSentToAt(0, Configure::read('test.loginEmailCustomer'));

        preg_match_all('/href="([^"]+)"/', TestEmailTransport::getMessages()[0]->getBodyHtml(), $matches);
        $activationLink = str_replace(Configure::read('App.fullBaseUrl'), '', $matches[1][1]);
        $this->get($activationLink);
        $this->runAndAssertQueue();

        preg_match_all('/\<b\>(.*)\<\/b\>/', TestEmailTransport::getMessages()[1]->getBodyHtml(), $matches);
        $plainTextPassword = $matches[1][0];
        $this->post($this->Slug->getLogin(), [
            'email' => Configure::read('test.loginEmailCustomer'),
            'passwd' => $plainTextPassword,
        ]);
        $this->assertSessionHasKey('Auth');
        $this->assertResponseCode(302); // if password is wrong, response code is 200 (sic!)
    }

    private function doPostNewPasswordRequest(string $email): void
    {
        $this->post($this->Slug->getNewPasswordRequest(), [
            'Customers' => [
                'email' => $email,
            ]
        ]);
    }

    private function addValidRegistrationData(): void
    {
        $customers = $this->registrationDataEmpty['Customers'] ?? null;
        $this->assertIsArray($customers);
        $addressCustomer = $customers['address_customer'] ?? null;
        $this->assertIsArray($addressCustomer);

        $addressCustomer['email'] = 'fcs-demo-mitglied@mailinator.com';
        $addressCustomer['postcode'] = 'ABCDEF';
        $addressCustomer['phone_mobile'] = 'adsfkjasfasfdasfajaaa';
        $addressCustomer['phone'] = '897++asdf+d';

        $customers['address_customer'] = $addressCustomer;
        $this->registrationDataEmpty['Customers'] = $customers;
    }

    public function testRegistrationCannotSetApiUser(): void
    {
        $data = $this->registrationDataEmpty;
        $data['antiSpam'] = 4;
        $data['Customers']['firstname'] = 'Hans';
        $data['Customers']['lastname'] = 'Apitest';
        $data['Customers']['is_api_user'] = 1;
        $data['Customers']['terms_of_use_accepted_date_checkbox'] = 1;
        $data['Customers']['address_customer']['email'] = 'api-user-registration@mailinator.com';
        $data['Customers']['address_customer']['address1'] = 'Musterweg 1';
        $data['Customers']['address_customer']['postcode'] = '1010';
        $data['Customers']['address_customer']['city'] = 'Wien';
        $data['Customers']['address_customer']['phone_mobile'] = '0660 1234567';
        $this->addCustomer($data);
        $customer = $this->getTableLocator()->get('Customers')->find()
            ->where(['Customers.email' => 'api-user-registration@mailinator.com'])->first();
        $this->assertNotNull($customer, 'registration should have created the member');
        $this->assertFalse((bool) $customer->is_api_user);
    }

    public function testRegistrationSpamProtection(): void
    {
        $this->addCustomer($this->registrationDataEmpty);
        $this->assertFlashMessage('S-p-a-m-!');
    }

    public function testRegistrationValidationEmptyData(): void
    {
        $this->registrationDataEmpty['antiSpam'] = 4;
        $this->addCustomer($this->registrationDataEmpty);
        $this->assertResponseContains('Bitte gib deine E-Mail-Adresse an.');
        $this->assertResponseContains('Bitte gib deinen Vornamen an.');
        $this->assertResponseContains('Bitte gib deinen Nachnamen an.');
        $this->assertResponseContains('Bitte gib deine Straße und Nummer an.');
        $this->assertResponseContains('Bitte gib deinen Ort an.');
        $this->assertResponseContains('Bitte gib deine Handynummer an.');
    }

    public function testRegistrationValidationWrongData(): void
    {
        $this->registrationDataEmpty['antiSpam'] = 4;
        $this->addValidRegistrationData();
        $this->addCustomer($this->registrationDataEmpty);
        $this->assertResponseContains('Ein anderes Mitglied oder ein anderer Hersteller verwendet diese E-Mail-Adresse bereits.');
        $this->assertResponseContains('Die PLZ ist nicht gültig.');
        $this->assertResponseContains('Die Handynummer ist nicht gültig.');
        $this->assertResponseContains('Die Telefonnummer ist nicht gültig.');
        $this->assertResponseContains('Bitte akzeptiere die Nutzungsbedingungen.');
    }

    public function testRegistrationValidationWithCompanyWrongDataA(): void
    {
        $customers = $this->registrationDataEmpty['Customers'] ?? null;
        $this->assertIsArray($customers);
        $customers['is_company'] = true;
        $this->registrationDataEmpty['Customers'] = $customers;
        $this->registrationDataEmpty['antiSpam'] = 4;
        $this->addValidRegistrationData();
        $this->addCustomer($this->registrationDataEmpty);
        $this->assertResponseContains('Ein anderes Mitglied oder ein anderer Hersteller verwendet diese E-Mail-Adresse bereits.');
        $this->assertResponseContains('Bitte gib deinen Vornamen an.');
        $this->assertResponseNotContains('Bitte gib deinen Nachnamen an.');
        $this->assertResponseContains('Die PLZ ist nicht gültig.');
        $this->assertResponseContains('Die Handynummer ist nicht gültig.');
        $this->assertResponseContains('Die Telefonnummer ist nicht gültig.');
        $this->assertResponseContains('Bitte akzeptiere die Nutzungsbedingungen.');
    }

    public function testRegistrationWithCompanyUserActive(): void
    {
        $this->registrationDataEmpty['antiSpam'] = 4;
        $this->addValidRegistrationData();
        $customers = $this->registrationDataEmpty['Customers'] ?? null;
        $this->assertIsArray($customers);
        $customers['is_company'] = true;
        $this->registrationDataEmpty['Customers'] = $customers;
        $email = 'new-foodcoopshop-member-1@mailinator.com';
        $this->saveAndCheckValidCustomer($this->registrationDataEmpty, $email);
        $customersTable = $this->getTableLocator()->get('Customers');
        $customer = $customersTable->find('all',
            conditions: [
                $customersTable->aliasField('email') => $email,
            ],
        )->first();
        $this->assertTrue((bool) $customer->is_company);
    }

    public function testRegistrationUserNotActive(): void
    {
        $this->registrationDataEmpty['antiSpam'] = 4;
        $this->addValidRegistrationData();
        $email = 'new-foodcoopshop-member-1@mailinator.com';

        $this->changeConfiguration('FCS_DEFAULT_NEW_MEMBER_ACTIVE', 0);
        $this->saveAndCheckValidCustomer($this->registrationDataEmpty, $email);

        $this->runAndAssertQueue();
        $this->assertMailSubjectContainsAt(0, 'Willkommen');
        $this->assertMailContainsHtmlAt(0, 'war erfolgreich!');
        $this->assertMailContainsHtmlAt(0, 'Dein Mitgliedskonto ist zwar erstellt, aber noch nicht aktiviert.');
        $this->assertMailSentToAt(0, $email);

        $this->assertMailSubjectContainsAt(1, 'Neue Registrierung: John Doe');
        $this->assertMailContainsHtmlAt(1, 'Es gab gerade eine neue Registrierung: <b>John Doe</b>');
        $this->assertMailSentToAt(1, 'fcs-demo-superadmin@mailinator.com');

    }

    public function testRegistrationUserActive(): void
    {
        $this->registrationDataEmpty['antiSpam'] = 4;
        $this->addValidRegistrationData();

        $this->changeConfiguration('FCS_DEFAULT_NEW_MEMBER_ACTIVE', 1);
        $email = 'new-foodcoopshop-member-2@mailinator.com';
        $customer = $this->saveAndCheckValidCustomer($this->registrationDataEmpty, $email);

        $this->runAndAssertQueue();
        $this->assertMailSubjectContainsAt(0, 'Willkommen');
        $this->assertMailContainsHtmlAt(0, 'war erfolgreich!');
        $this->assertMailContainsHtmlAt(0, 'Bitte bestätige deine E-Mail-Adresse:');
        $this->assertMailSentToAt(0, $email);

        $this->assertMailSubjectContainsAt(1, 'Neue Registrierung: John Doe');
        $this->assertMailContainsHtmlAt(1, 'Es gab gerade eine neue Registrierung: <b>John Doe</b>');
        $this->assertMailSentToAt(1, 'fcs-demo-superadmin@mailinator.com');

        $this->assertNotNull($customer->activate_email_code);

        // try to activate user with wrong activation code
        $this->get(Configure::read('app.slugHelper')->getActivateEmailAddress('adfasdfaa'));
        $this->assertFlashMessage('Deine E-Mail-Adresse wurde bereits aktiviert oder der Aktivierungscode war nicht gültig.');

        // try to activate user with correct activation code
        $this->get(Configure::read('app.slugHelper')->getActivateEmailAddress($customer->activate_email_code));
        $this->runAndAssertQueue();

        $customersTable = $this->getTableLocator()->get('Customers');
        $customer = $customersTable->find('all',
            conditions: [
                $customersTable->aliasField('email') => $email,
            ],
        )->first();
        $this->assertNull($customer->activate_email_code);
        $this->assertEquals(true, (bool) $customer->active);

        $this->assertMailSubjectContainsAt(2, 'Deine E-Mail-Adresse wurde erfolgreich aktiviert.');
        $this->assertMailContainsAttachment('Nutzungsbedingungen.pdf');

        $this->assertFlashMessage('Deine E-Mail-Adresse wurde erfolgreich aktiviert, dein Passwort wurde dir soeben zugeschickt.');

    }

    public function testRegistrationIgnoresProtectedFieldsOnTopLevel(): void
    {
        $this->registrationDataEmpty['antiSpam'] = 4;
        $this->addValidRegistrationData();

        // protected fields outside of "Customers" are merged by the marshaller and must not be applied either
        $this->registrationDataEmpty['id_default_group'] = Customer::GROUP_SUPERADMIN;
        $this->registrationDataEmpty['active'] = APP_ON;
        $this->registrationDataEmpty['shopping_price'] = Customer::ZERO_PRICE;
        $this->registrationDataEmpty['exclude_from_recommendations'] = '1';
        $this->registrationDataEmpty['Customers']['exclude_from_recommendations'] = '1';

        $email = 'new-foodcoopshop-member-3@mailinator.com';
        $customer = $this->saveAndCheckValidCustomer($this->registrationDataEmpty, $email);
        $this->assertEquals(Customer::SELLING_PRICE, $customer->shopping_price);
        $this->assertFalse((bool) $customer->exclude_from_recommendations);
    }

    public function testLoginPageEscapesRedirectWhenSignedIn(): void
    {
        $this->loginAsCustomer();
        $this->get($this->Slug->getLogin("/');alert(1);//"));
        $this->assertResponseOk();
        $this->assertResponseNotContains("init('/');alert(1);//')");
        $this->assertResponseContains('ModalLogout.init("\\/\\u0027);alert(1);\\/\\/");');
    }

    public function testLogoutRedirectsOnlyToLocalPaths(): void
    {
        $this->loginAsCustomer();
        $this->get($this->Slug->getLogout('/neue-produkte'));
        $this->assertRedirect('/neue-produkte');

        foreach (['https://example.com', '//example.com', '/\\example.com'] as $redirect) {
            $this->loginAsCustomer();
            $this->get($this->Slug->getLogout($redirect));
            $this->assertRedirect('/');
        }
    }

    public function testLoginPageWithOutputStringReplacements(): void
    {
        Configure::write('app.outputStringReplacements',
           include(APP . 'Services/OutputFilter/config/de_DE/memberClientConfig.php'),
        );
        $this->get($this->Slug->getLogin());
        $this->assertResponseContains('Kundenkonto erstellen');
    }

    /**
     * @param array<string, mixed> $data
     */
    private function saveAndCheckValidCustomer(array $data, string $email): Customer
    {

        $customerFirstname = '  John  ';
        $customerLastname = '<b>Doe</b>';
        $customerCity = 'Scharnstein';
        $customerAddressEmail = $email;
        $customerAddress1 = 'Mainstreet 1';
        $customerAddress2 = 'Door 4';
        $customerPostcode = '4644';
        $customerPhoneMobile = '+436989898';
        $customerPhone = '07659856565';

        $customers = $data['Customers'] ?? null;
        $this->assertIsArray($customers);
        $addressCustomer = $customers['address_customer'] ?? null;
        $this->assertIsArray($addressCustomer);

        $customers['firstname'] = $customerFirstname;
        $customers['lastname'] = $customerLastname;
        $customers['terms_of_use_accepted_date_checkbox'] = 1;
        $addressCustomer['email'] = $customerAddressEmail;
        $addressCustomer['city'] = $customerCity;
        $addressCustomer['address1'] = $customerAddress1;
        $addressCustomer['address2'] = $customerAddress2;
        $addressCustomer['postcode'] = $customerPostcode;
        $addressCustomer['phone_mobile'] = $customerPhoneMobile;
        $addressCustomer['phone'] = $customerPhone;

        $customers['address_customer'] = $addressCustomer;
        $data['Customers'] = $customers;

        $this->addCustomer($data);

        $customersTable = $this->getTableLocator()->get('Customers');
        $customer = $customersTable->find('all',
            conditions: [
                $customersTable->aliasField('email') => $customerAddressEmail,
            ],
            contain: [
                'AddressCustomers',
            ]
        )->first();


        // check customer record
        $this->assertEquals(false, (bool) $customer->active);
        $this->assertEquals(Customer::GROUP_MEMBER, $customer->id_default_group);
        $this->assertEquals($customerAddressEmail, $customer->email);
        $this->assertEquals('John', $customer->firstname);
        $this->assertEquals('Doe', $customer->lastname);
        $this->assertEquals(1, $customer->email_order_reminder_enabled);
        $this->assertEquals(date('Y-m-d'), $customer->terms_of_use_accepted_date->i18nFormat(Configure::read('DateFormat.Database')));

        // check address record
        $this->assertEquals('John', $customer->address_customer->firstname);
        $this->assertEquals('Doe', $customer->address_customer->lastname);
        $this->assertEquals($customerAddressEmail, $customer->address_customer->email);
        $this->assertEquals($customerAddress1, $customer->address_customer->address1);
        $this->assertEquals($customerAddress2, $customer->address_customer->address2);
        $this->assertEquals($customerCity, $customer->address_customer->city);
        $this->assertEquals($customerPostcode, $customer->address_customer->postcode);
        $this->assertEquals($customerPhoneMobile, $customer->address_customer->phone_mobile);
        $this->assertEquals($customerPhone, $customer->address_customer->phone);

        return $customer;
    }

    public function testDeleteWithNotYetBilledOrdersAndNotEqualPayments(): void
    {

        $this->loginAsSuperadmin();
        $this->ajaxPost('/admin/customers/delete/' . Configure::read('test.superadminId'), [
            'referer' => '/'
        ]);
        $response = $this->getJsonDecodedResponse();
        $this->assertRegExpWithUnquotedString('<ul><li>Anzahl der Bestellungen, die noch nicht mit dem Hersteller verrechnet wurden: 3.</li><li>Das Guthaben beträgt 92,02 €. Es muss 0 betragen.</li>', $response->msg);
        $customersTable = $this->getTableLocator()->get('Customers');
        $customer = $customersTable->find('all',
            conditions: [
                $customersTable->aliasField('id_customer') => Configure::read('test.customerId'),
            ]
        )->first();
        $this->assertNotEmpty($customer);
    }

    public function testDeleteWithNotApprovedPayments(): void
    {

        $paymentsTable = $this->getTableLocator()->get('Payments');
        $paymentId = 1;
        $paymentsTable->save(
            $paymentsTable->patchEntity(
                $paymentsTable->get($paymentId),
                [
                    'date_add' => new Date(),
                    'approval' => APP_OFF
                ]
            )
        );

        $this->loginAsSuperadmin();
        $this->ajaxPost('/admin/customers/delete/' . Configure::read('test.superadminId'), [
            'referer' => '/'
        ]);
        $response = $this->getJsonDecodedResponse();
        $this->assertRegExpWithUnquotedString('<li>Anzahl der nicht bestätigten Guthaben-Aufladungen in den letzten 2 Jahren: 1.</li>', $response->msg);
        $customersTable = $this->getTableLocator()->get('Customers');
        $customer = $customersTable->find('all',
            conditions: [
                $customersTable->aliasField('id_customer') => Configure::read('test.customerId'),
            ]
        )->first();
        $this->assertNotEmpty($customer);
    }

    public function testDeleteOk(): void
    {
        $this->resetCustomerCreditBalance();
        $this->loginAsSuperadmin();
        $this->ajaxPost('/admin/customers/delete/' . Configure::read('test.customerId'), [
            'referer' => '/'
        ]);
        $customersTable = $this->getTableLocator()->get('Customers');
        $customer = $customersTable->find('all',
            conditions: [
                $customersTable->aliasField('id_customer') => Configure::read('test.customerId'),
            ]
        )->first();
        $this->assertEmpty($customer);
    }

    public function testLogin(): void
    {
        // 1) login
        $userEmail = Configure::read('test.loginEmailSuperadmin');
        $this->post($this->Slug->getLogin(), [
            'email' => $userEmail,
            'passwd' => Configure::read('test.loginPassword'),
            'remember_me' => true
        ]);

        $this->assertSession(Configure::read('test.superadminId'), 'Auth');

        // 5) logout
        $this->logout();
    }

    /**
     * Remember-me-Cookie wird bei jedem Request verlaengert, ohne die Session-Identitaet neu zu setzen.
     * Frueher lief das ueber Authentication->setIdentity(): clearIdentity()/persistIdentity() erneuern die
     * Session-ID bei jedem Request, dadurch scheiterte jedes Formular mit FormProtection ("Bad Request").
     * Hinweis: Die Session-ID-Erneuerung selbst laesst sich hier nicht pruefen, im CLI ist Session::renew()
     * wirkungslos. Der Test sichert das Verhalten ab: genau ein neu gesetzter CookieAuth-Cookie mit Wert,
     * Anmeldung in der Session bleibt erhalten.
     */
    public function testRememberMeCookieRefreshKeepsSessionIdentity(): void
    {
        $this->loginAsSuperadmin();
        $this->cookieEncrypted(AppCookieAuthenticator::COOKIE_NAME, 'dummy', 'aes', Configure::read('Security.cookieKey'));
        $this->get('/');
        $this->assertResponseOk();

        $rememberMeCookies = array_values(array_filter(
            $this->_response->getHeader('Set-Cookie'),
            fn(string $header) => str_starts_with($header, AppCookieAuthenticator::COOKIE_NAME . '='),
        ));
        $this->assertCount(1, $rememberMeCookies, join("\n", $rememberMeCookies));
        $this->assertStringStartsNotWith(AppCookieAuthenticator::COOKIE_NAME . '=;', $rememberMeCookies[0]);
        $this->assertSession(Configure::read('test.superadminId'), 'Auth');
    }

    /**
     * Regressionstest "Bad Request" (FormProtectionException) bei "Angemeldet bleiben":
     * Ein normaler Request einer bereits angemeldeten Sitzung mit Remember-me-Cookie darf die Session-ID
     * nicht erneuern, sonst passt das FormProtection-Token des zuvor ausgelieferten Formulars nicht mehr.
     * Im CLI ist Session::renew() wirkungslos, daher wird die Session im Controller durch einen Spy ersetzt,
     * der die renew()-Aufrufe zaehlt (vor beforeFilter, also vor checkLoginState()).
     */
    public function testRememberMeCookieRefreshDoesNotRenewSessionId(): void
    {
        $spySession = new class extends Session {
            public int $renewCalls = 0;
            public function renew(): void
            {
                $this->renewCalls++;
                parent::renew();
            }
        };
        $listener = function (EventInterface $event) use ($spySession): void {
            /** @var Controller $controller */
            $controller = $event->getSubject();
            $request = $controller->getRequest();
            $spySession->write((array) $request->getSession()->read());
            $controller->setRequest($request->withAttribute('session', $spySession));
        };
        EventManager::instance()->on('Controller.initialize', ['priority' => 1], $listener);

        try {
            $this->loginAsSuperadmin();
            $this->cookieEncrypted(AppCookieAuthenticator::COOKIE_NAME, 'dummy', 'aes', Configure::read('Security.cookieKey'));
            $this->get('/');
        } finally {
            EventManager::instance()->off('Controller.initialize', $listener);
        }

        $this->assertResponseOk();
        $rememberMeCookies = array_filter(
            $this->_response->getHeader('Set-Cookie'),
            fn(string $header) => str_starts_with($header, AppCookieAuthenticator::COOKIE_NAME . '=')
                && !str_starts_with($header, AppCookieAuthenticator::COOKIE_NAME . '=;'),
        );
        $this->assertNotEmpty($rememberMeCookies, 'Remember-me-Cookie wurde nicht verlaengert.');
        $this->assertSame(0, $spySession->renewCalls, 'Session-ID wurde bei einem normalen Request erneuert.');
        $this->assertSame(Configure::read('test.superadminId'), $spySession->read('Auth'));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function addCustomer(array $data): ResponseInterface
    {
        $this->post($this->Slug->getRegistration(), $data);
        return $this->_response;
    }
}
