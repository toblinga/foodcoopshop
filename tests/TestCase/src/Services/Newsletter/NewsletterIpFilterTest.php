<?php
declare(strict_types=1);

use App\Services\Newsletter\NewsletterCountryRangeImporter;
use App\Services\Newsletter\NewsletterIpFilter;
use App\Services\Newsletter\NewsletterIpRuleService;
use App\Services\Newsletter\NewsletterProtectionSettings;
use App\Services\Newsletter\NewsletterSignupGuard;
use App\Test\TestCase\AppCakeTestCase;
use Cake\Cache\Cache;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * IP-Sperrliste, Ausnahmeliste, Länderfilter und Import der RIPE-Delegationsdatei.
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class NewsletterIpFilterTest extends AppCakeTestCase
{

    // Auszug im Format der RIPE-Delegationsdatei (Bereiche wie in der echten Datei)
    public const SAMPLE_FILE = TESTS . 'config' . DS . 'data' . DS . 'ripe-delegated-sample.txt';

    public function setUp(): void
    {
        parent::setUp();
        Cache::clear();
    }

    private function importSample(): void
    {
        (new NewsletterCountryRangeImporter())->import(self::SAMPLE_FILE, 1);
    }

    private function addRule(string $list, string $cidr): void
    {
        $result = (new NewsletterIpRuleService())->add($list, $cidr, 'Test', 92);
        $this->assertSame([], $result['errors']);
    }

    public function testImportParsesMergesAndStoresStatus(): void
    {
        $this->importSample();
        $filter = new NewsletterIpFilter();
        // 80.120.0.0/13 und 80.128.0.0/16 grenzen aneinander (AT) => ein Bereich
        $this->assertSame(7 - 1 + 3, $filter->countCountryRanges());
        $this->assertSame('AT', $filter->getCountryForIp('77.116.10.20'));
        $this->assertSame('AT', $filter->getCountryForIp('80.127.255.255'));
        $this->assertSame('AT', $filter->getCountryForIp('80.128.0.1'));
        $this->assertSame('DE', $filter->getCountryForIp('91.15.255.255'));
        $this->assertSame('CH', $filter->getCountryForIp('85.1.2.3'));
        $this->assertSame('AT', $filter->getCountryForIp('2a02:8388:1234::1'));
        $this->assertSame('DE', $filter->getCountryForIp('2003:e5:1::1'));
        $this->assertSame('US', $filter->getCountryForIp('2a01:e5c0:97b3::2'));
        $this->assertNull($filter->getCountryForIp('5.0.0.1'));
        $this->assertNull($filter->getCountryForIp('80.129.0.0'));
        $this->assertNull($filter->getCountryForIp('8.8.8.8'));
        $this->assertNotNull(NewsletterProtectionSettings::getCountryDataUpdatedAt());
        $this->assertStringContainsString('24.12.2026', (string)NewsletterProtectionSettings::getRaw(NewsletterProtectionSettings::KEY_COUNTRY_DATA_SOURCE));
        // Cronjob ist angebunden
        $this->assertSame(\App\Command\NewsletterCountryRangesCommand::class, \App\Command\CronCommandFactory::get('NewsletterCountryRanges'));
    }

    public function testIncompleteImportKeepsOldData(): void
    {
        $this->importSample();
        $file = tempnam(sys_get_temp_dir(), 'ripe');
        file_put_contents($file, "ripencc|AT|ipv4|1.0.0.0|256|20000101|allocated|x\n");
        try {
            (new NewsletterCountryRangeImporter())->import($file);
            $this->fail('Exception erwartet');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('unvollständig', $e->getMessage());
        } finally {
            unlink($file);
        }
        $this->assertSame('AT', (new NewsletterIpFilter())->getCountryForIp('77.116.10.20'));
    }

    public function testCountryFilterOnlyDach(): void
    {
        $this->importSample();
        $filter = new NewsletterIpFilter();
        foreach (['77.116.10.20', '80.122.3.4', '91.2.3.4', '85.0.0.9', '2a02:8388:1::5', '2003:e5::7'] as $ip) {
            $this->assertNull($filter->getRejectReason($ip), $ip);
        }
        foreach (['2a01:e5c0:97b3::2', '2a01:e5c0:95f2::2', '45.14.165.169', '193.68.88.118', '193.148.57.106', '8.8.8.8', '127.0.0.1', '', 'kaputt'] as $ip) {
            $this->assertSame(NewsletterSignupGuard::REASON_COUNTRY_NOT_ALLOWED, $filter->getRejectReason($ip), $ip);
        }

        // Länderliste änderbar
        NewsletterProtectionSettings::set(NewsletterProtectionSettings::KEY_ALLOWED_COUNTRIES, 'AT');
        $this->assertSame(NewsletterSignupGuard::REASON_COUNTRY_NOT_ALLOWED, $filter->getRejectReason('91.2.3.4'));
        $this->assertNull($filter->getRejectReason('77.116.10.20'));

        // Schalter aus => kein Länderfilter
        NewsletterProtectionSettings::set('countryFilterEnabled', '0');
        $this->assertNull($filter->getRejectReason('2a01:e5c0:97b3::2'));
        $this->assertNull($filter->getRejectReason('8.8.8.8'));
    }

    public function testWithoutCountryDataNothingIsBlockedButWarnedOncePerDay(): void
    {
        NewsletterIpFilter::resetNoCountryDataWarning();
        $filter = new NewsletterIpFilter();
        $this->assertFalse($filter->hasCountryData());
        $readLog = fn(): string => (string)file_get_contents(ROOT . DS . 'logs' . DS . 'error.log') . (string)file_get_contents(ROOT . DS . 'logs' . DS . 'cli-error.log');
        $this->assertNull($filter->getRejectReason('2a01:e5c0:97b3::2'));
        $afterFirst = substr_count($readLog(), 'keine Länderdaten geladen');
        $this->assertGreaterThan(0, $afterFirst);
        // weitere Anmeldungen am selben Tag: keine weitere Warnung
        $this->assertNull($filter->getRejectReason('8.8.8.8'));
        $this->assertNull($filter->getRejectReason('45.14.165.169'));
        $this->assertSame($afterFirst, substr_count($readLog(), 'keine Länderdaten geladen'));
        $this->resetLogs();

        // Sperrliste greift trotzdem
        $this->addRule(NewsletterIpFilter::LIST_BLOCK, '2a01:e5c0:9000::/36');
        $this->assertSame(NewsletterSignupGuard::REASON_IP_BLOCKED, $filter->getRejectReason('2a01:e5c0:97b3::2'));
    }

    public function testBlockListIpv4AndIpv6(): void
    {
        NewsletterProtectionSettings::set('countryFilterEnabled', '0');
        $this->addRule(NewsletterIpFilter::LIST_BLOCK, '2a01:e5c0:9000::/36');
        $this->addRule(NewsletterIpFilter::LIST_BLOCK, '45.14.165.0/24');
        $this->addRule(NewsletterIpFilter::LIST_BLOCK, '193.68.88.118');
        $filter = new NewsletterIpFilter();
        foreach (['2a01:e5c0:97b3::2', '2a01:e5c0:95f2::2', '2a01:e5c0:965f::2', '2a01:e5c0:95bd::2', '45.14.165.169', '45.14.165.1', '193.68.88.118', '::ffff:45.14.165.169'] as $ip) {
            $this->assertSame(NewsletterSignupGuard::REASON_IP_BLOCKED, $filter->getRejectReason($ip), $ip);
        }
        foreach (['2a01:e5c0:a000::1', '2a01:e5c0:8fff::1', '45.14.166.1', '193.68.88.119', '193.148.57.106'] as $ip) {
            $this->assertNull($filter->getRejectReason($ip), $ip);
        }
    }

    public function testAllowListOverridesBlockListAndCountryFilter(): void
    {
        $this->importSample();
        $this->addRule(NewsletterIpFilter::LIST_BLOCK, '77.116.0.0/16');
        $this->addRule(NewsletterIpFilter::LIST_ALLOW, '77.116.5.0/24');
        $this->addRule(NewsletterIpFilter::LIST_ALLOW, '2a01:e5c0:97b3::/48');
        $filter = new NewsletterIpFilter();
        $this->assertSame(NewsletterSignupGuard::REASON_IP_BLOCKED, $filter->getRejectReason('77.116.4.1'));
        $this->assertNull($filter->getRejectReason('77.116.5.1'));
        $this->assertNull($filter->getRejectReason('2a01:e5c0:97b3::2'));
        $this->assertSame(NewsletterSignupGuard::REASON_COUNTRY_NOT_ALLOWED, $filter->getRejectReason('2a01:e5c0:95f2::2'));
    }

    public function testRuleValidation(): void
    {
        $service = new NewsletterIpRuleService();
        $this->assertArrayHasKey('cidr', $service->add(NewsletterIpFilter::LIST_BLOCK, '1.2.3.4/40', '', null)['errors']);
        $this->assertArrayHasKey('cidr', $service->add(NewsletterIpFilter::LIST_BLOCK, 'abc', '', null)['errors']);
        $this->assertArrayHasKey('cidr', $service->add(NewsletterIpFilter::LIST_BLOCK, '0.0.0.0/0', '', null)['errors']);
        $this->assertArrayHasKey('cidr', $service->add(NewsletterIpFilter::LIST_BLOCK, '2a01::/8', '', null)['errors']);
        $this->assertArrayHasKey('list', $service->add('irgendwas', '1.2.3.4', '', null)['errors']);
        $this->assertArrayHasKey('note', $service->add(NewsletterIpFilter::LIST_BLOCK, '1.2.3.4', str_repeat('x', 256), null)['errors']);

        $ok = $service->add(NewsletterIpFilter::LIST_BLOCK, '2a01:e5c0:97b3::2/36', '<b>Bot</b>', 92);
        $this->assertSame('2a01:e5c0:9000::/36', $ok['cidr']);
        $this->assertSame('Bot', $service->get((int)$ok['id'])['note']);
        // doppelt
        $this->assertArrayHasKey('cidr', $service->add(NewsletterIpFilter::LIST_BLOCK, '2a01:e5c0:9000::/36', '', null)['errors']);
        // in der anderen Liste erlaubt
        $this->assertSame([], $service->add(NewsletterIpFilter::LIST_ALLOW, '2a01:e5c0:9000::/36', '', null)['errors']);
    }

}
