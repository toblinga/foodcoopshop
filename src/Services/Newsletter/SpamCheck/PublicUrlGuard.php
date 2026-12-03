<?php
declare(strict_types=1);

namespace App\Services\Newsletter\SpamCheck;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 *
 * Schutz gegen SSRF (Security-Review F2): Der Server darf nur oeffentliche Adressen abrufen.
 * Loest den Host auf und liefert die erste IP nur, wenn ALLE aufgeloesten Adressen oeffentlich sind
 * (keine Loopback-, privaten, Link-Local- oder reservierten Bereiche). Die gelieferte IP wird beim
 * Abruf fest verwendet (CURLOPT_RESOLVE), damit ein zweiter DNS-Lookup nicht auf eine interne Adresse zeigt.
 */
class PublicUrlGuard
{

    /**
     * @param (\Closure(string): list<string>)|null $resolver liefert die IPs eines Hosts (fuer Tests austauschbar)
     */
    public function __construct(private readonly ?\Closure $resolver = null)
    {
    }

    /**
     * @return array{host: string, port: int, ip: string}|null null = Abruf nicht erlaubt
     */
    public function check(string $url): ?array
    {
        $parts = parse_url($url);
        if ($parts === false) {
            return null;
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower(trim((string)($parts['host'] ?? ''), '[]'));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if (!in_array($port, [80, 443], true)) {
            return null;
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : $this->resolve($host);
        if ($ips === []) {
            return null;
        }
        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                return null;
            }
        }
        return ['host' => $host, 'port' => $port, 'ip' => $ips[0]];
    }

    public static function isPublicIp(string $ip): bool
    {
        // IPv4-gemappte IPv6-Adressen (::ffff:127.0.0.1) wie IPv4 pruefen
        if (preg_match('/^::ffff:(\d{1,3}(?:\.\d{1,3}){3})$/i', $ip, $m)) {
            $ip = $m[1];
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $long = ip2long($ip);
            // 100.64.0.0/10 (Carrier-NAT), 192.0.0.0/24, 198.18.0.0/15 (Benchmark) zusaetzlich sperren
            foreach ([['100.64.0.0', 10], ['192.0.0.0', 24], ['198.18.0.0', 15]] as [$net, $bits]) {
                $mask = -1 << (32 - $bits);
                if (($long & $mask) === (ip2long($net) & $mask)) {
                    return false;
                }
            }
            return true;
        }
        // IPv6: Unique-Local fc00::/7 und Link-Local fe80::/10 sicherheitshalber explizit
        $bin = inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        $first = ord($bin[0]);
        $second = ord($bin[1]);
        if (($first & 0xfe) === 0xfc || ($first === 0xfe && ($second & 0xc0) === 0x80)) {
            return false;
        }
        return true;
    }

    /**
     * @return list<string>
     */
    private function resolve(string $host): array
    {
        if ($this->resolver !== null) {
            return ($this->resolver)($host);
        }
        $ips = [];
        $v4 = @gethostbynamel($host);
        if ($v4 !== false) {
            $ips = $v4;
        }
        $v6 = @dns_get_record($host, DNS_AAAA);
        if (is_array($v6)) {
            foreach ($v6 as $record) {
                if (!empty($record['ipv6'])) {
                    $ips[] = (string)$record['ipv6'];
                }
            }
        }
        return array_values(array_unique($ips));
    }

}
