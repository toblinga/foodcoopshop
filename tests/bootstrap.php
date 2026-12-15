<?php
declare(strict_types=1);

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
use Cake\Core\Configure;
use Cake\Utility\Security;
use Migrations\Migrations;
use Migrations\TestSuite\Migrator;

require dirname(__DIR__) . '/vendor/autoload.php';

require dirname(__DIR__) . '/config/bootstrap.php';

// parallel test runs share the test database and break each other's fixtures
// keep the handle in $GLOBALS, phpunit includes this file in a method scope and would release the lock
$GLOBALS['testRunLock'] = fopen(TMP . 'phpunit.lock', 'c');
if ($GLOBALS['testRunLock'] === false || !flock($GLOBALS['testRunLock'], LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, 'Another test run is still active (e.g. an aborted docker exec). Wait for it or kill it: pkill -f vendor/bin/phpunit' . PHP_EOL);
    exit(1);
}

// 1) import structure
$migrator = new Migrator();
$migrator->runMany([
    ['plugin' => 'Queue', 'connection' => 'test'],
]);

// 2) run new migrations (located in main folder)
//$migrator->run([], false); // causes "Going to drop all tables in this source, and re-apply migrations."
$migrations = new Migrations();
$markAsMigratedMigrations = [
    '20240313184917_ManufacturerLoginFix',
    '20230612181632_AddConfigurationTextForHome',
    '20250209201857_AddConfigurationShowOnlyProductsForNextWeekFilterEnabled',
    '20260530113000_AddHomeHeaderPromo',
    '20260610160000_AddHomeBlocks',
    '20260612120000_AddConfigurationFontsForHomeTexts',
    // settings that are part of the ConfigurationsFixture (otherwise duplicate keys on a fresh test database)
    '20261120120000_AddConfigurationBillOrdersWithoutInvoices',
    '20261120130000_AddConfigurationContacts',
    '20261201100000_AddNewsletterSizeLimits',
    '20261202100000_AddConfigurationSes',
    '20261118120000_AddConfigurationPickupDayExceptions',
    '20261127100100_AddConfigurationNewsletter',
    // Mail-Protokoll: Einstellung steht im ConfigurationsFixture, Cronjob-Zeile würde mit dem CronjobsFixture kollidieren
    '20261215100100_AddConfigurationMailLogRetention',
    '20261215100200_AddCronjobCleanupMailLogs',
    '20261215100400_AddConfigurationSesFeedbackRetention',
    // Online-Zeitraum: Cronjob-Zeile würde mit dem CronjobsFixture kollidieren (der Befehl wird direkt getestet)
    '20261218100100_AddCronjobDeactivateExpiredProducts',
    // Löschfristen: Einstellungen im ConfigurationsFixture, Cronjob-Zeile würde mit dem CronjobsFixture kollidieren
    '20261220100100_AddConfigurationDataRetention',
    '20261220100200_AddCronjobDataRetention',
    '20261220100300_AddConfigurationRetentionBackupsActionLogs',
    '20261220100400_AddConfigurationDataRetentionEnabled',
    // Produktempfehlung "Dazu passt": Einstellungen stehen im ConfigurationsFixture, Cronjob-Zeile würde mit dem CronjobsFixture kollidieren
    '20261221100200_AddConfigurationProductRecommendation',
    '20261221100300_AddCronjobProductRecommendations',
    // Empfaenger Produkt-Feedback: Einstellung steht im ConfigurationsFixture
    '20261222100000_AddConfigurationFeedbackRecipient',
    // Name unter der Bestell-Mail an die Hersteller: Einstellung steht im ConfigurationsFixture
    '20261224100000_AddConfigurationOrderListEmailSenderName',
];
foreach($markAsMigratedMigrations as $markAsMigratedMigration) {
    $migrations->markMigrated($markAsMigratedMigration, ['connection' => 'test']);
}
$migrations->migrate(['connection' => 'test']);

Configure::write('appDb.FCS_DEFAULT_LOCALE', 'de_DE'); // manually set locale as fixtures are not loaded yet
require dirname(__DIR__) . '/config/bootstrap_locale.php';

Security::setSalt(Configure::read('Security.salt_for_unit_tests'));

// always set to app.customerMainNamePart to firstname for unit tests even if different in custom_config.php
Configure::write('app.customerMainNamePart', 'firstname');
