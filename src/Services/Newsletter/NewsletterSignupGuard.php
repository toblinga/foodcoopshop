<?php
declare(strict_types=1);

namespace App\Services\Newsletter;

use App\Model\Entity\NewsletterSubscriber;
use App\Model\Table\NewsletterSubscribersTable;
use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\Log\Log;
use Cake\ORM\TableRegistry;
use Cake\Utility\Security;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Schutz der öffentlichen Newsletter-Anmeldung gegen "Subscription Bombing" (Bots tragen fremde Adressen ein,
 * damit diese Bestätigungsmails bekommen). Für Besucher:innen unsichtbar, ohne externen Dienst:
 *
 * - Zeitstempel im Formular, mit HMAC signiert: zu schnell abgeschickt, fehlend oder manipuliert => verwerfen
 * - Höchstzahl Bestätigungsmails je IP und Stunde sowie insgesamt je Tag (nur Anmeldungen über die Website)
 * - eine schon unbestätigt eingetragene Adresse wird nicht innerhalb kurzer Zeit erneut angeschrieben
 *
 * Grenzwerte: app.newsletterSignupProtection in config/app_config.php, überschreibbar in config/custom_config.php.
 * Verworfene Versuche landen knapp im Log (nur Grund, keine Adresse, keine IP).
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class NewsletterSignupGuard
{

    public const DEFAULT_MIN_SECONDS = 3;
    public const DEFAULT_MAX_SECONDS = 7200;
    public const DEFAULT_MAX_MAILS_PER_IP_PER_HOUR = 3;
    public const DEFAULT_MAX_MAILS_PER_DAY = 20;
    public const DEFAULT_RESEND_PENDING_AFTER_HOURS = 24;

    public const TIMESTAMP_OK = 'ok';
    public const TIMESTAMP_MISSING = 'timestamp_missing';
    public const TIMESTAMP_INVALID = 'timestamp_invalid';
    public const TIMESTAMP_TOO_FAST = 'too_fast';
    public const TIMESTAMP_EXPIRED = 'expired';

    public const REASON_HONEYPOT = 'honeypot';
    public const REASON_IP_LIMIT = 'ip_limit';
    public const REASON_DAILY_LIMIT = 'daily_limit';
    public const REASON_RECENTLY_MAILED = 'recently_mailed';

    /**
     * Beginn jeder Log-Zeile. Steht in FileAndEmailLog in der Ignorierliste, damit Bot-Wellen keine Fehler-Mails auslösen.
     */
    public const LOG_PREFIX = 'Newsletter-Anmeldung verworfen';

    private const HMAC_CONTEXT = 'newsletter-signup-ts|';
    private const DAILY_LIMIT_NOTICE_CACHE_KEY = 'newsletter_signup_daily_limit_notice_';

    protected NewsletterSubscribersTable $subscribersTable;

    public function __construct()
    {
        /** @var NewsletterSubscribersTable $table */
        $table = TableRegistry::getTableLocator()->get('NewsletterSubscribers');
        $this->subscribersTable = $table;
    }

    public static function getSetting(string $key, int $default): int
    {
        $value = Configure::read('app.newsletterSignupProtection.' . $key);
        if ($value === null || !is_numeric($value)) {
            return $default;
        }
        return max(0, (int)$value);
    }

    public static function getMinSeconds(): int
    {
        return self::getSetting('minSeconds', self::DEFAULT_MIN_SECONDS);
    }

    public static function getMaxSeconds(): int
    {
        return self::getSetting('maxSeconds', self::DEFAULT_MAX_SECONDS);
    }

    public static function getMaxMailsPerIpPerHour(): int
    {
        return self::getSetting('maxConfirmationMailsPerIpPerHour', self::DEFAULT_MAX_MAILS_PER_IP_PER_HOUR);
    }

    public static function getMaxMailsPerDay(): int
    {
        return self::getSetting('maxConfirmationMailsPerDay', self::DEFAULT_MAX_MAILS_PER_DAY);
    }

    public static function getResendPendingAfterHours(): int
    {
        return self::getSetting('resendPendingAfterHours', self::DEFAULT_RESEND_PENDING_AFTER_HOURS);
    }

    /**
     * Wert für das versteckte Formularfeld: "<unix-zeit>.<hmac>".
     */
    public static function createTimestampToken(?int $time = null): string
    {
        $time ??= time();
        return $time . '.' . self::sign($time);
    }

    public static function checkTimestampToken(?string $token, ?int $now = null): string
    {
        $now ??= time();
        $token = trim((string)$token);
        if ($token === '') {
            return self::TIMESTAMP_MISSING;
        }
        if (!preg_match('/^(\d{1,12})\.([a-f0-9]{64})$/', $token, $matches)) {
            return self::TIMESTAMP_INVALID;
        }
        $time = (int)$matches[1];
        if (!hash_equals(self::sign($time), $matches[2])) {
            return self::TIMESTAMP_INVALID;
        }
        $age = $now - $time;
        if ($age < self::getMinSeconds()) {
            // auch Zeitstempel aus der Zukunft
            return self::TIMESTAMP_TOO_FAST;
        }
        if ($age > self::getMaxSeconds()) {
            return self::TIMESTAMP_EXPIRED;
        }
        return self::TIMESTAMP_OK;
    }

    private static function sign(int $time): string
    {
        return hash_hmac('sha256', self::HMAC_CONTEXT . $time, Security::getSalt());
    }

    /**
     * Prüft vor dem Anlegen bzw. Anschreiben einer Website-Anmeldung die Grenzwerte.
     * Rückgabe: null = darf, sonst der Grund (REASON_*).
     */
    public function getRejectReason(string $email, ?string $ip): ?string
    {
        $now = DateTime::now();

        $existing = $this->subscribersTable->findByEmail($email);
        if ($existing !== null
            && $existing->status === NewsletterSubscriber::STATUS_PENDING
            && $existing->confirmation_sent_at !== null
            && $existing->confirmation_sent_at->greaterThan($now->subHours(self::getResendPendingAfterHours()))) {
            return self::REASON_RECENTLY_MAILED;
        }

        $ip = $ip !== null ? mb_substr($ip, 0, 45) : '';
        if ($ip !== '') {
            $perIp = $this->subscribersTable->find()->where([
                'NewsletterSubscribers.source' => NewsletterSubscriber::SOURCE_HOME,
                'NewsletterSubscribers.consent_ip' => $ip,
                'NewsletterSubscribers.confirmation_sent_at >=' => $now->subHours(1),
            ])->count();
            if ($perIp >= self::getMaxMailsPerIpPerHour()) {
                return self::REASON_IP_LIMIT;
            }
        }

        $perDay = $this->subscribersTable->find()->where([
            'NewsletterSubscribers.source' => NewsletterSubscriber::SOURCE_HOME,
            'NewsletterSubscribers.confirmation_sent_at >=' => $now->subHours(24),
        ])->count();
        if ($perDay >= self::getMaxMailsPerDay()) {
            return self::REASON_DAILY_LIMIT;
        }

        return null;
    }

    /**
     * Knappe Protokollzeile ohne personenbezogene Daten. Beim Erreichen des Tageslimits zusätzlich einmal am Tag
     * eine Warnung (die darf eine Fehler-Mail auslösen, damit jemand nachsieht).
     */
    public static function logRejected(string $reason, string $form): void
    {
        Log::info(self::LOG_PREFIX . ': ' . $reason . ' (Formular: ' . $form . ')');
        if ($reason !== self::REASON_DAILY_LIMIT) {
            return;
        }
        $key = self::DAILY_LIMIT_NOTICE_CACHE_KEY . date('Ymd');
        if (Cache::read($key) !== null) {
            return;
        }
        Cache::write($key, 1);
        Log::warning('Newsletter-Anmeldung: Tageslimit von ' . self::getMaxMailsPerDay()
            . ' Bestätigungsmails über die Website erreicht, weitere Anmeldungen werden bis morgen verworfen.');
    }

}
