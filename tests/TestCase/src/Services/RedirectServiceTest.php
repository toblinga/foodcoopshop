<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services;

use App\Services\Redirect\RedirectService;
use Cake\TestSuite\TestCase;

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
class RedirectServiceTest extends TestCase
{

    public function testNormalizePath(): void
    {
        $this->assertSame('/old-page', RedirectService::normalizePath('/old-page/'));
        $this->assertSame('/old-page', RedirectService::normalizePath(' /old-page '));
        $this->assertSame('/', RedirectService::normalizePath('/'));
        $this->assertSame('', RedirectService::normalizePath('  '));
    }

    public function testIsValidSource(): void
    {
        $this->assertTrue(RedirectService::isValidSource('/old-page'));
        $this->assertFalse(RedirectService::isValidSource('old-page'));
        $this->assertFalse(RedirectService::isValidSource('//evil'));
        $this->assertFalse(RedirectService::isValidSource('/old page'));
        $this->assertFalse(RedirectService::isValidSource('/old?x=1'));
    }

    public function testIsValidTarget(): void
    {
        $this->assertTrue(RedirectService::isValidTarget('/new-page/'));
        $this->assertTrue(RedirectService::isValidTarget('https://shop.example.org/'));
        $this->assertTrue(RedirectService::isValidTarget('https://shop.example.org:8443/x?y=1'));
        $this->assertFalse(RedirectService::isValidTarget('http://shop.example.org/'));
        $this->assertFalse(RedirectService::isValidTarget('//evil.example.org/'));
        $this->assertFalse(RedirectService::isValidTarget('javascript:alert(1)'));
        $this->assertFalse(RedirectService::isValidTarget('new-page'));
        $this->assertFalse(RedirectService::isValidTarget(''));
    }

    public function testParseCsvWithHeaderAndDefaultStatus(): void
    {
        $csv = "alt;neu;status\n/old-page/;/new-page/;302\n/old-shop;https://shop.example.org/;\n/plain;/plain-new\n";
        $result = RedirectService::parseCsv($csv);

        $this->assertSame([], $result['invalid']);
        $this->assertCount(3, $result['rows']);
        $this->assertSame(['line' => 2, 'source_path' => '/old-page', 'target_path' => '/new-page/', 'status_code' => 302], $result['rows'][0]);
        $this->assertSame(301, $result['rows'][1]['status_code']);
        $this->assertSame(301, $result['rows'][2]['status_code']);
    }

    public function testParseCsvWithoutHeaderBomCommentsAndCrLf(): void
    {
        $csv = "\xEF\xBB\xBF# Kommentar\r\n/old-page/;/new-page/\r\n\r\n";
        $result = RedirectService::parseCsv($csv);

        $this->assertSame([], $result['invalid']);
        $this->assertCount(1, $result['rows']);
        $this->assertSame('/old-page', $result['rows'][0]['source_path']);
    }

    public function testParseCsvReportsInvalidLines(): void
    {
        $csv = implode("\n", [
            'alt;neu;status',
            '/only-one-column',
            '/a;/b;303',
            'no-slash;/b',
            '/c;javascript:alert(1)',
            '/d;/e;301;extra',
            '/dup;/x',
            '/dup/;/y',
        ]);
        $result = RedirectService::parseCsv($csv);

        $this->assertCount(1, $result['rows']);
        $this->assertSame('/dup', $result['rows'][0]['source_path']);
        $this->assertSame([2, 3, 4, 5, 6, 8], array_column($result['invalid'], 'line'));
    }

    public function testBuildLocationKeepsQueryString(): void
    {
        $this->assertSame('/new-page/', RedirectService::buildLocation('/new-page/', ''));
        $this->assertSame('/new-page/?a=1&b=2', RedirectService::buildLocation('/new-page/', 'a=1&b=2'));
        $this->assertSame('/new-page/?x=1&a=1', RedirectService::buildLocation('/new-page/?x=1', 'a=1'));
    }

    public function testFindRedirectIsCaseSensitiveAndNormalizesTrailingSlash(): void
    {
        $map = [
            '/old-page' => ['target_path' => '/new-page/', 'status_code' => 301],
        ];

        $this->assertSame(['target_path' => '/new-page/', 'status_code' => 301], RedirectService::findRedirect('/old-page/', $map));
        $this->assertSame(['target_path' => '/new-page/', 'status_code' => 301], RedirectService::findRedirect('/old-page', $map));
        $this->assertNull(RedirectService::findRedirect('/Old-Page', $map));
        $this->assertNull(RedirectService::findRedirect('/unknown', $map));
        $this->assertNull(RedirectService::findRedirect('', $map));
    }

}
