<?php
declare(strict_types=1);

namespace App\Services;

use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\Log\Log;
use Cake\Mailer\TransportFactory;
use Cake\ORM\TableRegistry;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Zentrale Wahl des Mailwegs für ALLE Mails, die über die Queue gehen (AppEmailTask)
 * und für den Newsletter-Versand (NewsletterBatchTask).
 *
 * Einstellung FCS_MAIL_TRANSPORT:
 *  - own_smtp => EmailTransport "default" (eigener SMTP)
 *  - relay    => EmailTransport "relay" (externer Relay, in credentials.php / custom_config.php)
 *  - ses      => EmailTransport "ses" (Amazon SES über die SMTP-Schnittstelle, zur Laufzeit aus den FCS_SES_*-Einstellungen gebaut)
 *  - tem      => EmailTransport "tem" (Scaleway Transactional Email, SMTP, zur Laufzeit aus den FCS_TEM_*-Einstellungen gebaut)
 * Ist "relay" oder "ses" gewählt, aber nicht vollständig konfiguriert, wird "default" genommen (mit Log-Eintrag).
 *
 * Drosselung: FCS_MAIL_MAX_PER_MINUTE begrenzt alle Mails (gleitendes 60-Sekunden-Fenster), 0 = unbegrenzt.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class MailTransportService
{

    public const MODE_OWN_SMTP = 'own_smtp';
    public const MODE_RELAY = 'relay';
    public const MODE_SES = 'ses';
    public const MODE_TEM = 'tem';

    public const TRANSPORT_DEFAULT = 'default';
    public const TRANSPORT_RELAY = 'relay';
    public const TRANSPORT_SES = 'ses';
    public const TRANSPORT_TEM = 'tem';

    public const SES_TLS_TLS = 'tls';
    public const SES_TLS_SSL = 'ssl';
    public const SES_TLS_NONE = 'none';

    public const SES_DEFAULT_PORT = 587;

    // Scaleway Transactional Email: SMTP-Host laut Scaleway-Doku, STARTTLS auf 587 (bzw. 2587), implizites TLS auf 465 (bzw. 2465)
    public const TEM_DEFAULT_HOST = 'smtp.tem.scaleway.com';
    public const TEM_DEFAULT_PORT = 587;

    /**
     * Liest eine Einstellung frisch aus der Datenbank. Queue-Worker laufen bis zu 6 Minuten und hätten sonst
     * noch den Wert vom Start (Configure appDb.*). Fallback: Configure.
     */
    public static function readSetting(string $name): mixed
    {
        try {
            $row = TableRegistry::getTableLocator()->get('Configurations')->find()
                ->select(['value'])
                ->where(['name' => $name, 'active' => APP_ON])
                ->disableHydration()
                ->first();
            if (is_array($row)) {
                return $row['value'];
            }
        } catch (\Throwable $e) {
            // z. B. Tabelle noch nicht migriert
        }
        return Configure::read('appDb.' . $name);
    }

    /**
     * Schlüssel für die Verschlüsselung von Geheimnissen (z. B. SES-SMTP-Passwort).
     * Eigener Schlüssel Security.secretKey in custom_config.php (mind. 32 Zeichen).
     * Bewusst NICHT der Security.salt: der Salt fließt in Transaktions- und Kundencodes ein,
     * ein Wechsel würde deren Zuordnung (z. B. Überweisungen) brechen.
     */
    private static function getSecretKey(): string
    {
        $key = (string)Configure::read('Security.secretKey');
        if (strlen($key) < 32) {
            throw new \RuntimeException('Security.secretKey fehlt oder ist zu kurz (mind. 32 Zeichen) in custom_config.php.');
        }
        return $key;
    }

    /**
     * Verschlüsselt ein Geheimnis (z. B. SMTP-Passwort) vor dem Speichern in der Datenbank.
     * Ändert man den Schlüssel Security.secretKey, sind gespeicherte Werte nicht mehr lesbar.
     */
    public static function encryptSecret(string $plain): string
    {
        if ($plain === '') {
            return '';
        }
        return base64_encode(\Cake\Utility\Security::encrypt($plain, self::getSecretKey()));
    }

    /**
     * Entschlüsselt ein gespeichertes Geheimnis. Ist der Wert nicht verschlüsselt (Altbestand), wird er unverändert zurückgegeben.
     */
    public static function decryptSecret(string $stored): string
    {
        if ($stored === '') {
            return '';
        }
        $raw = base64_decode($stored, true);
        if ($raw === false) {
            return $stored;
        }
        try {
            $plain = \Cake\Utility\Security::decrypt($raw, self::getSecretKey());
        } catch (\Throwable $e) {
            return $stored;
        }
        return is_string($plain) ? $plain : $stored;
    }

    public static function getMode(): string
    {
        $mode = (string)self::readSetting('FCS_MAIL_TRANSPORT');
        return match ($mode) {
            self::MODE_RELAY => self::MODE_RELAY,
            self::MODE_SES => self::MODE_SES,
            self::MODE_TEM => self::MODE_TEM,
            default => self::MODE_OWN_SMTP,
        };
    }

    /**
     * Name der EmailTransport-Konfiguration, über die gerade verschickt wird.
     */
    public static function getTransportName(): string
    {
        $mode = self::getMode();
        if ($mode === self::MODE_RELAY) {
            if (TransportFactory::getConfig(self::TRANSPORT_RELAY) !== null) {
                return self::TRANSPORT_RELAY;
            }
            Log::warning('FCS_MAIL_TRANSPORT = relay, aber EmailTransport "relay" ist nicht konfiguriert. Es wird "default" verwendet.');
        }
        if ($mode === self::MODE_SES) {
            $sesConfig = self::getSesTransportConfig();
            if ($sesConfig !== null) {
                // immer neu setzen, damit geänderte Einstellungen im laufenden Queue-Worker wirksam werden
                if (TransportFactory::getConfig(self::TRANSPORT_SES) !== null) {
                    TransportFactory::drop(self::TRANSPORT_SES);
                }
                TransportFactory::setConfig(self::TRANSPORT_SES, $sesConfig);
                return self::TRANSPORT_SES;
            }
            Log::warning('FCS_MAIL_TRANSPORT = ses, aber die SES-Einstellungen sind unvollständig (FCS_SES_REGION, FCS_SES_SMTP_USERNAME, FCS_SES_SMTP_PASSWORD). Es wird "default" verwendet.');
        }
        if ($mode === self::MODE_TEM) {
            $temConfig = self::getTemTransportConfig();
            if ($temConfig !== null) {
                self::applyTransportConfig(self::TRANSPORT_TEM, $temConfig);
                return self::TRANSPORT_TEM;
            }
            Log::warning('FCS_MAIL_TRANSPORT = tem, aber die Scaleway-Einstellungen sind unvollständig (FCS_TEM_SMTP_USERNAME, FCS_TEM_SMTP_PASSWORD). Es wird "default" verwendet.');
        }
        return self::TRANSPORT_DEFAULT;
    }

    /**
     * Gemeinsame Stelle, die einen EmailTransport aus einer SMTP-Konfiguration anlegt (SES und Scaleway TEM).
     * Immer neu setzen, damit geänderte Einstellungen im laufenden Queue-Worker wirksam werden.
     *
     * @param array<string, mixed> $config
     */
    private static function applyTransportConfig(string $transportName, array $config): void
    {
        if (TransportFactory::getConfig($transportName) !== null) {
            TransportFactory::drop($transportName);
        }
        TransportFactory::setConfig($transportName, $config);
    }

    /**
     * Gemeinsamer SMTP-Aufbau für alle SMTP-basierten Mailwege (Amazon SES, Scaleway TEM).
     * $tlsMode: self::SES_TLS_TLS (STARTTLS), self::SES_TLS_SSL (implizites TLS) oder self::SES_TLS_NONE.
     *
     * @return array<string, mixed>
     */
    private static function buildSmtpTransportConfig(string $host, int $port, string $tlsMode, string $username, string $password): array
    {
        if ($tlsMode === self::SES_TLS_SSL) {
            // implizites TLS (Port 465): Verbindung sofort verschlüsselt, Cake-Socket über "tls://"-Präfix
            $host = 'tls://' . $host;
            $startTls = false;
        } else {
            // STARTTLS (Port 587) oder unverschlüsselt (nur für lokale Tests)
            $startTls = $tlsMode !== self::SES_TLS_NONE;
        }

        return [
            'className' => 'Smtp',
            'host' => $host,
            'port' => $port,
            'timeout' => 30,
            'username' => $username,
            'password' => $password,
            'client' => null,
            'tls' => $startTls,
        ];
    }

    /**
     * Baut die EmailTransport-Konfiguration für Amazon SES (SMTP-Schnittstelle) aus den FCS_SES_*-Einstellungen.
     * Gibt null zurück, wenn Region, Benutzername oder Passwort fehlen.
     *
     * @return array<string, mixed>|null
     */
    public static function getSesTransportConfig(): ?array
    {
        $region = trim((string)self::readSetting('FCS_SES_REGION'));
        $username = trim((string)self::readSetting('FCS_SES_SMTP_USERNAME'));
        $password = self::decryptSecret((string)self::readSetting('FCS_SES_SMTP_PASSWORD'));
        if ($region === '' || $username === '' || $password === '') {
            return null;
        }

        $host = trim((string)self::readSetting('FCS_SES_SMTP_HOST'));
        if ($host === '') {
            $host = 'email-smtp.' . $region . '.amazonaws.com';
        }
        $port = (int)self::readSetting('FCS_SES_SMTP_PORT');
        if ($port <= 0) {
            $port = self::SES_DEFAULT_PORT;
        }

        return self::buildSmtpTransportConfig($host, $port, (string)self::readSetting('FCS_SES_TLS'), $username, $password);
    }

    /**
     * Baut die EmailTransport-Konfiguration für Scaleway Transactional Email aus den FCS_TEM_*-Einstellungen.
     * Gibt null zurück, wenn Benutzername (Projekt-ID) oder Passwort (API-Secret-Key) fehlen.
     * Verschlüsselung: Port 465 bzw. 2465 = implizites TLS, sonst STARTTLS (Port 587 bzw. 2587).
     *
     * @return array<string, mixed>|null
     */
    public static function getTemTransportConfig(): ?array
    {
        $username = trim((string)self::readSetting('FCS_TEM_SMTP_USERNAME'));
        $password = self::decryptSecret((string)self::readSetting('FCS_TEM_SMTP_PASSWORD'));
        if ($username === '' || $password === '') {
            return null;
        }

        $host = trim((string)self::readSetting('FCS_TEM_SMTP_HOST'));
        if ($host === '') {
            $host = self::TEM_DEFAULT_HOST;
        }
        $port = (int)self::readSetting('FCS_TEM_SMTP_PORT');
        if ($port <= 0) {
            $port = self::TEM_DEFAULT_PORT;
        }
        $tlsMode = in_array($port, [465, 2465], true) ? self::SES_TLS_SSL : self::SES_TLS_TLS;

        return self::buildSmtpTransportConfig($host, $port, $tlsMode, $username, $password);
    }

    public static function getMaxPerMinute(): int
    {
        return max(0, (int)self::readSetting('FCS_MAIL_MAX_PER_MINUTE'));
    }

    /**
     * Zählt alle Mails der letzten 60 Sekunden: erledigte AppEmail-Jobs plus verschickte Newsletter-Mails.
     */
    public static function countSentInLastMinute(): int
    {
        $since = DateTime::now()->subSeconds(60);
        $queuedJobsTable = TableRegistry::getTableLocator()->get('Queue.QueuedJobs');
        $count = $queuedJobsTable->find()->where([
            'job_task' => 'AppEmail',
            'completed >=' => $since,
        ])->count();
        $recipientsTable = TableRegistry::getTableLocator()->get('NewsletterCampaignRecipients');
        $count += $recipientsTable->find()->where([
            'NewsletterCampaignRecipients.sent_at >=' => $since,
        ])->count();
        return $count;
    }

    /**
     * Wie viele Mails dürfen jetzt noch raus? null = unbegrenzt.
     */
    public static function getRemainingBudget(): ?int
    {
        $max = self::getMaxPerMinute();
        if ($max === 0) {
            return null;
        }
        return max(0, $max - self::countSentInLastMinute());
    }

    /**
     * Wartet (blockierend, im Queue-Worker) bis wieder eine Mail raus darf.
     * Gibt false zurück, wenn nach $maxWaitSeconds immer noch kein Platz frei ist (die Mail geht dann trotzdem).
     */
    public static function waitForSendSlot(int $maxWaitSeconds = 120, int $sleepSeconds = 5): bool
    {
        $waited = 0;
        while (true) {
            $budget = self::getRemainingBudget();
            if ($budget === null || $budget > 0) {
                return true;
            }
            if ($waited >= $maxWaitSeconds) {
                return false;
            }
            sleep($sleepSeconds);
            $waited += $sleepSeconds;
        }
    }

}
