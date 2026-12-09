<?php
declare(strict_types=1);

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
 */

namespace App\Test\TestCase\Services\Newsletter\SpamCheck;

use App\Services\Newsletter\SpamCheck\HttpLinkProbe;
use App\Services\Newsletter\SpamCheck\LinkProbeInterface;
use App\Services\Newsletter\SpamCheck\PublicUrlGuard;
use Cake\TestSuite\TestCase;

/**
 * Security-Review F2: Linkcheck darf keine internen Adressen abrufen.
 */
class PublicUrlGuardTest extends TestCase
{

    /**
     * @param array<string, list<string>> $dns
     */
    private function guard(array $dns): PublicUrlGuard
    {
        return new PublicUrlGuard(fn(string $host): array => $dns[$host] ?? []);
    }

    public function testPublicHostIsAllowed(): void
    {
        $target = $this->guard(['www.example.com' => ['93.184.215.14']])->check('https://www.example.com/pfad?x=1');
        $this->assertSame(['host' => 'www.example.com', 'port' => 443, 'ip' => '93.184.215.14'], $target);
    }

    public function testInternalTargetsAreBlocked(): void
    {
        $guard = $this->guard([
            'intern.example.com' => ['10.0.0.5'],
            'gemischt.example.com' => ['93.184.215.14', '192.168.1.10'],
            'v6.example.com' => ['fd00::1'],
            'leer.example.com' => [],
        ]);
        foreach ([
            'http://127.0.0.1/',
            'http://[::1]/',
            'http://169.254.169.254/latest/meta-data/',
            'http://100.64.1.1/',
            'http://[::ffff:127.0.0.1]/',
            'https://intern.example.com/',
            'https://gemischt.example.com/',
            'https://v6.example.com/',
            'https://leer.example.com/',
            'https://www.example.com:8080/',
            'https://user:pass@www.example.com/',
            'ftp://www.example.com/',
            'file:///etc/passwd',
            'gopher://127.0.0.1:6379/',
        ] as $url) {
            $this->assertNull($guard->check($url), $url);
        }
    }

    public function testIsPublicIp(): void
    {
        $this->assertTrue(PublicUrlGuard::isPublicIp('93.184.215.14'));
        $this->assertTrue(PublicUrlGuard::isPublicIp('2606:2800:21f:cb07:6820:80da:af6b:8b2c'));
        foreach (['127.0.0.1', '10.1.2.3', '172.16.0.1', '192.168.178.155', '169.254.1.1', '0.0.0.0', '::1', 'fe80::1', 'fc00::1', 'kein-ip'] as $ip) {
            $this->assertFalse(PublicUrlGuard::isPublicIp($ip), $ip);
        }
    }

    public function testProbeDoesNotCallBlockedTargets(): void
    {
        $probe = new HttpLinkProbe('Test', $this->guard(['intern.example.com' => ['10.0.0.5']]));
        $this->assertSame(LinkProbeInterface::NOT_CHECKED, $probe->status('https://intern.example.com/', 1));
        $this->assertSame(LinkProbeInterface::NOT_CHECKED, $probe->status('http://127.0.0.1/', 1));
    }

    public function testAbsoluteUrl(): void
    {
        $this->assertSame('https://a.example/x', HttpLinkProbe::absoluteUrl('https://a.example/p/q', '/x'));
        $this->assertSame('https://a.example/p/x', HttpLinkProbe::absoluteUrl('https://a.example/p/q', 'x'));
        $this->assertSame('https://b.example/y', HttpLinkProbe::absoluteUrl('https://a.example/p', '//b.example/y'));
        $this->assertSame('http://127.0.0.1/', HttpLinkProbe::absoluteUrl('https://a.example/p', 'http://127.0.0.1/'));
    }

}
