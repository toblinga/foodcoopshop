<?php
declare(strict_types=1);

namespace App\Services\Newsletter;

use Cake\Cache\Cache;
use Cake\Database\Connection;
use Cake\Log\Log;
use Cake\ORM\TableRegistry;
use Throwable;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Erster Schritt der öffentlichen Newsletter-Anmeldung: IP-Sperrliste, Ausnahmeliste und Länderfilter.
 *
 * 1. Adresse in der Ausnahmeliste (list = allow) => erlaubt, Sperrliste und Länderfilter gelten nicht
 * 2. Adresse in der Sperrliste (list = block) => ip_blocked
 * 3. Länderfilter an und Länderdaten geladen: Land der Adresse nicht in der Länderliste => country_not_allowed.
 *    Adressen ohne Eintrag in den Länderdaten (z. B. aus Nordamerika, Asien oder private Netze) gelten als
 *    "außerhalb". Sind keine Länderdaten geladen, wird nicht blockiert (nur Sperrliste), im error.log steht dann
 *    einmal am Tag eine Warnung.
 *
 * Ländercodes laut RIPE-Delegationsdatei: das Land, in dem der Adressbereich registriert ist, nicht der genaue
 * Standort. Für Sonderfälle gibt es die Ausnahmeliste.
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class NewsletterIpFilter
{

    public const LIST_BLOCK = 'block';
    public const LIST_ALLOW = 'allow';

    public const RULES_TABLE = 'fcs_newsletter_ip_rules';
    public const COUNTRY_TABLE = 'fcs_newsletter_country_ranges';

    private const NO_COUNTRY_DATA_NOTICE_CACHE_KEY = 'newsletter_no_country_data_notice_';

    protected Connection $connection;

    public function __construct()
    {
        /** @var Connection $connection */
        $connection = TableRegistry::getTableLocator()->get('NewsletterSubscribers')->getConnection();
        $this->connection = $connection;
    }

    /**
     * Rückgabe: null = darf weiter, sonst NewsletterSignupGuard::REASON_IP_BLOCKED oder REASON_COUNTRY_NOT_ALLOWED.
     */
    public function getRejectReason(?string $ip): ?string
    {
        $parsed = IpRange::parseIp($ip);
        if ($parsed !== null && $this->findRule(self::LIST_ALLOW, $parsed['version'], $parsed['bin']) !== null) {
            return null;
        }
        if ($parsed !== null && $this->findRule(self::LIST_BLOCK, $parsed['version'], $parsed['bin']) !== null) {
            return NewsletterSignupGuard::REASON_IP_BLOCKED;
        }
        if (!NewsletterProtectionSettings::getBool('countryFilterEnabled')) {
            return null;
        }
        if (!$this->hasCountryData()) {
            self::warnNoCountryData();
            return null;
        }
        $country = $parsed !== null ? $this->getCountry($parsed['version'], $parsed['bin']) : null;
        if ($country === null || !in_array($country, NewsletterProtectionSettings::getAllowedCountries(), true)) {
            return NewsletterSignupGuard::REASON_COUNTRY_NOT_ALLOWED;
        }
        return null;
    }

    /**
     * @return array<string, mixed>|null erste passende Regel (id, cidr, note)
     */
    public function findRule(string $list, int $version, string $bin): ?array
    {
        $hex = bin2hex($bin);
        try {
            $row = $this->connection->execute(
                'SELECT id, cidr, note FROM ' . self::RULES_TABLE . '
                 WHERE list = ? AND ip_version = ? AND range_start <= UNHEX(?) AND range_end >= UNHEX(?)
                 ORDER BY id LIMIT 1',
                [$list, $version, $hex, $hex],
            )->fetch('assoc');
        } catch (Throwable $e) {
            // Tabelle fehlt (Migration noch nicht gelaufen)
            return null;
        }
        return is_array($row) ? $row : null;
    }

    /**
     * Ländercode zur Adresse oder null (in keinem Bereich). Die Bereiche überlappen sich nicht, darum reicht der
     * Bereich mit dem größten Anfang <= Adresse (Index ip_version, range_start).
     */
    public function getCountry(int $version, string $bin): ?string
    {
        $hex = bin2hex($bin);
        try {
            $row = $this->connection->execute(
                'SELECT country_code, HEX(range_end) AS range_end FROM ' . self::COUNTRY_TABLE . '
                 WHERE ip_version = ? AND range_start <= UNHEX(?)
                 ORDER BY range_start DESC LIMIT 1',
                [$version, $hex],
            )->fetch('assoc');
        } catch (Throwable $e) {
            return null;
        }
        if (!is_array($row)) {
            return null;
        }
        $end = hex2bin(strtolower((string)$row['range_end']));
        if ($end === false || strlen($end) !== strlen($bin) || strcmp($bin, $end) > 0) {
            return null;
        }
        return (string)$row['country_code'];
    }

    public function getCountryForIp(?string $ip): ?string
    {
        $parsed = IpRange::parseIp($ip);
        return $parsed === null ? null : $this->getCountry($parsed['version'], $parsed['bin']);
    }

    public function hasCountryData(): bool
    {
        try {
            return $this->connection->execute('SELECT 1 FROM ' . self::COUNTRY_TABLE . ' LIMIT 1')->fetch() !== false;
        } catch (Throwable $e) {
            return false;
        }
    }

    public function countCountryRanges(): int
    {
        try {
            return (int)$this->connection->execute('SELECT COUNT(*) FROM ' . self::COUNTRY_TABLE)->fetchColumn(0);
        } catch (Throwable $e) {
            return 0;
        }
    }

    private static ?string $noCountryDataWarned = null;

    public static function resetNoCountryDataWarning(): void
    {
        self::$noCountryDataWarned = null;
        Cache::delete(self::NO_COUNTRY_DATA_NOTICE_CACHE_KEY . date('Ymd'));
    }

    public static function warnNoCountryData(): void
    {
        $key = self::NO_COUNTRY_DATA_NOTICE_CACHE_KEY . date('Ymd');
        // static: auch wenn der Cache nicht beschreibbar ist, höchstens einmal je Prozess
        if (self::$noCountryDataWarned === $key || Cache::read($key) !== null) {
            return;
        }
        self::$noCountryDataWarned = $key;
        Cache::write($key, 1);
        Log::warning('Newsletter-Anmeldeschutz: Der Länderfilter ist eingeschaltet, aber es sind keine Länderdaten geladen. '
            . 'Anmeldungen werden derzeit nur gegen die IP-Sperrliste geprüft. Abhilfe: bin/cake newsletter update_country_ranges');
    }

}
