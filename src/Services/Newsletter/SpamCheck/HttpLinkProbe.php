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
 * Prueft Linkziele per HEAD (Fallback GET mit Range 0-0, falls HEAD abgelehnt wird).
 * Es wird nur die URL aufgerufen, kein Inhalt der Mail verschickt.
 * Abgerufen werden nur oeffentliche Adressen (PublicUrlGuard), auch bei Weiterleitungen.
 */
final class HttpLinkProbe implements LinkProbeInterface
{

    private const MAX_REDIRECTS = 5;

    public function __construct(
        private readonly string $userAgent = 'FoodCoopShop-Newsletter-Linkcheck/1.0',
        private readonly PublicUrlGuard $guard = new PublicUrlGuard(),
    ) {
    }

    public function status(string $url, int $timeout): int
    {
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return 0;
        }
        if (!function_exists('curl_init')) {
            return self::NOT_CHECKED;
        }
        $status = $this->follow($url, $timeout, true);
        if (in_array($status, [0, 403, 405, 501], true)) {
            $status = $this->follow($url, $timeout, false);
        }
        return $status;
    }

    /**
     * Weiterleitungen werden selbst verfolgt, damit jedes Ziel vorher geprueft wird (Security-Review F2).
     */
    private function follow(string $url, int $timeout, bool $head): int
    {
        for ($i = 0; $i <= self::MAX_REDIRECTS; $i++) {
            $target = $this->guard->check($url);
            if ($target === null) {
                return self::NOT_CHECKED;
            }
            [$status, $location] = $this->request($url, $target, $timeout, $head);
            if ($status < 300 || $status >= 400 || $location === '') {
                return $status;
            }
            $url = self::absoluteUrl($url, $location);
        }
        return 0;
    }

    /**
     * @param array{host: string, port: int, ip: string} $target
     * @return array{0: int, 1: string}
     */
    private function request(string $url, array $target, int $timeout, bool $head): array
    {
        $ip = str_contains($target['ip'], ':') ? '[' . $target['ip'] . ']' : $target['ip'];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_NOBODY => $head,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => $this->userAgent,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_RESOLVE => [$target['host'] . ':' . $target['port'] . ':' . $ip],
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_RANGE => $head ? null : '0-0',
        ]);
        curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $location = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        return [$status, $location];
    }

    public static function absoluteUrl(string $base, string $location): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $location)) {
            return $location;
        }
        $parts = parse_url($base);
        $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (str_starts_with($location, '//')) {
            return ($parts['scheme'] ?? 'https') . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        $path = (string)($parts['path'] ?? '/');
        $dir = substr($path, 0, (int)strrpos($path, '/') + 1);
        return $origin . ($dir === '' ? '/' : $dir) . $location;
    }

}
