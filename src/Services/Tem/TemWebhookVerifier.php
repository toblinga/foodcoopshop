<?php
declare(strict_types=1);

namespace App\Services\Tem;

use Cake\Core\Configure;

/**
 * Prüft die Signatur eingehender Scaleway-TEM-Webhooks.
 *
 * ACHTUNG (offen): Das Signaturverfahren von Scaleway ist in der Doku, die abrufbar war, NICHT belegt.
 * Die Umsetzung ist deshalb ein Platzhalter nach dem üblichen Muster HMAC-SHA256 über den rohen Body,
 * Header-Name und Geheimnis (Configure "Tem.webhookSecret" aus custom_config.php, mind. 32 Zeichen).
 * Vor dem produktiven Betrieb muss das in der Scaleway-Konsole bzw. der Doku bestätigt und ggf.
 * SIGNATURE_HEADER / computeSignature() angepasst werden.
 *
 * Fail-closed: Ohne gültiges Geheimnis wird jede Nachricht abgelehnt.
 */
class TemWebhookVerifier
{

    public const SIGNATURE_HEADER = 'x-fcs-tem-signature';
    public const MIN_SECRET_LENGTH = 32;

    private ?string $lastError = null;

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    public function verify(string $rawBody, string $signatureHeader): bool
    {
        $this->lastError = null;
        $secret = (string)Configure::read('Tem.webhookSecret');
        if (strlen($secret) < self::MIN_SECRET_LENGTH) {
            $this->lastError = 'Tem.webhookSecret fehlt oder ist zu kurz';
            return false;
        }
        if ($signatureHeader === '') {
            $this->lastError = 'Signatur-Header fehlt';
            return false;
        }
        $expected = $this->computeSignature($rawBody, $secret);
        if (!hash_equals($expected, strtolower(trim($signatureHeader)))) {
            $this->lastError = 'Signatur passt nicht';
            return false;
        }
        return true;
    }

    /**
     * Berechnet die erwartete Signatur (Hex) für einen rohen Body. Öffentlich für Tests und Testnachrichten.
     */
    public function computeSignature(string $rawBody, string $secret): string
    {
        return hash_hmac('sha256', $rawBody, $secret);
    }

}
