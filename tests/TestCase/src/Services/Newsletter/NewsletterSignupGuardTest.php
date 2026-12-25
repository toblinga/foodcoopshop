<?php
declare(strict_types=1);

namespace App\Test\TestCase\src\Services\Newsletter;

use App\Services\Newsletter\NewsletterSignupGuard;
use Cake\Core\Configure;
use PHPUnit\Framework\TestCase;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Signierter Zeitstempel der Newsletter-Anmeldung und Grenzwerte aus der Konfiguration.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class NewsletterSignupGuardTest extends TestCase
{

    /**
     * @var array<string, mixed>|null
     */
    private ?array $savedConfig = null;

    public function setUp(): void
    {
        parent::setUp();
        $this->savedConfig = Configure::read('app.newsletterSignupProtection');
    }

    public function tearDown(): void
    {
        Configure::write('app.newsletterSignupProtection', $this->savedConfig);
        parent::tearDown();
    }

    public function testTimestampTokenStates(): void
    {
        $now = 1_800_000_000;
        $token = NewsletterSignupGuard::createTimestampToken($now - 10);
        $this->assertMatchesRegularExpression('/^\d+\.[a-f0-9]{64}$/', $token);
        $this->assertSame(NewsletterSignupGuard::TIMESTAMP_OK, NewsletterSignupGuard::checkTimestampToken($token, $now));

        $this->assertSame(NewsletterSignupGuard::TIMESTAMP_MISSING, NewsletterSignupGuard::checkTimestampToken(null, $now));
        $this->assertSame(NewsletterSignupGuard::TIMESTAMP_MISSING, NewsletterSignupGuard::checkTimestampToken('  ', $now));
        $this->assertSame(NewsletterSignupGuard::TIMESTAMP_INVALID, NewsletterSignupGuard::checkTimestampToken('abc', $now));
        $this->assertSame(NewsletterSignupGuard::TIMESTAMP_INVALID, NewsletterSignupGuard::checkTimestampToken((string)($now - 10), $now));

        // Zeit verändert, Signatur passt nicht mehr
        [, $hmac] = explode('.', $token);
        $this->assertSame(NewsletterSignupGuard::TIMESTAMP_INVALID, NewsletterSignupGuard::checkTimestampToken(($now - 3600) . '.' . $hmac, $now));
        // Signatur verändert
        $this->assertSame(NewsletterSignupGuard::TIMESTAMP_INVALID, NewsletterSignupGuard::checkTimestampToken(($now - 10) . '.' . str_repeat('0', 64), $now));

        // Grenzen: 3 s und 2 h
        $this->assertSame(NewsletterSignupGuard::TIMESTAMP_TOO_FAST, NewsletterSignupGuard::checkTimestampToken(NewsletterSignupGuard::createTimestampToken($now - 2), $now));
        $this->assertSame(NewsletterSignupGuard::TIMESTAMP_OK, NewsletterSignupGuard::checkTimestampToken(NewsletterSignupGuard::createTimestampToken($now - 3), $now));
        $this->assertSame(NewsletterSignupGuard::TIMESTAMP_TOO_FAST, NewsletterSignupGuard::checkTimestampToken(NewsletterSignupGuard::createTimestampToken($now + 60), $now));
        $this->assertSame(NewsletterSignupGuard::TIMESTAMP_OK, NewsletterSignupGuard::checkTimestampToken(NewsletterSignupGuard::createTimestampToken($now - 7200), $now));
        $this->assertSame(NewsletterSignupGuard::TIMESTAMP_EXPIRED, NewsletterSignupGuard::checkTimestampToken(NewsletterSignupGuard::createTimestampToken($now - 7201), $now));
    }

    public function testSettingsHaveDefaultsAndCanBeOverridden(): void
    {
        Configure::delete('app.newsletterSignupProtection');
        $this->assertSame(3, NewsletterSignupGuard::getMinSeconds());
        $this->assertSame(7200, NewsletterSignupGuard::getMaxSeconds());
        $this->assertSame(1, NewsletterSignupGuard::getMaxMailsPerIpPerHour());
        $this->assertSame(20, NewsletterSignupGuard::getMaxMailsPerDay());
        $this->assertSame(24, NewsletterSignupGuard::getResendPendingAfterHours());
        $this->assertSame(3, NewsletterSignupGuard::getMaxUnsubscribeLinkMailsPerIpPerHour());

        Configure::write('app.newsletterSignupProtection', [
            'minSeconds' => 5,
            'maxConfirmationMailsPerDay' => '50',
            'maxConfirmationMailsPerIpPerHour' => 'kein Wert',
            'maxUnsubscribeLinkMailsPerIpPerHour' => 1,
        ]);
        $this->assertSame(5, NewsletterSignupGuard::getMinSeconds());
        $this->assertSame(50, NewsletterSignupGuard::getMaxMailsPerDay());
        $this->assertSame(1, NewsletterSignupGuard::getMaxMailsPerIpPerHour());
        $this->assertSame(1, NewsletterSignupGuard::getMaxUnsubscribeLinkMailsPerIpPerHour());

        $now = 1_800_000_000;
        $this->assertSame(NewsletterSignupGuard::TIMESTAMP_TOO_FAST, NewsletterSignupGuard::checkTimestampToken(NewsletterSignupGuard::createTimestampToken($now - 4), $now));
    }

    public function testAdminSettingsOverrideConfig(): void
    {
        Configure::write('app.newsletterSignupProtection.maxConfirmationMailsPerDay', 50);
        \App\Services\Newsletter\NewsletterProtectionSettings::set('maxConfirmationMailsPerDay', '7');
        \App\Services\Newsletter\NewsletterProtectionSettings::set('minSeconds', '9999');
        $this->assertSame(7, NewsletterSignupGuard::getMaxMailsPerDay());
        // außerhalb der Grenzen => auf das Maximum begrenzt
        $this->assertSame(600, NewsletterSignupGuard::getMinSeconds());
        \App\Services\Newsletter\NewsletterProtectionSettings::remove('maxConfirmationMailsPerDay');
        $this->assertSame(50, NewsletterSignupGuard::getMaxMailsPerDay());
    }

}
