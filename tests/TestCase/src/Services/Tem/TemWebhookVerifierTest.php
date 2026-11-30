<?php
declare(strict_types=1);

namespace App\Test\TestCase\src\Services\Tem;

use App\Services\Tem\TemWebhookVerifier;
use Cake\Core\Configure;
use PHPUnit\Framework\TestCase;

/**
 * Signaturprüfung der TEM-Webhooks mit einem lokalen Testschlüssel (kein echtes Geheimnis).
 */
class TemWebhookVerifierTest extends TestCase
{

    private const TEST_SECRET = 'test-secret-only-for-phpunit-0123456789';

    private string $originalSecret;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalSecret = (string)Configure::read('Tem.webhookSecret');
        Configure::write('Tem.webhookSecret', self::TEST_SECRET);
    }

    protected function tearDown(): void
    {
        Configure::write('Tem.webhookSecret', $this->originalSecret);
        parent::tearDown();
    }

    public function testValidSignatureIsAccepted(): void
    {
        $body = '{"type":"email_dropped","email_to":"x@example.test"}';
        $verifier = new TemWebhookVerifier();
        $signature = $verifier->computeSignature($body, self::TEST_SECRET);
        $this->assertTrue($verifier->verify($body, $signature));
        $this->assertNull($verifier->getLastError());
    }

    public function testTamperedBodyIsRejected(): void
    {
        $verifier = new TemWebhookVerifier();
        $signature = $verifier->computeSignature('{"email_to":"a@example.test"}', self::TEST_SECRET);
        $this->assertFalse($verifier->verify('{"email_to":"b@example.test"}', $signature));
    }

    public function testWrongSecretIsRejected(): void
    {
        $verifier = new TemWebhookVerifier();
        $signature = $verifier->computeSignature('{}', 'another-secret-value-that-is-long-enough-0');
        $this->assertFalse($verifier->verify('{}', $signature));
    }

    public function testMissingSignatureIsRejected(): void
    {
        $verifier = new TemWebhookVerifier();
        $this->assertFalse($verifier->verify('{}', ''));
        $this->assertNotNull($verifier->getLastError());
    }

    public function testFailsClosedWithoutSecret(): void
    {
        Configure::write('Tem.webhookSecret', 'zu-kurz');
        $verifier = new TemWebhookVerifier();
        $signature = $verifier->computeSignature('{}', 'zu-kurz');
        $this->assertFalse($verifier->verify('{}', $signature));
    }

}
