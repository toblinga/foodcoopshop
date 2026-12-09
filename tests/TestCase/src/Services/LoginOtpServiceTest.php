<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services;

use App\Model\Entity\Customer;
use App\Services\LoginOtpService;
use Cake\Core\Configure;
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
class LoginOtpServiceTest extends TestCase
{

    private ?string $originalEnabled = null;
    private ?string $originalValidity = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalEnabled = Configure::read('appDb.FCS_OTP_LOGIN_ENABLED');
        $this->originalValidity = Configure::read('appDb.FCS_OTP_VALIDITY_MINUTES');
    }

    protected function tearDown(): void
    {
        Configure::write('appDb.FCS_OTP_LOGIN_ENABLED', $this->originalEnabled);
        Configure::write('appDb.FCS_OTP_VALIDITY_MINUTES', $this->originalValidity);
        parent::tearDown();
    }

    public function testGenerateCodeHasSixDigits(): void
    {
        $service = new LoginOtpService();
        for ($i = 0; $i < 50; $i++) {
            $this->assertMatchesRegularExpression('/^\d{6}$/', $service->generateCode());
        }
    }

    public function testHashCodeIsDeterministicAndNotPlaintext(): void
    {
        $service = new LoginOtpService();
        $hash = $service->hashCode('123456');

        $this->assertSame(64, strlen($hash));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $hash);
        $this->assertNotSame('123456', $hash);
        $this->assertSame($hash, $service->hashCode('123456'));
        $this->assertNotSame($hash, $service->hashCode('123457'));
    }

    public function testIsEligibleOnlyForCustomerAccounts(): void
    {
        $member = new Customer(['id_default_group' => Customer::GROUP_MEMBER]);
        $selfService = new Customer(['id_default_group' => Customer::GROUP_SELF_SERVICE_CUSTOMER]);
        $admin = new Customer(['id_default_group' => Customer::GROUP_ADMIN]);
        $superadmin = new Customer(['id_default_group' => Customer::GROUP_SUPERADMIN]);

        $this->assertTrue(LoginOtpService::isEligible($member));
        $this->assertTrue(LoginOtpService::isEligible($selfService));
        $this->assertFalse(LoginOtpService::isEligible($admin));
        $this->assertFalse(LoginOtpService::isEligible($superadmin));
    }

    public function testIsEnabledDefaultsToTrueAndCanBeSwitchedOff(): void
    {
        Configure::write('appDb.FCS_OTP_LOGIN_ENABLED', null);
        $this->assertTrue(LoginOtpService::isEnabled());

        Configure::write('appDb.FCS_OTP_LOGIN_ENABLED', '1');
        $this->assertTrue(LoginOtpService::isEnabled());

        Configure::write('appDb.FCS_OTP_LOGIN_ENABLED', '0');
        $this->assertFalse(LoginOtpService::isEnabled());
    }

    public function testGetValidityMinutesFallsBackToDefault(): void
    {
        Configure::write('appDb.FCS_OTP_VALIDITY_MINUTES', null);
        $this->assertSame(LoginOtpService::DEFAULT_VALIDITY_MINUTES, LoginOtpService::getValidityMinutes());

        Configure::write('appDb.FCS_OTP_VALIDITY_MINUTES', '0');
        $this->assertEquals(LoginOtpService::DEFAULT_VALIDITY_MINUTES, LoginOtpService::getValidityMinutes());

        Configure::write('appDb.FCS_OTP_VALIDITY_MINUTES', '5');
        $this->assertSame(5, LoginOtpService::getValidityMinutes());
    }
}
