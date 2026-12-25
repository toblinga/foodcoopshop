<?php
declare(strict_types=1);

use App\Model\Entity\Page;

/**
 * app.config.php
 * this file contains the main configuration for foodcoopshop
 *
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

define('APP_ON', 1);
define('APP_OFF', 0);
define('APP_DEL', -1);

define('PHONE_REGEX', '/^[0-9 ()+-\/]{7,20}$/');
define('EMAIL_REGEX', '/([a-z0-9_\.\-])+\@(([a-z0-9\-])+\.)+([a-z0-9]{2,10})+/i');
define('ZIP_REGEX', '/^[0-9]{4,5}$/');
define('BIC_REGEX', '/^[a-z]{6}[2-9a-z][0-9a-np-z]([a-z0-9]{3}|x{3})?$/i');
define('HTTPS_REGEX', '/^https\:\/\//');
// copied from Cake/Utility/Validation.php with additional $ at the end
define('HOSTNAME_REGEX', '/(?:[_\p{L}0-9][-_\p{L}0-9]*\.)*(?:[\p{L}0-9][-\p{L}0-9]{0,62})\.(?:(?:[a-z]{2}\.)?[a-z]{2,})$/');

return [
    'Migrations' => [
        'legacyTables' => false,
    ],
    'Email' => [
        'default' => [
            'emailFormat' => 'html',
            'transport' => 'default',
            'charset' => 'utf-8',
            'headerCharset' => 'utf-8',
        ],
    ],
    'Security' => [
        'salt_for_unit_tests' => 'afe52441c09f053e0c0c0f23f3a73cfe6202f7e4a8a64891477a2d290fccf75d'
    ],
    'app' => [
        'testDebug' => false, // for debugging - keeps test data in test database after test 
        'jsNamespace' => 'foodcoopshop',
        'filesDir' => DS . 'files',
        'tmpWwwDir' => DS . 'tmp',
        'allowedImageMimeTypes' => [
            'JPG' => 'image/jpeg', // keep jpg as first element for best performance
            'PNG' => 'image/png',
            'GIF'=> 'image/gif',
            'WEBP'=> 'image/webp',
            'JFIF' => 'image/jpeg',
        ],
        'uploadedImagesDir' => DS . 'files' . DS . 'images',
        'uploadedFilesDir' => DS . 'files' . DS . 'files',
        'customerImagesDir' => ROOT . DS . 'files_private'. DS . 'customers',
        'folder_invoices' => ROOT . DS . 'files_private'. DS . 'invoices',
        'folder_order_lists' => ROOT . DS . 'files_private' . DS .'order_lists',

        /**
         * all the default values in this block can be overwritten in the manufacturer settings
         */
        'defaultSendOrderList' => 1,
        'defaultSendInvoice' => 1,
        'defaultTaxId' => 2,
        'defaultTaxIdPurchasePrice' => 2,
        'defaultSendInstantOrderNotification' => 1,
        'defaultSendOrderedProductDeletedNotification' => 1,
        'defaultSendOrderedProductPriceChangedNotification' => 1,
        'defaultSendOrderedProductAmountChangedNotification' => 1,
        'isDepositEnabled' => true,
        'depositPaymentCashlessStartDate' => '2016-01-01',
        'depositForManufacturersStartDate' => '2016-01-01',

        /**
         * 'Raiffeisen' OR 'Volksbank' OR 'Sparkasse' OR 'GlsBank'
         */
        'bankNameForCreditSystem' => 'Raiffeisen',

        /**
         * should names of members be shown as "John Doe" or "Doe John"
         * options:
         * - firstname
         * - lastname
         */
        'customerMainNamePart' => 'firstname',

        'showManufacturerImprint' => true,
        /**
         * Which members are part of the contacts API / CardDAV address book.
         * The setting in the admin area (Settings, FCS_CONTACTS_MODE) wins. This value is only
         * the fallback if that setting is missing or invalid, and the start value of the migration
         * that creates the setting (ContactsSettingsService::getMode()). Options:
         * - consent: only members who agreed in their profile (opt-in, checkbox in the profile)
         * - opt_out: all active members except those who objected in their profile (checkbox in the profile)
         * - all: all active members, no setting in the profile (the privacy policy informs about it)
         */
        'contactsMode' => 'consent',
        'termsOfUseEnabled' => true,
        'generalTermsAndConditionsEnabled' => true,
        'rightOfWithdrawalEnabled' => true,
        'showPaymentInfoText' => true,
        'showManufacturerListAndDetailPage' => true,
        'showPickupPlaceInfo' => true,
        'selfServiceModeAutoLogoutDesktopEnabled' => true,
        'selfServiceModeShowOnlyStockProducts' => true,
        'selfServiceModeAutoGenerateInvoice' => true,
        'selfServiceModeAutoLoginInsecureModeEnabled' => false,
        'selfServiceLoginCustomers' => [
            // [
            //     'id' => 1,
            //     'label' => 'City A',
            //     'customerId' => 33,
            // ],
        ],
        'selfServicePaymentTypes' => [
            // [
            //     'id' => 1, 
            //     'payment_type' => 'Bar',
            //     'payment_text' => 'Bitte Einkauf in Bar bezahlen.',
            // ],
        ],
        'selfServiceEasyModeEnabled' => false,
        'selfServiceIsAmountValidationEnabled' => true,
        'showOrderedProductsTotalAmountInCatalog' => false,
        'applyOpenOrderCheckForOrderReminder' => true,
        'changeOpenOrderDetailPriceOnProductPriceChangeDefaultEnabled' => false,

        /**
         * id of the category "all products"
         */
        'categoryAllProducts' => 20,

        /**
         * Öffentliche Newsletter-Anmeldung: Schutz gegen Bots (siehe NewsletterSignupGuard).
         * Überschreibbar in custom_config.php, z. B. 'app' => ['newsletterSignupProtection' => ['maxConfirmationMailsPerDay' => 50]]
         */
        'newsletterSignupProtection' => [
            'minSeconds' => 3,                       // schneller abgeschickt => verwerfen
            'maxSeconds' => 7200,                    // länger offen => "bitte noch einmal abschicken"
            'maxConfirmationMailsPerIpPerHour' => 1, // Bestätigungsmails über die Website je IP und Stunde
            'maxConfirmationMailsPerDay' => 20,      // Bestätigungsmails über die Website in 24 Stunden insgesamt
            'resendPendingAfterHours' => 24,         // unbestätigte Adresse frühestens dann erneut anschreiben
            'maxUnsubscribeLinkMailsPerIpPerHour' => 3, // Abmeldelinks (/newsletter/abmelden) je IP und Stunde
            // Admin-Seite Newsletter > Anmeldeschutz: dort gespeicherte Werte gehen diesen Standardwerten vor
            // (minSeconds, maxSeconds, maxConfirmationMailsPerIpPerHour, maxConfirmationMailsPerDay und die folgenden)
            'countryFilterEnabled' => true,          // nur Anmeldungen aus allowedCountries (Länderdaten: bin/cake newsletter update_country_ranges)
            'allowedCountries' => ['AT', 'DE', 'CH'],
            'captchaEnabled' => true,                // ALTCHA (Proof-of-Work im Browser, selbst gehostet, ohne Konto)
            'captchaMaxNumber' => 100000,            // Schwierigkeit der ALTCHA-Prüfung
            'captchaHmacKey' => '',                  // leer = aus Security.salt abgeleitet
        ],

        'logoFileName' => 'logo.png',
        'logoWidth' => 220, //int
        'logoMaxHeight' => 120,  // int or string 'auto'

        /**
         * image upload sizes and suffixes
         */
        'productImageSizes' => [
            '150' => ['suffix' => '-home_default'],      // list page
            '358' => ['suffix' => '-large_default'],     // detail page
            '800' => ['suffix' => '-thickbox_default'],   // lightbox
        ],
        'blogPostImageSizes' => [
            '170' => ['suffix' => '-home-default'],     // detail / list page
            '800' => ['suffix' => '-single-default'],    // lightbox
        ],
        'pageImageSizes' => [
            '170' => ['suffix' => '-home-default'],     // list page
            Page::IMAGE_MOBILE_WIDTH => ['suffix' => '-mobile-default', 'scaleDown' => true], // mobile
            Page::IMAGE_UPLOAD_MAX_WIDTH => ['suffix' => '-single-default', 'scaleDown' => true], // lightbox
        ],
        'customerImageSizes' => [
            '200' => ['suffix' => '-small'],  // list page
            '800' => ['suffix' => '-large'],  // lightbox
            '1200' => ['suffix' => '-xxl'],    // lightbox
        ],
        'manufacturerImageSizes' => [
            '200' => ['suffix' => '-medium_default'],  // detail / list page
            '800' => ['suffix' => '-large_default'],    // lightbox
        ],
        'categoryImageSizes' => [
            '717' => ['suffix' => '-category_default'], // detail AND lightbox
        ],
        'sliderImageSizes' => [
            '908' => ['suffix' => '-slider'], // detail AND lightbox
        ],
        // Startseiten-Bloecke: 500 px fuer normale Bildschirme, groessere Stufen fuer hochaufloesende
        // Bildschirme (Retina/Handy, per srcset). '-block' muss zuletzt stehen: saveUploadedImage gibt den
        // Dateinamen der letzten Groesse zurueck, und die Startseite sucht die SVG-Zeichnung neben '-block'.
        'blockImageSizes' => [
            '1500' => ['suffix' => '-block-1500', 'scaleDown' => true, 'quality' => 85],
            '1000' => ['suffix' => '-block-1000', 'scaleDown' => true, 'quality' => 85],
            '500' => ['suffix' => '-block', 'scaleDown' => true, 'quality' => 90],
        ],
        /**
         * Hochaufloesende Bilder (Fork): Breitenstaffel fuer srcset, jede Stufe im Originalformat und als WebP
         * ("<id>-w<breite>.<ext>" neben den bisherigen Groessen, die unveraendert bleiben). Es wird nie
         * hochskaliert. Das Original liegt geschuetzt unter originalsDir (nicht im Webroot), laengste Kante
         * hoechstens originalMaxEdge. Nach einer Aenderung der Breiten: bin/cake images_regenerate --execute --force
         */
        'responsiveImages' => [
            'types' => ['products', 'blog_posts', 'manufacturers', 'categories'],
            'widths' => [
                '200' => ['quality' => 85, 'webpQuality' => 82], // Listen am Desktop (Produktliste 150 px)
                '400' => ['quality' => 82, 'webpQuality' => 80],
                '800' => ['quality' => 82, 'webpQuality' => 80],
                '1200' => ['quality' => 80, 'webpQuality' => 78],
                '1600' => ['quality' => 80, 'webpQuality' => 78],
                '2400' => ['quality' => 78, 'webpQuality' => 75],
            ],
            'originalMaxEdge' => 4000,
            'originalsDir' => ROOT . DS . 'files_private' . DS . 'image-originals',
        ],
        // sRGB-Profil, nach dem eingebettete Farbprofile (z. B. Adobe RGB) beim Upload umgerechnet werden,
        // bevor die Metadaten entfernt werden (ImageMetadataService). Fehlt die Datei, wird nur bereinigt.
        'srgbIccProfile' => ROOT . DS . 'vendor' . DS . 'tecnickcom' . DS . 'tcpdf' . DS . 'include' . DS . 'sRGB.icc',
        'tmpUploadImagesDir' => DS . 'tmp' . DS . 'images',
        'tmpUploadFilesDir' => DS . 'tmp' . DS . 'files',

        'countryId' => 2, // austria: 2, germany: 1

        /**
         * date of the last update of terms of use
         */
        'termsOfUseLastUpdate' => '2016-11-28',

        'implementedLocales' => ['de_DE', 'en_US', 'ru_RU'],

        // must be a valid 6-digit hex code
        'customThemeMainColor' => '#719f41',

        'isBlogFeatureEnabled' => true,

        'applyOrdersNotYetBilledCheckOnDeletingCustomers' => true,

        'applyPaymentsOkCheckOnDeletingCustomers' => true,

        'confirmNewSuperadminPayments' => true,

        'isCustomerAllowedToModifyOwnOrders' => true,

        /**
         * max login attempts (email/password and barcode) per ip address within the given window (seconds)
         * self-service terminals share one ip address, so the limit must not be too low
         */
        'loginRateLimit' => [
            'limit' => 30,
            'window' => 600,
        ],

        'isCustomerAllowedToViewOwnOrders' => true,

        'isZeroTaxEnabled' => true,

        'showTaxInOrderConfirmationEmail' => true,

        // additionalTextForInvoice - for invoices to customers (not available if hello cash is used!)
        'additionalTextForInvoice' => '',

        // eg '20-12' for 20th december (format: 'mm-dd'), leave empty to disable
        'extraBillingDayForManufacturers' => '',

        'showStatisticsForAdmins' => true,

        'sendEmailWhenOrderDetailQuantityChanged' => true,

        'maxProductAmountForCart' => 250,

        // if set, a paypal.me-link is added to the invoice-to-customer email
        'paypalMeUsername' => '',

        'helloCashRestEndpoint' => 'https://api.hellocash.business/api/v1',

        'helloCashAtCredentials' => [
            'token' => '',
            'cashier_id' => 0,
            'payment_type_cash' => 'Bar',
            'payment_type_cashless' => 'Guthaben-System',
        ],

        'helloCashAccountChangedDate' => '2020-01-01',

        'isPaidCashForManualCustomerInvoiceGenerationDefaultEnabled' => true,

        'configurationHelper' => new App\View\Helper\ConfigurationHelper(new Cake\View\View()),
        'htmlHelper' => new App\View\Helper\MyHtmlHelper(new Cake\View\View()),
        'timeHelper' => new App\View\Helper\MyTimeHelper(new Cake\View\View()),
        'numberHelper' => new App\View\Helper\MyNumberHelper(new Cake\View\View()),
        'slugHelper' => new App\View\Helper\SlugHelper(new Cake\View\View()),
        'pricePerUnitHelper' => new App\View\Helper\PricePerUnitHelper(new Cake\View\View())
    ],
    'DateFormat' => [
        'Database' => 'yyyy-MM-dd',
        'DatabaseWithTime' => 'yyyy-MM-dd HH:mm:ss',
        'DatabaseAlt' => 'Y-m-d',
        'DatabaseWithTimeAlt' => 'Y-m-d H:i:s',
        'DatabaseWithTimeAndMicrosecondsAlt' => 'Y-m-d H:i:s.u',
        'DateWithTimeForFilename' => 'Y-m-d_H-i-s',
    ],
];
