<?php
declare(strict_types=1);

namespace App\Services\Newsletter;

use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use Cake\Utility\Security;
use Throwable;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * ALTCHA (https://altcha.org, MIT-Lizenz) für die öffentliche Newsletter-Anmeldung und "Abmeldelink anfordern":
 * Proof-of-Work im Browser, ohne Konto, ohne Drittanbieter, ohne Cookies. Das Widget (webroot/js/vendor/altcha)
 * wird vom Shop selbst ausgeliefert, Challenge und Prüfung passieren hier.
 *
 * Verfahren (ALTCHA-Challenge Version 1, SHA-256):
 * - salt = Zufallswert + "?expires=<unix-zeit>" (Ablauf wie die Höchstzeit des Formular-Zeitstempels)
 * - challenge = sha256(salt . zahl) mit einer Zufallszahl 0..maxnumber
 * - signature = HMAC-SHA256(challenge) mit einem Schlüssel, der aus Security::getSalt() abgeleitet ist
 *   (oder app.newsletterSignupProtection.captchaHmacKey)
 * Der Browser sucht die Zahl und schickt {algorithm, challenge, number, salt, signature} base64-kodiert mit.
 * Hier wird alles nachgerechnet; jede Lösung gilt nur einmal (fcs_newsletter_captcha_used bis zum Ablauf).
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class NewsletterCaptchaService
{

    public const ALGORITHM = 'SHA-256';
    public const DEFAULT_MAX_NUMBER = 100000;
    public const FIELD = 'altcha';
    public const USED_TABLE = 'fcs_newsletter_captcha_used';

    // Auswahl auf der Admin-Seite
    public const DIFFICULTY_OPTIONS = [
        20000 => 'leicht (20.000)',
        100000 => 'mittel (100.000, Standard)',
        300000 => 'stark (300.000)',
        1000000 => 'sehr stark (1.000.000, am Handy einige Sekunden)',
    ];

    public const RESULT_OK = 'ok';
    public const RESULT_MISSING = 'missing';
    public const RESULT_INVALID = 'invalid';
    public const RESULT_EXPIRED = 'expired';
    public const RESULT_REPLAYED = 'replayed';

    public static function isEnabled(): bool
    {
        return NewsletterProtectionSettings::getBool('captchaEnabled');
    }

    public static function getMaxNumber(): int
    {
        return NewsletterProtectionSettings::getInt('captchaMaxNumber');
    }

    private static function getHmacKey(): string
    {
        $key = (string)Configure::read('app.newsletterSignupProtection.captchaHmacKey');
        if ($key !== '') {
            return $key;
        }
        return hash_hmac('sha256', 'newsletter-altcha', Security::getSalt());
    }

    /**
     * Challenge für das Widget (als JSON im Attribut "challenge").
     *
     * @return array{algorithm: string, challenge: string, maxnumber: int, salt: string, signature: string}
     */
    public static function createChallenge(?int $maxNumber = null, ?int $expires = null, ?int $number = null): array
    {
        $maxNumber ??= self::getMaxNumber();
        $expires ??= time() + NewsletterSignupGuard::getMaxSeconds();
        $salt = bin2hex(random_bytes(12)) . '?expires=' . $expires;
        $number ??= random_int(0, $maxNumber);
        $challenge = hash('sha256', $salt . $number);
        return [
            'algorithm' => self::ALGORITHM,
            'challenge' => $challenge,
            'maxnumber' => $maxNumber,
            'salt' => $salt,
            'signature' => hash_hmac('sha256', $challenge, self::getHmacKey()),
        ];
    }

    /**
     * Löst eine Challenge wie der Browser (für Tests). Rückgabe: base64-kodierte Lösung.
     *
     * @param array{algorithm: string, challenge: string, maxnumber: int, salt: string, signature: string} $challenge
     */
    public static function solve(array $challenge): ?string
    {
        for ($n = 0; $n <= $challenge['maxnumber']; $n++) {
            if (hash('sha256', $challenge['salt'] . $n) === $challenge['challenge']) {
                return base64_encode((string)json_encode([
                    'algorithm' => $challenge['algorithm'],
                    'challenge' => $challenge['challenge'],
                    'number' => $n,
                    'salt' => $challenge['salt'],
                    'signature' => $challenge['signature'],
                    'took' => 1,
                ]));
            }
        }
        return null;
    }

    /**
     * Prüft die mitgeschickte Lösung und merkt sie sich als verbraucht.
     */
    public function verify(?string $payload, ?int $now = null): string
    {
        $now ??= time();
        $payload = trim((string)$payload);
        if ($payload === '') {
            return self::RESULT_MISSING;
        }
        if (strlen($payload) > 2000) {
            return self::RESULT_INVALID;
        }
        $json = base64_decode($payload, true);
        $data = $json !== false ? json_decode($json, true) : null;
        if (!is_array($data)) {
            return self::RESULT_INVALID;
        }
        $algorithm = $data['algorithm'] ?? null;
        $challenge = $data['challenge'] ?? null;
        $number = $data['number'] ?? null;
        $salt = $data['salt'] ?? null;
        $signature = $data['signature'] ?? null;
        if ($algorithm !== self::ALGORITHM || !is_string($challenge) || !is_string($salt) || !is_string($signature)
            || !is_int($number) || $number < 0 || !preg_match('/^[a-f0-9]{64}$/', $challenge)) {
            return self::RESULT_INVALID;
        }
        if (!hash_equals(hash_hmac('sha256', $challenge, self::getHmacKey()), $signature)) {
            return self::RESULT_INVALID;
        }
        if (!hash_equals(hash('sha256', $salt . $number), $challenge)) {
            return self::RESULT_INVALID;
        }
        $expires = self::getExpires($salt);
        if ($expires === null) {
            return self::RESULT_INVALID;
        }
        if ($expires < $now) {
            return self::RESULT_EXPIRED;
        }
        if (!$this->markUsed($challenge, $expires)) {
            return self::RESULT_REPLAYED;
        }
        return self::RESULT_OK;
    }

    private static function getExpires(string $salt): ?int
    {
        $pos = strpos($salt, '?');
        if ($pos === false) {
            return null;
        }
        parse_str(substr($salt, $pos + 1), $params);
        $expires = $params['expires'] ?? null;
        return is_string($expires) && ctype_digit($expires) ? (int)$expires : null;
    }

    /**
     * true = erstmals verwendet, false = schon einmal eingelöst.
     */
    private function markUsed(string $challenge, int $expires): bool
    {
        /** @var Connection $connection */
        $connection = TableRegistry::getTableLocator()->get('NewsletterSubscribers')->getConnection();
        try {
            // abgelaufene Einträge nebenbei aufräumen (Index auf expires)
            $connection->execute('DELETE FROM ' . self::USED_TABLE . ' WHERE expires < ?', [DateTime::now()->format('Y-m-d H:i:s')]);
            $statement = $connection->execute(
                'INSERT IGNORE INTO ' . self::USED_TABLE . ' (challenge, expires) VALUES (?, ?)',
                [$challenge, date('Y-m-d H:i:s', $expires)],
            );
            return $statement->rowCount() === 1;
        } catch (Throwable $e) {
            // Tabelle fehlt (Migration noch nicht gelaufen): Lösung trotzdem gelten lassen
            return true;
        }
    }

}
