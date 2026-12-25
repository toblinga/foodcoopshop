<?php
declare(strict_types=1);

namespace App\Services\Newsletter;

use Cake\Database\Connection;
use Cake\Http\Client;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use RuntimeException;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Lädt die Länderzuordnung der IP-Bereiche aus der Delegationsdatei des RIPE NCC (frei, ohne Konto, ohne
 * Lizenzschlüssel) in fcs_newsletter_country_ranges. Die Datei listet je Zeile einen vergebenen Bereich mit dem
 * Land der Registrierung, z. B. "ripencc|AT|ipv4|2.16.0.0|...". Verwendet werden nur IPv4- und IPv6-Zeilen mit
 * Status allocated oder assigned. Aneinandergrenzende Bereiche desselben Landes werden zusammengefasst.
 *
 * RIPE deckt Europa, den Nahen Osten und Teile Zentralasiens ab, damit alle Adressen aus AT, DE und CH. Adressen
 * anderer Regionen stehen nicht in der Tabelle und gelten im Länderfilter als "außerhalb".
 *
 * Der Austausch läuft in einer Transaktion: Während des Imports sieht die Anmeldung weiter die alten Daten.
 *
 * Aufruf: bin/cake newsletter update_country_ranges [--file <lokale Datei>], Cronjob NewsletterCountryRanges
 * monatlich, Knopf auf der Admin-Seite "Anmeldeschutz".
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class NewsletterCountryRangeImporter
{

    public const SOURCE_URL = 'https://ftp.ripe.net/pub/stats/ripencc/delegated-ripencc-extended-latest';
    public const SOURCE_LABEL = 'RIPE NCC delegated-ripencc-extended-latest';

    // weniger Bereiche sind ein Zeichen für eine kaputte oder abgeschnittene Datei: dann alte Daten behalten
    public const MIN_EXPECTED_RANGES = 10000;

    private const BATCH_SIZE = 500;

    protected Connection $connection;

    public function __construct()
    {
        /** @var Connection $connection */
        $connection = TableRegistry::getTableLocator()->get('NewsletterSubscribers')->getConnection();
        $this->connection = $connection;
    }

    /**
     * Lädt die Datei herunter (oder liest eine lokale Datei) und ersetzt die Länderdaten.
     *
     * @return array{rows: int, lines: int, countries: int, source: string}
     */
    public function import(?string $file = null, int $minExpectedRanges = self::MIN_EXPECTED_RANGES): array
    {
        $tmp = null;
        $source = self::SOURCE_LABEL;
        if ($file === null || $file === '') {
            $tmp = $this->download();
            $file = $tmp;
        } else {
            $source = 'Datei ' . basename($file);
        }
        try {
            $handle = @fopen($file, 'r');
            if ($handle === false) {
                throw new RuntimeException('Datei nicht lesbar: ' . $file);
            }
            try {
                $parsed = $this->parse($handle);
            } finally {
                fclose($handle);
            }
        } finally {
            if ($tmp !== null && is_file($tmp)) {
                unlink($tmp);
            }
        }

        $ranges = self::merge($parsed['ranges']);
        unset($parsed['ranges']);
        if (count($ranges) < $minExpectedRanges) {
            throw new RuntimeException('Länderdaten unvollständig (' . count($ranges) . ' Bereiche), bisherige Daten bleiben.');
        }
        $this->replace($ranges);

        $countries = count(array_unique(array_column($ranges, 3)));
        NewsletterProtectionSettings::set(NewsletterProtectionSettings::KEY_COUNTRY_DATA_UPDATED_AT, DateTime::now()->format('Y-m-d H:i:s'));
        NewsletterProtectionSettings::set(NewsletterProtectionSettings::KEY_COUNTRY_DATA_ROWS, (string)count($ranges));
        NewsletterProtectionSettings::set(NewsletterProtectionSettings::KEY_COUNTRY_DATA_SOURCE, $source . ($parsed['date'] !== '' ? ' vom ' . $parsed['date'] : ''));

        return ['rows' => count($ranges), 'lines' => $parsed['lines'], 'countries' => $countries, 'source' => $source];
    }

    protected function download(): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'fcs-ripe-');
        if ($tmp === false) {
            throw new RuntimeException('Temporäre Datei nicht möglich');
        }
        $client = new Client(['timeout' => 120]);
        $response = $client->get(self::SOURCE_URL, [], ['headers' => ['User-Agent' => 'FoodCoopShop newsletter country filter']]);
        if (!$response->isOk()) {
            unlink($tmp);
            throw new RuntimeException('Download fehlgeschlagen: HTTP ' . $response->getStatusCode());
        }
        $body = $response->getBody();
        $out = fopen($tmp, 'w');
        if ($out === false) {
            throw new RuntimeException('Temporäre Datei nicht beschreibbar');
        }
        if ($body->isSeekable()) {
            $body->rewind();
        }
        while (!$body->eof()) {
            fwrite($out, $body->read(1024 * 1024));
        }
        fclose($out);
        return $tmp;
    }

    /**
     * Liest die Datei. Jeder Bereich wird platzsparend als Zeichenkette abgelegt (siehe encode()), damit auch
     * ~150.000 Zeilen mit wenig Speicher auskommen.
     *
     * @param resource $handle
     * @return array{ranges: list<string>, lines: int, date: string}
     */
    public function parse($handle): array
    {
        $ranges = [];
        $lines = 0;
        $date = '';
        while (($line = fgets($handle)) !== false) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $parts = explode('|', $line);
            // Kopfzeile: 2|ripencc|20261224|...
            if ($date === '' && $parts[0] === '2' && isset($parts[2]) && preg_match('/^\d{8}$/', $parts[2])) {
                $date = substr($parts[2], 6, 2) . '.' . substr($parts[2], 4, 2) . '.' . substr($parts[2], 0, 4);
                continue;
            }
            if (count($parts) < 7) {
                continue;
            }
            [, $cc, $type, $start, $value, , $status] = $parts;
            if (!in_array($type, ['ipv4', 'ipv6'], true) || !in_array($status, ['allocated', 'assigned'], true)) {
                continue;
            }
            $cc = strtoupper($cc);
            if (!preg_match('/^[A-Z]{2}$/', $cc) || !ctype_digit($value)) {
                continue;
            }
            $range = $type === 'ipv4' ? self::ipv4Range($start, (int)$value) : self::ipv6Range($start, (int)$value);
            if ($range === null) {
                continue;
            }
            $lines++;
            $ranges[] = self::encode($range[0], $range[1], $range[2], $cc);
        }
        return ['ranges' => $ranges, 'lines' => $lines, 'date' => $date];
    }

    /**
     * Version (1 Byte), Anfang, Ende, Ländercode. Sortiert nach Version und Anfang, weil beide vorne stehen.
     */
    public static function encode(int $version, string $start, string $end, string $cc): string
    {
        return chr($version) . $start . $end . $cc;
    }

    /**
     * @return array{0: int, 1: string, 2: string, 3: string}
     */
    public static function decode(string $range): array
    {
        $version = ord($range[0]);
        $len = $version === 4 ? 4 : 16;
        return [$version, substr($range, 1, $len), substr($range, 1 + $len, $len), substr($range, 1 + 2 * $len, 2)];
    }

    /**
     * IPv4-Zeilen geben die Anzahl Adressen an (nicht immer eine Zweierpotenz).
     *
     * @return array{0: int, 1: string, 2: string}|null
     */
    public static function ipv4Range(string $start, int $count): ?array
    {
        $startBin = @inet_pton($start);
        if ($startBin === false || strlen($startBin) !== 4 || $count < 1) {
            return null;
        }
        $unpacked = unpack('N', $startBin);
        if ($unpacked === false) {
            return null;
        }
        $startInt = (int)$unpacked[1];
        $endInt = $startInt + $count - 1;
        if ($endInt > 0xFFFFFFFF) {
            return null;
        }
        return [4, $startBin, pack('N', $endInt)];
    }

    /**
     * IPv6-Zeilen geben die Präfixlänge an.
     *
     * @return array{0: int, 1: string, 2: string}|null
     */
    public static function ipv6Range(string $start, int $prefix): ?array
    {
        $cidr = IpRange::parseCidr($start . '/' . $prefix);
        if ($cidr === null || $cidr['version'] !== 6) {
            return null;
        }
        return [6, $cidr['start'], $cidr['end']];
    }

    /**
     * Sortiert und fasst aneinandergrenzende oder überlappende Bereiche desselben Landes zusammen.
     *
     * @param list<string> $ranges kodierte Bereiche (encode())
     * @return list<array{0: int, 1: string, 2: string, 3: string}>
     */
    public static function merge(array $ranges): array
    {
        sort($ranges, SORT_STRING);
        $result = [];
        $last = null;
        foreach ($ranges as $encoded) {
            $range = self::decode($encoded);
            if ($last !== null && $last[0] === $range[0] && $last[3] === $range[3]) {
                $next = IpRange::increment($last[2]);
                if ($next !== null && strcmp($range[1], $next) <= 0) {
                    if (strcmp($range[2], $last[2]) > 0) {
                        $last[2] = $range[2];
                    }
                    continue;
                }
            }
            if ($last !== null) {
                $result[] = $last;
            }
            $last = $range;
        }
        if ($last !== null) {
            $result[] = $last;
        }
        return $result;
    }

    /**
     * @param list<array{0: int, 1: string, 2: string, 3: string}> $ranges
     */
    public function replace(array $ranges): void
    {
        $table = NewsletterIpFilter::COUNTRY_TABLE;
        $this->connection->transactional(function (Connection $connection) use ($ranges, $table): void {
            // DELETE statt TRUNCATE: TRUNCATE beendet die Transaktion
            $connection->execute('DELETE FROM ' . $table);
            foreach (array_chunk($ranges, self::BATCH_SIZE) as $chunk) {
                $placeholders = [];
                $params = [];
                foreach ($chunk as [$version, $start, $end, $cc]) {
                    $placeholders[] = '(?, UNHEX(?), UNHEX(?), ?)';
                    array_push($params, $version, bin2hex($start), bin2hex($end), $cc);
                }
                $connection->execute(
                    'INSERT INTO ' . $table . ' (ip_version, range_start, range_end, country_code) VALUES ' . implode(',', $placeholders),
                    $params,
                );
            }
        });
    }

}
