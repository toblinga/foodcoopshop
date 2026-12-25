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
 * - Abmeldelink anfordern (/newsletter/abmelden): Höchstzahl verschickter Abmeldelinks je IP und Stunde
 * - vorab: IP-Sperrliste, Länderfilter (nur DACH) und ALTCHA, siehe NewsletterIpFilter und NewsletterCaptchaService
 *
 * Alles still: Abgewiesene bekommen dieselbe Antwort wie bei Erfolg, damit Bots nicht merken, dass sie gebremst werden.
 *
 * Grenzwerte: app.newsletterSignupProtection in config/app_config.php, überschreibbar in config/custom_config.php
 * und (Mails je IP/Stunde, Mails je Tag, Mindest- und Höchstzeit) auf der Admin-Seite "Anmeldeschutz".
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
    public const DEFAULT_MAX_MAILS_PER_IP_PER_HOUR = 1;
    public const DEFAULT_MAX_MAILS_PER_DAY = 20;
    public const DEFAULT_RESEND_PENDING_AFTER_HOURS = 24;
    public const DEFAULT_MAX_UNSUBSCRIBE_LINK_MAILS_PER_IP_PER_HOUR = 3;

    public const TIMESTAMP_OK = 'ok';
    public const TIMESTAMP_MISSING = 'timestamp_missing';
    public const TIMESTAMP_INVALID = 'timestamp_invalid';
    public const TIMESTAMP_TOO_FAST = 'too_fast';
    public const TIMESTAMP_EXPIRED = 'expired';

    public const REASON_HONEYPOT = 'honeypot';
    public const REASON_IP_LIMIT = 'ip_limit';
    public const REASON_DAILY_LIMIT = 'daily_limit';
    public const REASON_RECENTLY_MAILED = 'recently_mailed';
    public const REASON_UNSUBSCRIBE_LINK_IP_LIMIT = 'unsubscribe_link_ip_limit';
    public const REASON_IP_BLOCKED = 'ip_blocked';
    public const REASON_COUNTRY_NOT_ALLOWED = 'country_not_allowed';
    public const REASON_CAPTCHA_FAILED = 'captcha_failed';
    public const REASON_UNDELIVERABLE = 'undeliverable';

    /**
     * Beginn jeder Log-Zeile. Steht in FileAndEmailLog in der Ignorierliste, damit Bot-Wellen keine Fehler-Mails auslösen.
     */
    public const LOG_PREFIX = 'Newsletter-Anmeldung verworfen';

    private const HMAC_CONTEXT = 'newsletter-signup-ts|';
    private const DAILY_LIMIT_NOTICE_CACHE_KEY = 'newsletter_signup_daily_limit_notice_';
    private const UNSUBSCRIBE_LINK_IP_CACHE_KEY = 'newsletter_unsubscribe_link_ip_';
    private const UNSUBSCRIBE_LINK_IP_WINDOW_SECONDS = 3600;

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

    // Die folgenden vier Werte sind auf der Admin-Seite "Anmeldeschutz" einstellbar (Wert aus der Datenbank
    // überschreibt app.newsletterSignupProtection), siehe NewsletterProtectionSettings.
    public static function getMinSeconds(): int
    {
        return NewsletterProtectionSettings::getInt('minSeconds');
    }

    public static function getMaxSeconds(): int
    {
        return NewsletterProtectionSettings::getInt('maxSeconds');
    }

    public static function getMaxMailsPerIpPerHour(): int
    {
        return NewsletterProtectionSettings::getInt('maxConfirmationMailsPerIpPerHour');
    }

    public static function getMaxMailsPerDay(): int
    {
        return NewsletterProtectionSettings::getInt('maxConfirmationMailsPerDay');
    }

    public static function getResendPendingAfterHours(): int
    {
        return self::getSetting('resendPendingAfterHours', self::DEFAULT_RESEND_PENDING_AFTER_HOURS);
    }

    public static function getMaxUnsubscribeLinkMailsPerIpPerHour(): int
    {
        return self::getSetting('maxUnsubscribeLinkMailsPerIpPerHour', self::DEFAULT_MAX_UNSUBSCRIBE_LINK_MAILS_PER_IP_PER_HOUR);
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

    /**
     * Abmeldelink anfordern: hat diese IP in der laufenden Stunde schon die Höchstzahl an Abmeldelinks verschickt?
     * Zählt im Cache (für diese Anfragen wird keine IP gespeichert). Ist der Cache aus (Debug-Modus), greift die
     * Grenze nicht; je Adresse geht ohnehin höchstens alle 10 Minuten ein Link raus.
     */
    public static function isUnsubscribeLinkIpLimitReached(?string $ip): bool
    {
        $entry = self::readUnsubscribeLinkIpEntry($ip);
        return $entry !== null && $entry['count'] >= self::getMaxUnsubscribeLinkMailsPerIpPerHour();
    }

    /**
     * Einen verschickten Abmeldelink für diese IP zählen.
     */
    public static function countUnsubscribeLinkMail(?string $ip): void
    {
        $ip = (string)$ip;
        if ($ip === '') {
            return;
        }
        $entry = self::readUnsubscribeLinkIpEntry($ip) ?? ['start' => time(), 'count' => 0];
        $entry['count']++;
        Cache::write(self::UNSUBSCRIBE_LINK_IP_CACHE_KEY . md5($ip), $entry);
    }

    /**
     * @return array{start: int, count: int}|null
     */
    private static function readUnsubscribeLinkIpEntry(?string $ip): ?array
    {
        $ip = (string)$ip;
        if ($ip === '') {
            return null;
        }
        $entry = Cache::read(self::UNSUBSCRIBE_LINK_IP_CACHE_KEY . md5($ip));
        if (!is_array($entry) || (int)($entry['start'] ?? 0) < time() - self::UNSUBSCRIBE_LINK_IP_WINDOW_SECONDS) {
            return null;
        }
        return ['start' => (int)$entry['start'], 'count' => (int)($entry['count'] ?? 0)];
    }

}
