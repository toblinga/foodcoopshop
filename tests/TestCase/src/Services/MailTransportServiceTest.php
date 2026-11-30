<?php
declare(strict_types=1);

use App\Services\MailTransportService;
use App\Test\TestCase\AppCakeTestCase;
use Cake\Mailer\TransportFactory;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Mailweg-Auswahl (own_smtp / relay / ses) und Rückfall auf "default" bei unvollständiger Konfiguration.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class MailTransportServiceTest extends AppCakeTestCase
{

    private function configureCompleteSes(): void
    {
        $this->changeConfiguration('FCS_MAIL_TRANSPORT', MailTransportService::MODE_SES);
        $this->changeConfiguration('FCS_SES_REGION', 'eu-central-1');
        $this->changeConfiguration('FCS_SES_SMTP_USERNAME', 'example-smtp-user');
        $this->changeConfiguration('FCS_SES_SMTP_PASSWORD', 'example-smtp-secret');
    }

    public function testSesModeWithCompleteSettingsUsesSesTransport(): void
    {
        $this->configureCompleteSes();
        try {
            $this->assertEquals('ses', MailTransportService::getTransportName());
            $config = TransportFactory::getConfig('ses');
            $this->assertNotNull($config);
            $this->assertEquals('Smtp', $config['className']);
            $this->assertEquals('email-smtp.eu-central-1.amazonaws.com', $config['host']);
            $this->assertEquals(587, $config['port']);
            $this->assertEquals('example-smtp-user', $config['username']);
            $this->assertEquals('example-smtp-secret', $config['password']);
            $this->assertTrue($config['tls']);
        } finally {
            TransportFactory::drop('ses');
        }
    }

    public function testSesHostOverrideAndImplicitTls(): void
    {
        $this->configureCompleteSes();
        $this->changeConfiguration('FCS_SES_SMTP_HOST', 'smtp.example.test');
        $this->changeConfiguration('FCS_SES_SMTP_PORT', '465');
        $this->changeConfiguration('FCS_SES_TLS', 'ssl');
        try {
            $this->assertEquals('ses', MailTransportService::getTransportName());
            $config = TransportFactory::getConfig('ses');
            $this->assertEquals('tls://smtp.example.test', $config['host']);
            $this->assertEquals(465, $config['port']);
            $this->assertFalse($config['tls']);
        } finally {
            TransportFactory::drop('ses');
        }
    }

    public function testSesModeFallsBackToDefaultWhenSettingsIncomplete(): void
    {
        $this->changeConfiguration('FCS_MAIL_TRANSPORT', MailTransportService::MODE_SES);
        $this->changeConfiguration('FCS_SES_REGION', 'eu-central-1');
        $this->changeConfiguration('FCS_SES_SMTP_USERNAME', '');
        $this->changeConfiguration('FCS_SES_SMTP_PASSWORD', 'example-smtp-secret');
        try {
            // Benutzername fehlt => Rückfall auf default, kein "ses"-Transport
            $this->assertEquals('default', MailTransportService::getTransportName());
            $this->assertNull(TransportFactory::getConfig('ses'));

            // Region fehlt => ebenfalls default
            $this->changeConfiguration('FCS_SES_SMTP_USERNAME', 'example-smtp-user');
            $this->changeConfiguration('FCS_SES_REGION', '');
            $this->assertEquals('default', MailTransportService::getTransportName());
            $this->assertNull(TransportFactory::getConfig('ses'));
        } finally {
            TransportFactory::drop('ses');
        }
    }

    private function configureCompleteTem(): void
    {
        $this->changeConfiguration('FCS_MAIL_TRANSPORT', MailTransportService::MODE_TEM);
        $this->changeConfiguration('FCS_TEM_SMTP_USERNAME', 'example-project-id');
        $this->changeConfiguration('FCS_TEM_SMTP_PASSWORD', MailTransportService::encryptSecret('example-tem-secret'));
    }

    public function testTemModeWithCompleteSettingsUsesTemTransport(): void
    {
        $this->configureCompleteTem();
        try {
            $this->assertEquals('tem', MailTransportService::getTransportName());
            $config = TransportFactory::getConfig('tem');
            $this->assertEquals('smtp.tem.scaleway.com', $config['host']);
            $this->assertEquals(587, $config['port']);
            $this->assertEquals('example-project-id', $config['username']);
            $this->assertEquals('example-tem-secret', $config['password']);
            $this->assertTrue($config['tls']);
        } finally {
            TransportFactory::drop('tem');
        }
    }

    public function testTemImplicitTlsOnPort465(): void
    {
        $this->configureCompleteTem();
        $this->changeConfiguration('FCS_TEM_SMTP_PORT', '465');
        try {
            $this->assertEquals('tem', MailTransportService::getTransportName());
            $config = TransportFactory::getConfig('tem');
            $this->assertEquals('tls://smtp.tem.scaleway.com', $config['host']);
            $this->assertFalse($config['tls']);
        } finally {
            TransportFactory::drop('tem');
        }
    }

    public function testTemModeFallsBackToDefaultWhenCredentialsMissing(): void
    {
        $this->changeConfiguration('FCS_MAIL_TRANSPORT', MailTransportService::MODE_TEM);
        $this->changeConfiguration('FCS_TEM_SMTP_USERNAME', '');
        $this->changeConfiguration('FCS_TEM_SMTP_PASSWORD', MailTransportService::encryptSecret('example-tem-secret'));
        try {
            $this->assertEquals('default', MailTransportService::getTransportName());
            $this->assertNull(TransportFactory::getConfig('tem'));
        } finally {
            TransportFactory::drop('tem');
        }
    }

    public function testTemPasswordIsStoredEncryptedAndDecrypted(): void
    {
        $stored = MailTransportService::encryptSecret('example-tem-secret');
        $this->assertNotEquals('example-tem-secret', $stored);
        $this->assertEquals('example-tem-secret', MailTransportService::decryptSecret($stored));
    }

    public function testOwnSmtpIsDefaultTransport(): void
    {
        $this->changeConfiguration('FCS_MAIL_TRANSPORT', MailTransportService::MODE_OWN_SMTP);
        $this->assertEquals('default', MailTransportService::getTransportName());
    }

}
