<?php
declare(strict_types=1);

namespace App\Test\TestCase\src\Services\Ses;

use App\Services\Ses\CertificateUnavailableException;
use App\Services\Ses\SnsMessageVerifier;
use Cake\TestSuite\TestCase;
use OpenSSLAsymmetricKey;

/**
 * Signaturpruefung der SNS-Nachrichten. Verwendet einen selbst erzeugten Schluessel, kein AWS-Zertifikat.
 * Jede Zertifikat-URL ist eindeutig, damit der Zertifikat-Cache keine Tests vermischt.
 */
class SnsMessageVerifierTest extends TestCase
{

    private OpenSSLAsymmetricKey $key;
    private string $pem;

    public function setUp(): void
    {
        parent::setUp();
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($key === false) {
            $this->fail('RSA-Schluessel konnte nicht erzeugt werden');
        }
        $this->key = $key;
        $csr = openssl_csr_new(['commonName' => 'sns-test.example'], $this->key, ['digest_alg' => 'sha256']);
        $cert = openssl_csr_sign($csr, null, $this->key, 1, ['digest_alg' => 'sha256']);
        $pem = '';
        openssl_x509_export($cert, $pem);
        $this->pem = $pem;
    }

    private function certUrl(): string
    {
        return 'https://sns.eu-west-1.amazonaws.com/SimpleNotificationService-' . bin2hex(random_bytes(8)) . '.pem';
    }

    private function verifier(): SnsMessageVerifier
    {
        return new SnsMessageVerifier(fn (string $url): string => $this->pem);
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function signedMessage(array $overrides = [], string $version = '2', string $type = 'Notification'): array
    {
        $message = [
            'Type' => $type,
            'MessageId' => 'a1b2c3d4-0000-4000-8000-000000000001',
            'TopicArn' => 'arn:aws:sns:eu-west-1:123456789012:ses-feedback',
            'Message' => '{"notificationType":"Bounce"}',
            'Timestamp' => gmdate('Y-m-d\TH:i:s.000\Z'),
            'SignatureVersion' => $version,
            'SigningCertURL' => $this->certUrl(),
        ];
        if ($type !== 'Notification') {
            $message['Token'] = 'token-123';
            $message['SubscribeURL'] = 'https://sns.eu-west-1.amazonaws.com/?Action=ConfirmSubscription&Token=token-123';
            unset($message['Message']);
        }
        $message = array_merge($message, $overrides);
        $stringToSign = SnsMessageVerifier::buildStringToSign($message);
        $algorithm = $version === '1' ? OPENSSL_ALGO_SHA1 : OPENSSL_ALGO_SHA256;
        openssl_sign($stringToSign, $signature, $this->key, $algorithm);
        $message['Signature'] = base64_encode((string)$signature);
        return $message;
    }

    public function testValidSignatureVersion2IsAccepted(): void
    {
        $verifier = $this->verifier();
        $this->assertTrue($verifier->verify($this->signedMessage()), $verifier->getLastError());
    }

    public function testValidSignatureVersion1IsAccepted(): void
    {
        $verifier = $this->verifier();
        $this->assertTrue($verifier->verify($this->signedMessage([], '1')), $verifier->getLastError());
    }

    public function testSubscriptionConfirmationIsSignedOverItsOwnFields(): void
    {
        $verifier = $this->verifier();
        $this->assertTrue($verifier->verify($this->signedMessage([], '2', SnsMessageVerifier::TYPE_SUBSCRIPTION_CONFIRMATION)), $verifier->getLastError());
    }

    public function testTamperedMessageIsRejected(): void
    {
        $message = $this->signedMessage();
        $message['Message'] = '{"notificationType":"Complaint"}';
        $verifier = $this->verifier();
        $this->assertFalse($verifier->verify($message));
        $this->assertEquals('Signatur ist ungueltig', $verifier->getLastError());
    }

    public function testChangedSignatureVersionIsRejected(): void
    {
        // Signatur wurde mit SHA256 gebildet, die Nachricht behauptet Version 1 (SHA1)
        $message = $this->signedMessage([], '2');
        $message['SignatureVersion'] = '1';
        $this->assertFalse($this->verifier()->verify($message));
    }

    public function testUnknownSignatureVersionIsRejected(): void
    {
        $message = $this->signedMessage();
        $message['SignatureVersion'] = '3';
        $this->assertFalse($this->verifier()->verify($message));
    }

    public function testMissingSignatureIsRejected(): void
    {
        $message = $this->signedMessage();
        unset($message['Signature']);
        $this->assertFalse($this->verifier()->verify($message));
    }

    public function testUnknownTypeIsRejected(): void
    {
        $message = $this->signedMessage();
        $message['Type'] = 'Something';
        $this->assertFalse($this->verifier()->verify($message));
    }

    public function testCertificateFromForeignHostIsNeverFetched(): void
    {
        $fetched = false;
        $verifier = new SnsMessageVerifier(function () use (&$fetched): string {
            $fetched = true;
            return $this->pem;
        });
        $message = $this->signedMessage();
        $message['SigningCertURL'] = 'https://evil.example.com/SimpleNotificationService.pem';
        $this->assertFalse($verifier->verify($message));
        $this->assertFalse($fetched);
    }

    public function testCertificateUrlMustBeHttpsOnAmazonSnsHost(): void
    {
        $this->assertTrue(SnsMessageVerifier::isAllowedCertUrl('https://sns.eu-central-1.amazonaws.com/cert.pem'));
        $this->assertFalse(SnsMessageVerifier::isAllowedCertUrl('http://sns.eu-central-1.amazonaws.com/cert.pem'));
        $this->assertFalse(SnsMessageVerifier::isAllowedCertUrl('https://sns.eu-central-1.amazonaws.com.evil.example/cert.pem'));
        $this->assertFalse(SnsMessageVerifier::isAllowedCertUrl('https://evilamazonaws.com/cert.pem'));
        $this->assertFalse(SnsMessageVerifier::isAllowedCertUrl('https://sns.eu-central-1.amazonaws.com:8443/cert.pem'));
        $this->assertFalse(SnsMessageVerifier::isAllowedCertUrl('https://user@sns.eu-central-1.amazonaws.com/cert.pem'));
    }

    public function testSubscribeUrlMustBeHttpsOnAmazonHost(): void
    {
        $this->assertTrue(SnsMessageVerifier::isAllowedSubscribeUrl('https://sns.eu-west-1.amazonaws.com/?Action=ConfirmSubscription'));
        $this->assertFalse(SnsMessageVerifier::isAllowedSubscribeUrl('https://sns.eu-west-1.amazonaws.com.evil.example/?x=1'));
        $this->assertFalse(SnsMessageVerifier::isAllowedSubscribeUrl('http://sns.eu-west-1.amazonaws.com/?x=1'));
        $this->assertFalse(SnsMessageVerifier::isAllowedSubscribeUrl('https://example.com/?x=1'));
    }

    private function assertCertificateUnavailable(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Erwartet: CertificateUnavailableException');
        } catch (CertificateUnavailableException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testFetcherErrorIsReportedAsUnavailableNotAsForgery(): void
    {
        $verifier = new SnsMessageVerifier(function (): ?string {
            throw new CertificateUnavailableException('HTTP 503 beim Zertifikatsabruf');
        });
        $this->assertCertificateUnavailable(fn () => $verifier->verify($this->signedMessage()));
    }

    public function testMissingCertificateIsUnavailable(): void
    {
        $verifier = new SnsMessageVerifier(fn (): ?string => null);
        $this->assertCertificateUnavailable(fn () => $verifier->verify($this->signedMessage()));
    }

    public function testBrokenCertificateIsUnavailable(): void
    {
        $verifier = new SnsMessageVerifier(fn (): string => 'das ist kein PEM');
        $this->assertCertificateUnavailable(fn () => $verifier->verify($this->signedMessage()));
    }

    public function testWrongSignatureStillIsAForgeryNotUnavailable(): void
    {
        $message = $this->signedMessage();
        $message['Message'] = 'verfaelscht';
        $this->assertFalse($this->verifier()->verify($message));
    }

    private function timestampAt(\DateTimeImmutable $now, int $offsetSeconds): string
    {
        return gmdate('Y-m-d\TH:i:s.000\Z', $now->getTimestamp() + $offsetSeconds);
    }

    public function testWindowConstantIsOneHour(): void
    {
        $this->assertSame(3600, SnsMessageVerifier::MAX_MESSAGE_AGE_SECONDS);
    }

    public function testCurrentMessageIsWithinWindow(): void
    {
        $now = new \DateTimeImmutable('2026-11-30T12:00:00Z');
        $this->assertTrue(SnsMessageVerifier::isWithinWindow($this->timestampAt($now, 0), $now));
    }

    public function testMessageOlderThanWindowIsRejectedBeforeCertificateIsFetched(): void
    {
        $now = new \DateTimeImmutable('2026-11-30T12:00:00Z');
        $fetched = false;
        $verifier = new SnsMessageVerifier(function () use (&$fetched): string {
            $fetched = true;
            return $this->pem;
        });
        $message = $this->signedMessage(['Timestamp' => $this->timestampAt($now, -(SnsMessageVerifier::MAX_MESSAGE_AGE_SECONDS + 1))]);

        $this->assertFalse($verifier->verify($message, $now));
        $this->assertEquals('Zeitstempel liegt ausserhalb des erlaubten Fensters', $verifier->getLastError());
        $this->assertFalse($fetched);
    }

    public function testMessageFarInTheFutureIsRejected(): void
    {
        $now = new \DateTimeImmutable('2026-11-30T12:00:00Z');
        $verifier = $this->verifier();
        $message = $this->signedMessage(['Timestamp' => $this->timestampAt($now, 2 * 3600)]);
        $this->assertFalse($verifier->verify($message, $now));
    }

    public function testWindowBoundaryIsInclusiveAndOneSecondOutsideFails(): void
    {
        $now = new \DateTimeImmutable('2026-11-30T12:00:00Z');
        $limit = SnsMessageVerifier::MAX_MESSAGE_AGE_SECONDS;
        $this->assertTrue($this->verifier()->verify($this->signedMessage(['Timestamp' => $this->timestampAt($now, -$limit)]), $now));
        $this->assertTrue($this->verifier()->verify($this->signedMessage(['Timestamp' => $this->timestampAt($now, $limit)]), $now));
        $this->assertFalse($this->verifier()->verify($this->signedMessage(['Timestamp' => $this->timestampAt($now, -$limit - 1)]), $now));
    }

    public function testUnparseableTimestampIsRejected(): void
    {
        $now = new \DateTimeImmutable('2026-11-30T12:00:00Z');
        $this->assertFalse(SnsMessageVerifier::isWithinWindow('kein-datum', $now));
        $this->assertFalse($this->verifier()->verify($this->signedMessage(['Timestamp' => 'kein-datum']), $now));
    }

    public function testUnparseableSignatureIsRejected(): void
    {
        $message = $this->signedMessage();
        $message['Signature'] = '%%%not-base64%%%';
        $this->assertFalse($this->verifier()->verify($message));
    }
}
