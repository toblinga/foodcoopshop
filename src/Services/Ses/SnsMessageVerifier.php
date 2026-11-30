<?php
declare(strict_types=1);

namespace App\Services\Ses;

use Cake\Http\Client;

/**
 * Prueft die Signatur von Amazon-SNS-Nachrichten (Signature Version 1 = SHA1withRSA, 2 = SHA256withRSA).
 * Nur Nachrichten mit gueltiger Signatur gelten als echt. Alles andere wird vom Aufrufer mit 403 abgelehnt.
 *
 * Doku: https://docs.aws.amazon.com/sns/latest/dg/sns-verify-signature-of-message.html
 */
class SnsMessageVerifier
{

    public const TYPE_NOTIFICATION = 'Notification';
    public const TYPE_SUBSCRIPTION_CONFIRMATION = 'SubscriptionConfirmation';
    public const TYPE_UNSUBSCRIPTION_CONFIRMATION = 'UnsubscribeConfirmation';

    // Zeitfenster gegen Wiederholungen: eine signierte Nachricht, die aelter ist oder mehr als so viele
    // Sekunden in der Zukunft liegt, wird abgelehnt (auch wenn die Signatur stimmt).
    public const MAX_MESSAGE_AGE_SECONDS = 3600;

    /** @var callable(string): ?string */
    private $certFetcher;

    private string $lastError = '';

    /** @var array<string, string> Zertifikate je URL (pro Prozess) */
    private static array $certCache = [];

    /**
     * @param callable(string): ?string|null $certFetcher Liefert das PEM-Zertifikat zu einer URL (Tests koennen es ersetzen)
     */
    public function __construct(?callable $certFetcher = null)
    {
        $this->certFetcher = $certFetcher ?? [self::class, 'fetchCertificate'];
    }

    public function getLastError(): string
    {
        return $this->lastError;
    }

    /**
     * Prueft, ob der Zeitstempel einer Nachricht im erlaubten Fenster um $now liegt.
     */
    public static function isWithinWindow(string $timestamp, \DateTimeImmutable $now): bool
    {
        try {
            $sent = new \DateTimeImmutable($timestamp);
        } catch (\Exception) {
            return false;
        }
        return abs($now->getTimestamp() - $sent->getTimestamp()) <= self::MAX_MESSAGE_AGE_SECONDS;
    }

    /**
     * @param array<string, mixed> $message dekodierter SNS-Body
     * @param \DateTimeImmutable|null $now Bezugszeit (Tests); ohne Angabe die aktuelle Zeit
     */
    public function verify(array $message, ?\DateTimeImmutable $now = null): bool
    {
        $this->lastError = '';

        $type = (string)($message['Type'] ?? '');
        if (!in_array($type, [self::TYPE_NOTIFICATION, self::TYPE_SUBSCRIPTION_CONFIRMATION, self::TYPE_UNSUBSCRIPTION_CONFIRMATION], true)) {
            return $this->fail('Unbekannter Nachrichtentyp');
        }
        $required = ['MessageId', 'TopicArn', 'Timestamp', 'Signature', 'SignatureVersion', 'SigningCertURL'];
        foreach ($required as $field) {
            if (!isset($message[$field]) || !is_string($message[$field]) || $message[$field] === '') {
                return $this->fail('Feld fehlt: ' . $field);
            }
        }
        if (!preg_match('/^arn:aws(-[a-z]+)*:sns:[a-z0-9-]+:\d{12}:.+$/', (string)$message['TopicArn'])) {
            return $this->fail('TopicArn hat ein ungueltiges Format');
        }
        // vor dem Laden des Zertifikats pruefen, damit alte Wiederholungen keinen Abruf ausloesen
        if (!self::isWithinWindow((string)$message['Timestamp'], $now ?? new \DateTimeImmutable())) {
            return $this->fail('Zeitstempel liegt ausserhalb des erlaubten Fensters');
        }

        $algorithm = match ((string)$message['SignatureVersion']) {
            '1' => OPENSSL_ALGO_SHA1,
            '2' => OPENSSL_ALGO_SHA256,
            default => null,
        };
        if ($algorithm === null) {
            return $this->fail('Unbekannte SignatureVersion');
        }

        $certUrl = (string)$message['SigningCertURL'];
        if (!self::isAllowedCertUrl($certUrl)) {
            return $this->fail('SigningCertURL ist nicht erlaubt');
        }

        $stringToSign = self::buildStringToSign($message);
        $signature = base64_decode((string)$message['Signature'], true);
        if ($signature === false || $signature === '') {
            return $this->fail('Signatur ist kein gueltiges Base64');
        }

        // wirft CertificateUnavailableException, wenn das Zertifikat nicht geladen werden kann
        $pem = $this->loadCertificate($certUrl);
        $publicKey = openssl_pkey_get_public($pem);
        if ($publicKey === false) {
            return $this->fail('Zertifikat enthaelt keinen gueltigen Schluessel');
        }

        $result = openssl_verify($stringToSign, $signature, $publicKey, $algorithm);
        if ($result !== 1) {
            return $this->fail('Signatur ist ungueltig');
        }
        return true;
    }

    /**
     * Baut den String, ueber den die Signatur gebildet wird (Feldname und Wert, je mit Zeilenumbruch).
     *
     * @param array<string, mixed> $message
     */
    public static function buildStringToSign(array $message): string
    {
        $type = (string)($message['Type'] ?? '');
        if ($type === self::TYPE_NOTIFICATION) {
            $fields = ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type'];
        } else {
            $fields = ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'];
        }
        $result = '';
        foreach ($fields as $field) {
            // Subject ist optional: fehlt es, wird es nicht aufgenommen
            if (!array_key_exists($field, $message)) {
                continue;
            }
            $result .= $field . "\n" . (string)$message[$field] . "\n";
        }
        return $result;
    }

    /**
     * Zertifikat nur von https und einem SNS-Endpunkt bei Amazon (sns.<region>.amazonaws.com).
     */
    public static function isAllowedCertUrl(string $url): bool
    {
        $parts = parse_url($url);
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || isset($parts['port']) || isset($parts['user'])) {
            return false;
        }
        return (bool)preg_match('/^sns\.[a-z0-9-]+\.amazonaws\.com(\.cn)?$/', strtolower((string)($parts['host'] ?? '')));
    }

    /**
     * Bestaetigungslink (SubscribeURL) nur ueber https auf einen amazonaws.com-Host.
     */
    public static function isAllowedSubscribeUrl(string $url): bool
    {
        $parts = parse_url($url);
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || isset($parts['port']) || isset($parts['user'])) {
            return false;
        }
        $host = strtolower((string)($parts['host'] ?? ''));
        return (bool)preg_match('/^([a-z0-9-]+\.)+amazonaws\.com(\.cn)?$/', $host);
    }

    /**
     * @throws CertificateUnavailableException wenn kein brauchbares Zertifikat geladen werden kann
     */
    private function loadCertificate(string $url): string
    {
        if (isset(self::$certCache[$url])) {
            return self::$certCache[$url];
        }
        $pem = ($this->certFetcher)($url);
        // @: openssl meldet ungueltiges PEM als Warnung; der Rueckgabewert wird ausgewertet
        if ($pem === null || $pem === '' || @openssl_x509_read($pem) === false) {
            throw new CertificateUnavailableException('Zertifikat nicht ladbar: ' . $url);
        }
        self::$certCache[$url] = $pem;
        return $pem;
    }

    private function fail(string $reason): bool
    {
        $this->lastError = $reason;
        return false;
    }

    /**
     * Standard-Abruf des Zertifikats, nur nach Pruefung der URL (siehe isAllowedCertUrl).
     *
     * @throws CertificateUnavailableException bei Netzfehler oder HTTP-Status ungleich 200
     */
    public static function fetchCertificate(string $url): ?string
    {
        if (!self::isAllowedCertUrl($url)) {
            return null;
        }
        try {
            $response = (new Client(['timeout' => 5, 'redirect' => false]))->get($url);
        } catch (\Throwable $e) {
            throw new CertificateUnavailableException('Abruf fehlgeschlagen: ' . $e->getMessage(), 0, $e);
        }
        if (!$response->isOk()) {
            throw new CertificateUnavailableException('HTTP ' . $response->getStatusCode() . ' beim Zertifikatsabruf');
        }
        return (string)$response->getStringBody();
    }

}
