<?php
declare(strict_types=1);

namespace App\Services\Newsletter;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Hilfsfunktionen für IP-Adressen und CIDR-Bereiche (IPv4 und IPv6). Adressen werden als Binärwerte wie von
 * inet_pton() verarbeitet (4 bzw. 16 Bytes, Netzwerk-Byte-Reihenfolge). Innerhalb einer IP-Version sind alle Werte
 * gleich lang, darum lassen sie sich direkt per strcmp() bzw. in MySQL als VARBINARY vergleichen.
 *
 * IPv4-Adressen in IPv6-Schreibweise (::ffff:1.2.3.4) werden als IPv4 behandelt.
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class IpRange
{

    public const SUGGESTED_PREFIX_V4 = 24;
    public const SUGGESTED_PREFIX_V6 = 48;

    /**
     * @return array{version: int, bin: string}|null
     */
    public static function parseIp(?string $ip): ?array
    {
        $ip = trim((string)$ip);
        if ($ip === '' || strlen($ip) > 45) {
            return null;
        }
        // Zonen-Angabe (fe80::1%eth0) gehört nicht zur Adresse
        $ip = preg_replace('/%.*$/', '', $ip) ?? '';
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $bin = inet_pton($ip);
        if ($bin === false) {
            return null;
        }
        if (strlen($bin) === 16 && str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff")) {
            return ['version' => 4, 'bin' => substr($bin, 12)];
        }
        return ['version' => strlen($bin) === 4 ? 4 : 6, 'bin' => $bin];
    }

    /**
     * Prüft und normalisiert eine Eingabe "Adresse/Präfix" oder eine einzelne Adresse (= /32 bzw. /128).
     * Die Startadresse wird auf den Netzanfang gesetzt (10.1.2.3/24 => 10.1.2.0/24).
     *
     * @return array{cidr: string, version: int, start: string, end: string, prefix: int}|null
     */
    public static function parseCidr(?string $input): ?array
    {
        $input = trim((string)$input);
        if ($input === '' || strlen($input) > 49) {
            return null;
        }
        $prefix = null;
        $address = $input;
        if (str_contains($input, '/')) {
            [$address, $prefixText] = explode('/', $input, 2);
            if (!preg_match('/^\d{1,3}$/', $prefixText)) {
                return null;
            }
            $prefix = (int)$prefixText;
        }
        if (str_contains($address, '%')) {
            return null;
        }
        $parsed = self::parseIp($address);
        if ($parsed === null) {
            return null;
        }
        $bits = $parsed['version'] === 4 ? 32 : 128;
        $mappedV4 = $parsed['version'] === 4 && str_contains($address, ':');
        if ($prefix === null) {
            $prefix = $bits;
        } elseif ($mappedV4) {
            // ::ffff:1.2.3.0/120 => 1.2.3.0/24
            if ($prefix < 96) {
                return null;
            }
            $prefix -= 96;
        }
        if ($prefix < 0 || $prefix > $bits) {
            return null;
        }
        $mask = self::mask($prefix, $parsed['version']);
        $start = $parsed['bin'] & $mask;
        $end = $parsed['bin'] | ~$mask;
        $text = inet_ntop($start);
        if ($text === false) {
            return null;
        }
        return [
            'cidr' => $text . '/' . $prefix,
            'version' => $parsed['version'],
            'start' => $start,
            'end' => $end,
            'prefix' => $prefix,
        ];
    }

    /**
     * Vorschlag für den Sperrbereich einer Adresse: IPv4 /24, IPv6 /48.
     */
    public static function suggestCidr(?string $ip): ?string
    {
        $parsed = self::parseIp($ip);
        if ($parsed === null) {
            return null;
        }
        $prefix = $parsed['version'] === 4 ? self::SUGGESTED_PREFIX_V4 : self::SUGGESTED_PREFIX_V6;
        $text = inet_ntop($parsed['bin']);
        if ($text === false) {
            return null;
        }
        return self::parseCidr($text . '/' . $prefix)['cidr'] ?? null;
    }

    public static function mask(int $prefix, int $version): string
    {
        $bytes = $version === 4 ? 4 : 16;
        $mask = '';
        for ($i = 0; $i < $bytes; $i++) {
            $bitsInByte = max(0, min(8, $prefix - $i * 8));
            $mask .= chr($bitsInByte === 0 ? 0 : (0xff << (8 - $bitsInByte)) & 0xff);
        }
        return $mask;
    }

    /**
     * Binärwert + 1 (für das Zusammenfassen aneinandergrenzender Bereiche). Bei Überlauf null.
     */
    public static function increment(string $bin): ?string
    {
        for ($i = strlen($bin) - 1; $i >= 0; $i--) {
            $byte = ord($bin[$i]);
            if ($byte < 255) {
                $bin[$i] = chr($byte + 1);
                return $bin;
            }
            $bin[$i] = "\0";
        }
        return null;
    }

    public static function contains(string $start, string $end, string $bin): bool
    {
        return strlen($start) === strlen($bin) && strcmp($start, $bin) <= 0 && strcmp($bin, $end) <= 0;
    }

}
