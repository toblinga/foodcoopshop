<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 1.3
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @author        Mario Rothauer <office@foodcoopshop.com>
 * @copyright     Copyright (c) Mario Rothauer, https://www.rothauer-it.com
 * @link          https://www.foodcoopshop.com
 */
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use App\Test\TestCase\Traits\AssertPagesForErrorsTrait;
use App\Test\TestCase\Traits\LoginTrait;

class ConfigurationsControllerTest extends AppCakeTestCase
{

    use AssertPagesForErrorsTrait;
    use AppIntegrationTestTrait;
    use LoginTrait;

    /**
     * needs to login as superadmin and logs user out automatically
     * @param string|array<string> $newValue
     */
    protected function changeConfigurationEditForm(string $configKey, string|array $newValue): void
    {
        $this->loginAsSuperadmin();
        $configurationsTable = $this->getTableLocator()->get('Configurations');
        $configuration = $configurationsTable->find('all',
            conditions: [
                'Configurations.active' => APP_ON,
                'Configurations.name' => $configKey
            ]
        )->first();
        $this->post('/admin/configurations/edit/'.$configuration->name, [
           'Configurations' => [
               'value' => $newValue,
           ],
           'referer' => '/'
        ]);
    }

    private const PRODUCT_RECOMMENDATION_SETTINGS = [
        'FCS_PRODUCT_RECOMMENDATION_ENABLED',
        'FCS_PRODUCT_RECOMMENDATION_COPURCHASE_MONTHS',
        'FCS_PRODUCT_RECOMMENDATION_POPULAR_WEEKS',
        'FCS_PRODUCT_RECOMMENDATION_MIN_CUSTOMERS',
        'FCS_PRODUCT_RECOMMENDATION_MIN_SUGGESTIONS',
    ];

    /**
     * Alle Einstellungen der Produktempfehlung: Bearbeitungsseite rendert vollstaendig (Formular, Speichern,
     * Ja/Nein-Auswahl), keine alten "Dazu passt"-Texte mehr.
     */
    public function testProductRecommendationConfigurationEditPagesRender(): void
    {
        $this->loginAsSuperadmin();
        foreach (self::PRODUCT_RECOMMENDATION_SETTINGS as $name) {
            $this->get('/admin/configurations/edit/' . $name);
            $this->assertResponseOk($name);
            $this->assertResponseContains('id="configurationEditForm"', $name);
            $this->assertResponseContains('name="Configurations[value]"', $name);
            $this->assertResponseContains('btn btn-success submit', $name);
            $this->assertResponseContains('Das könnte dir auch schmecken', $name);
            $this->assertResponseNotContains('Dazu passt', $name);
        }
        $this->get('/admin/configurations/edit/FCS_PRODUCT_RECOMMENDATION_ENABLED');
        $this->assertResponseContains('<option value="1"');
        $this->assertResponseContains('<option value="0"');

        $this->get('/admin/configurations');
        $this->assertResponseOk();
        $this->assertResponseNotContains('Dazu passt');
    }

    public function testProductRecommendationConfigurationEditFormSave(): void
    {
        $values = [
            'FCS_PRODUCT_RECOMMENDATION_ENABLED' => '1',
            'FCS_PRODUCT_RECOMMENDATION_COPURCHASE_MONTHS' => '12',
            'FCS_PRODUCT_RECOMMENDATION_POPULAR_WEEKS' => '5',
            'FCS_PRODUCT_RECOMMENDATION_MIN_CUSTOMERS' => '4',
            'FCS_PRODUCT_RECOMMENDATION_MIN_SUGGESTIONS' => '3',
        ];
        $configurationsTable = $this->getTableLocator()->get('Configurations');
        foreach ($values as $name => $value) {
            $this->changeConfigurationEditForm($name, $value);
            $this->assertRedirect(null, $name);
            $saved = $configurationsTable->find('all', conditions: ['Configurations.name' => $name])->first();
            $this->assertSame($value, (string) $saved->value, $name);
        }
    }

    public function testProductRecommendationConfigurationEditFormValidation(): void
    {
        $invalid = [
            'FCS_PRODUCT_RECOMMENDATION_ENABLED' => '2',
            'FCS_PRODUCT_RECOMMENDATION_COPURCHASE_MONTHS' => '0',
            'FCS_PRODUCT_RECOMMENDATION_POPULAR_WEEKS' => '53',
            'FCS_PRODUCT_RECOMMENDATION_MIN_CUSTOMERS' => '0',
            'FCS_PRODUCT_RECOMMENDATION_MIN_SUGGESTIONS' => '5',
        ];
        foreach ($invalid as $name => $value) {
            $this->changeConfigurationEditForm($name, $value);
            $this->assertNoRedirect($name);
            $this->assertResponseContains('Bitte gib eine Zahl zwischen', $name);
        }
    }

    public function testConfigurationEditFormFcsAppNameEmpty(): void
    {
        $this->changeConfigurationEditForm('FCS_APP_NAME', '');
        $this->assertResponseContains('Bitte gib den Namen der Foodcoop an.');
    }

    public function testConfigurationEditFormFcsAppNameNotEnoughChars(): void
    {
        $this->changeConfigurationEditForm('FCS_APP_NAME', 'Bla');
        $this->assertResponseContains('Die Anzahl der Zeichen muss zwischen 5 und 255 liegen.');
    }

    public function testConfigurationEditFormFcsRegistrationEmailTextStripTags(): void
    {
        $configurationName = 'FCS_REGISTRATION_EMAIL_TEXT';
        $newValue = '<b>HalloHallo</b>';
        $this->changeConfigurationEditForm($configurationName, $newValue);
        $this->assertFlashMessage('Die Einstellung wurde erfolgreich geändert.');
        $configurationsTable = $this->getTableLocator()->get('Configurations');
        $configuration = $configurationsTable->find('all',
            conditions: [
                'Configurations.name' => $configurationName
            ]
        )->first();
        $this->assertEquals($configuration->value, $newValue, 'html tags stripped');
    }

    public function testConfigurationEditFormFcsAppNameStripTags(): void
    {
        $this->changeConfigurationEditForm('FCS_APP_NAME', '<b>HalloHallo</b>');
        $this->assertFlashMessage('Die Einstellung wurde erfolgreich geändert.');
        $configurationsTable = $this->getTableLocator()->get('Configurations');
        $configuration = $configurationsTable->find('all',
            conditions: [
                'Configurations.name' => 'FCS_APP_NAME'
            ]
        )->first();
        $this->assertEquals($configuration->value, 'HalloHallo', 'html tags not stripped');
    }

    public function testConfigurationEditFormRegistrationNotificationEmailsRemoveWhitspace(): void
    {
        $this->changeConfigurationEditForm('FCS_REGISTRATION_NOTIFICATION_EMAILS', ' office@rothauer-it.com, office@foodcoopshop.com ');
        $this->assertFlashMessage('Die Einstellung wurde erfolgreich geändert.');
        $configurationsTable = $this->getTableLocator()->get('Configurations');
        $configuration = $configurationsTable->find('all',
            conditions: [
                'Configurations.name' => 'FCS_REGISTRATION_NOTIFICATION_EMAILS'
            ]
        )->first();
        $this->assertEquals($configuration->value, 'office@rothauer-it.com,office@foodcoopshop.com');
    }

    public function testConfigurationEditFormAccountingEmails(): void
    {
        $newValue = 'accounting-one@example.com,accounting-two@example.com';
        $this->changeConfigurationEditForm('FCS_ACCOUNTING_EMAIL', ' accounting-one@example.com , accounting-two@example.com ');
        $this->assertFlashMessage('Die Einstellung wurde erfolgreich geändert.');

        $configuration = $this->getTableLocator()->get('Configurations')->get('FCS_ACCOUNTING_EMAIL');
        $this->assertSame($newValue, $configuration->value);
    }

    public function testConfigurationEditFormAccountingEmailsRejectsInvalidAddress(): void
    {
        $this->changeConfigurationEditForm('FCS_ACCOUNTING_EMAIL', 'accounting@example.com,invalid');
        $this->assertResponseContains('Mindestens eine E-Mail-Adresse ist nicht gültig. Mehrere mit Komma trennen.');
    }

    public function testConfigurationEditFormBackupEmailAddressBccRemoveWhitespace(): void
    {
        $this->changeConfigurationEditForm('FCS_BACKUP_EMAIL_ADDRESS_BCC', ' backup-one@example.com , backup-two@example.com ');
        $this->assertFlashMessage('Die Einstellung wurde erfolgreich geändert.');

        $configuration = $this->getTableLocator()->get('Configurations')->get('FCS_BACKUP_EMAIL_ADDRESS_BCC');
        $this->assertSame('backup-one@example.com,backup-two@example.com', $configuration->value);
    }

    public function testShowProductsForGuestsEnabledAndLoggedOut(): void
    {
        $this->changeConfiguration('FCS_SHOW_PRODUCTS_FOR_GUESTS', 1);
        $this->assertShowProductForGuestsEnabledOrLoggedIn($this->getTestUrlsForShowProductForGuests(), false);
    }

    public function testConfigurationEditFormFcsGlobalDeliveryBreak(): void
    {
        $this->changeConfigurationEditForm('FCS_NO_DELIVERY_DAYS_GLOBAL', ['2018-02-02','2018-02-09']);
        $this->assertResponseContains('Für die folgenden Liefertag(e) sind bereits Bestellungen vorhanden: 02.02.2018 (3x).');
    }

    public function testShowProductsForGuestsDisabledAndLoggedIn(): void
    {
        $this->loginAsSuperadmin();
        $this->assertShowProductForGuestsEnabledOrLoggedIn($this->getTestUrlsForShowProductForGuests(), true);
    }

    public function testShowProductsForGuestsDisabledAndLoggedOut(): void
    {
        $this->logout();
        foreach ($this->getTestUrlsForShowProductForGuests() as $url) {
            $this->get($url);
            $this->assertRedirectToLoginPage();
        }
    }

    /**
     * @return list<string>
     */
    private function getTestUrlsForShowProductForGuests(): array
    {
        return [
            $this->Slug->getCategoryDetail(16, 'Fleischprodukte'),
            $this->Slug->getProductDetail(339, 'Kartoffel')
        ];
    }

    /**
     * @param string[] $testUrls
     */
    private function assertShowProductForGuestsEnabledOrLoggedIn(array $testUrls, bool $expectPrice): void
    {
        $this->assertPagesForErrors($testUrls);
        foreach ($testUrls as $url) {
            $this->get($url);
            $priceRegExp = '<div class="price" title=';
            $priceAssertFunction = 'assertRegExpWithUnquotedString';
            if (!$expectPrice) {
                $priceAssertFunction = 'assertDoesNotMatchRegularExpressionWithUnquotedString';
            }
            $this->{$priceAssertFunction}($priceRegExp, $this->_getBodyAsString(), 'price expected: ' . $expectPrice);
        }
    }
}
