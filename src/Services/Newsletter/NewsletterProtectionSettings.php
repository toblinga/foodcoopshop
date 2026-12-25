<?php
declare(strict_types=1);

namespace App\Services\Newsletter;

use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use Throwable;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Einstellungen des Anmeldeschutzes (Admin: Newsletter > Anmeldeschutz), gespeichert in
 * fcs_newsletter_protection_settings. Reihenfolge: Wert aus der Datenbank, sonst app.newsletterSignupProtection
 * (config/app_config.php bzw. custom_config.php), sonst der eingebaute Standard.
 *
 * Außerdem liegt hier der Stand der Länderdaten (countryData*), den der Import schreibt.
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class NewsletterProtectionSettings
{

    public const TABLE = 'fcs_newsletter_protection_settings';

    // in der Admin-Seite einstellbare Zahlen: Schlüssel => [Standard, Minimum, Maximum]
    public const INT_SETTINGS = [
        'maxConfirmationMailsPerIpPerHour' => [NewsletterSignupGuard::DEFAULT_MAX_MAILS_PER_IP_PER_HOUR, 0, 100],
        'maxConfirmationMailsPerDay' => [NewsletterSignupGuard::DEFAULT_MAX_MAILS_PER_DAY, 0, 10000],
        'minSeconds' => [NewsletterSignupGuard::DEFAULT_MIN_SECONDS, 0, 600],
        'maxSeconds' => [NewsletterSignupGuard::DEFAULT_MAX_SECONDS, 300, 86400],
        'captchaMaxNumber' => [NewsletterCaptchaService::DEFAULT_MAX_NUMBER, 1000, 5000000],
    ];

    public const BOOL_SETTINGS = [
        'countryFilterEnabled' => true,
        'captchaEnabled' => true,
    ];

    public const DEFAULT_ALLOWED_COUNTRIES = ['AT', 'DE', 'CH'];

    public const KEY_ALLOWED_COUNTRIES = 'allowedCountries';
    public const KEY_COUNTRY_DATA_UPDATED_AT = 'countryDataUpdatedAt';
    public const KEY_COUNTRY_DATA_ROWS = 'countryDataRows';
    public const KEY_COUNTRY_DATA_SOURCE = 'countryDataSource';

    /**
     * @var array<string, string|null>|null
     */
    private static ?array $values = null;

    /**
     * @return array<string, string|null>
     */
    private static function load(): array
    {
        if (self::$values !== null) {
            return self::$values;
        }
        $values = [];
        try {
            $rows = TableRegistry::getTableLocator()->get('NewsletterSubscribers')->getConnection()
                ->execute('SELECT setting, value FROM ' . self::TABLE)->fetchAll('assoc');
            foreach ($rows as $row) {
                $values[(string)$row['setting']] = $row['value'] !== null ? (string)$row['value'] : null;
            }
        } catch (Throwable $e) {
            // Tabelle fehlt (Migration noch nicht gelaufen): Standardwerte verwenden
            $values = [];
        }
        self::$values = $values;
        return $values;
    }

    public static function reset(): void
    {
        self::$values = null;
    }

    public static function getRaw(string $key): ?string
    {
        return self::load()[$key] ?? null;
    }

    public static function getInt(string $key): int
    {
        [$default, $min, $max] = self::INT_SETTINGS[$key];
        $value = self::getRaw($key);
        if ($value === null || !is_numeric($value)) {
            $value = Configure::read('app.newsletterSignupProtection.' . $key);
        }
        if ($value === null || !is_numeric($value)) {
            return $default;
        }
        return max($min, min($max, (int)$value));
    }

    public static function isDbOverridden(string $key): bool
    {
        return self::getRaw($key) !== null;
    }

    public static function getBool(string $key): bool
    {
        $value = self::getRaw($key);
        if ($value === null) {
            $value = Configure::read('app.newsletterSignupProtection.' . $key);
        }
        if ($value === null) {
            return self::BOOL_SETTINGS[$key];
        }
        return (bool)(int)$value;
    }

    /**
     * @return list<string>
     */
    public static function getAllowedCountries(): array
    {
        $value = self::getRaw(self::KEY_ALLOWED_COUNTRIES);
        if ($value === null) {
            $config = Configure::read('app.newsletterSignupProtection.' . self::KEY_ALLOWED_COUNTRIES);
            $value = is_array($config) ? implode(',', $config) : $config;
        }
        $countries = self::parseCountries((string)($value ?? ''));
        return $countries === [] ? self::DEFAULT_ALLOWED_COUNTRIES : $countries;
    }

    /**
     * "at, de ch" => ['AT', 'DE', 'CH']. Ungültiges wird ignoriert.
     *
     * @return list<string>
     */
    public static function parseCountries(string $value): array
    {
        $result = [];
        foreach (preg_split('/[\s,;]+/', strtoupper($value)) ?: [] as $code) {
            if (preg_match('/^[A-Z]{2}$/', $code) && !in_array($code, $result, true)) {
                $result[] = $code;
            }
        }
        return $result;
    }

    public static function set(string $key, ?string $value, ?int $modifiedBy = null): void
    {
        TableRegistry::getTableLocator()->get('NewsletterSubscribers')->getConnection()->execute(
            'INSERT INTO ' . self::TABLE . ' (setting, value, modified_by, modified) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE value = VALUES(value), modified_by = VALUES(modified_by), modified = VALUES(modified)',
            [$key, $value, $modifiedBy, DateTime::now()->format('Y-m-d H:i:s')],
        );
        self::reset();
    }

    public static function remove(string $key): void
    {
        TableRegistry::getTableLocator()->get('NewsletterSubscribers')->getConnection()
            ->execute('DELETE FROM ' . self::TABLE . ' WHERE setting = ?', [$key]);
        self::reset();
    }

    public static function getCountryDataUpdatedAt(): ?DateTime
    {
        $value = self::getRaw(self::KEY_COUNTRY_DATA_UPDATED_AT);
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return new DateTime($value);
        } catch (Throwable $e) {
            return null;
        }
    }

}
