<?php
declare(strict_types=1);

use App\Services\Newsletter\IpRange;
use Cake\TestSuite\TestCase;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class IpRangeTest extends TestCase
{

    public function testParseCidrIpv4(): void
    {
        $range = IpRange::parseCidr('45.14.165.169/24');
        $this->assertNotNull($range);
        $this->assertSame('45.14.165.0/24', $range['cidr']);
        $this->assertSame(4, $range['version']);
        $this->assertSame(inet_pton('45.14.165.0'), $range['start']);
        $this->assertSame(inet_pton('45.14.165.255'), $range['end']);

        // einzelne Adresse = /32
        $single = IpRange::parseCidr(' 193.68.88.118 ');
        $this->assertSame('193.68.88.118/32', $single['cidr']);
        $this->assertSame($single['start'], $single['end']);

        $this->assertSame('0.0.0.0/0', IpRange::parseCidr('1.2.3.4/0')['cidr']);
        $this->assertSame('10.0.0.0/9', IpRange::parseCidr('10.100.1.1/9')['cidr']);
    }

    public function testParseCidrIpv6(): void
    {
        $range = IpRange::parseCidr('2a01:e5c0:97b3::2/36');
        $this->assertSame('2a01:e5c0:9000::/36', $range['cidr']);
        $this->assertSame(6, $range['version']);
        $this->assertSame(inet_pton('2a01:e5c0:9fff:ffff:ffff:ffff:ffff:ffff'), $range['end']);

        $this->assertSame('2a01:e5c0:95f2::2/128', IpRange::parseCidr('2A01:E5C0:95F2:0:0:0:0:2')['cidr']);
        $this->assertSame('2a01:e5c0:95f2::/48', IpRange::parseCidr('2a01:e5c0:95f2::2/48')['cidr']);
        // IPv4 in IPv6-Schreibweise wird IPv4
        $this->assertSame('1.2.3.0/24', IpRange::parseCidr('::ffff:1.2.3.4/120')['cidr']);
        $this->assertSame('1.2.3.4/32', IpRange::parseCidr('::ffff:1.2.3.4')['cidr']);
    }

    public function testInvalidInputs(): void
    {
        foreach (['', 'abc', '1.2.3', '1.2.3.4/33', '1.2.3.4/-1', '1.2.3.4/', '1.2.3.4/24/1', '2a01::/129', '2a01::1::2', '300.1.1.1', 'fe80::1%eth0', '1.2.3.4/ 24', '::ffff:1.2.3.4/90'] as $input) {
            $this->assertNull(IpRange::parseCidr($input), $input);
        }
        $this->assertNull(IpRange::parseIp(''));
        $this->assertNull(IpRange::parseIp('keine ip'));
    }

    public function testSuggestCidr(): void
    {
        $this->assertSame('45.14.165.0/24', IpRange::suggestCidr('45.14.165.169'));
        $this->assertSame('2a01:e5c0:97b3::/48', IpRange::suggestCidr('2a01:e5c0:97b3::2'));
        $this->assertNull(IpRange::suggestCidr(''));
    }

    public function testContainsAndIncrement(): void
    {
        $range = IpRange::parseCidr('2a01:e5c0:9000::/36');
        $this->assertTrue(IpRange::contains($range['start'], $range['end'], (string)inet_pton('2a01:e5c0:97b3::2')));
        $this->assertTrue(IpRange::contains($range['start'], $range['end'], (string)inet_pton('2a01:e5c0:965f::2')));
        $this->assertFalse(IpRange::contains($range['start'], $range['end'], (string)inet_pton('2a01:e5c0:a000::1')));
        // andere IP-Version passt nie
        $this->assertFalse(IpRange::contains($range['start'], $range['end'], (string)inet_pton('45.14.165.169')));

        $this->assertSame(inet_pton('10.0.1.0'), IpRange::increment((string)inet_pton('10.0.0.255')));
        $this->assertNull(IpRange::increment((string)inet_pton('255.255.255.255')));
    }

}
