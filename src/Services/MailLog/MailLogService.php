<?php
declare(strict_types=1);

namespace App\Services\MailLog;

use App\Mailer\MailLogTransportRegistry;
use App\Model\Entity\MailLog;
use App\Model\Entity\MailLogEvent;
use App\Model\Table\MailLogsTable;
use Cake\Event\EventInterface;
use Cake\I18n\DateTime;
use Cake\Log\Log;
use Cake\Mailer\Message;
use Cake\Mailer\TransportFactory;
use Cake\ORM\TableRegistry;
use Throwable;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Mail-Protokoll: zeichnet jede Mail auf, die die FCS verschickt.
 *
 * Erfassung:
 * - Versand: jeder Transport der TransportFactory ist in MailLogTransport gehüllt (MailLogTransportRegistry,
 *   config/bootstrap.php). Das erfasst Queue-Mails (AppEmailTask), Newsletter (direkt über den Transport)
 *   und direkte Mails (z. B. Datenbank-Backup, Fehlermails).
 * - Queue: beim Einreihen eines AppEmail-Jobs (Event "Queue.Job.created", registriert in
 *   Application::registerGlobalListeners()) entsteht ein Eintrag mit Status
 *   "queued". AppEmailTask meldet jeden Versuch; der Transport meldet den Erfolg, AppEmailTask den Fehler.
 *
 * Grundregel: Fehler beim Protokollieren werden abgefangen (Log::warning) und verhindern den Versand nie.
 *
 * Datenschutz: Passwörter und Einmal-Codes (Passwort-Reset, E-Mail-Bestätigung, Newsletter-Token)
 * werden vor dem Speichern ausgeblendet, siehe mask().
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class MailLogService
{

    public const JOB_TASK = 'AppEmail';

    public const MASK = '[***]';

    private const PURGE_INTERVAL_SECONDS = 600;
    private const MAX_ERROR_LENGTH = 5000;

    // Eintrag, zu dem der laufende Queue-Job gehört (wird vom Transport bei Erfolg aktualisiert)
    private static ?int $activeLogId = null;

    // Mailtyp für die nächste direkt (nicht über die Queue) verschickte Mail
    private static ?string $nextMailType = null;

    /**
     * Werte, die in der nächsten eingereihten Mail ausgeblendet werden (z. B. ein neues Passwort).
     *
     * @var list<string>
     */
    private static array $pendingMaskValues = [];

    // verhindert Endlosschleifen: die Warnung über einen Protokollfehler wird selbst per Mail verschickt
    private static bool $reporting = false;

    /**
     * @var array<string, bool>
     */
    private static array $reportedErrors = [];

    private static int $lastPurge = 0;

    /**
     * Hüllt alle Transporte der TransportFactory in MailLogTransport (einmal in config/bootstrap.php).
     */
    public static function installTransportRegistry(): void
    {
        if (!(TransportFactory::getRegistry() instanceof MailLogTransportRegistry)) {
            TransportFactory::setRegistry(new MailLogTransportRegistry());
        }
    }

    public static function setNextMailType(?string $mailType): void
    {
        self::$nextMailType = $mailType;
    }

    /**
     * @param list<string> $values
     */
    public static function setPendingMaskValues(array $values): void
    {
        self::$pendingMaskValues = $values;
    }

    public static function getActiveLogId(): ?int
    {
        return self::$activeLogId;
    }

    public static function isEnabled(): bool
    {
        return MailLogsTable::getRetentionHours() > 0;
    }

    /**
     * Sensible Werte aus den View-Variablen einer Mail (z. B. newPassword, activateNewPasswordCode).
     *
     * @param array<string, mixed> $viewVars
     * @return list<string>
     */
    public static function collectMaskValues(array $viewVars): array
    {
        $values = [];
        foreach ($viewVars as $key => $value) {
            if (!is_string($value) || mb_strlen($value) < 6) {
                continue;
            }
            $key = (string)$key;
            if (preg_match('/(password|passwd)/i', $key) || preg_match('/(Code|Token)$/', $key) || in_array($key, ['code', 'token'], true)) {
                $values[] = $value;
            }
        }
        return $values;
    }

    /**
     * Blendet Passwörter und Einmal-Codes aus. Grund: Wer das Protokoll lesen kann, soll damit kein
     * fremdes Konto übernehmen können (Passwort-Reset-Link, E-Mail-Bestätigung, neues Passwort im Klartext).
     * Für die Kundenhilfe reicht, dass die Mail mit Link rausging; der Link selbst ist nach der Frist ohnehin wertlos.
     *
     * @param list<string> $values
     */
    public static function mask(?string $content, array $values = []): ?string
    {
        if ($content === null || $content === '') {
            return $content;
        }
        foreach ($values as $value) {
            if ($value !== '') {
                $content = str_replace([$value, h($value)], self::MASK, $content);
            }
        }
        $activateNewPasswordRoutes = array_unique([
            preg_quote(__('route_activate_new_password'), '#'),
            'neues-passwort-aktivieren',
            'activate-new-password',
            'aktivaciya-novogo-parolya',
        ]);
        $patterns = [
            '#(/customers/activateEmailAddress/)[^\s"\'<>/?\#&]+#i',
            '#(/(?:' . implode('|', $activateNewPasswordRoutes) . ')/)[^\s"\'<>/?\#&]+#i',
            '#(/newsletter/(?:bestaetigen|abmelden)/)[^\s"\'<>/?\#&]+#i',
        ];
        return (string)preg_replace($patterns, '$1' . self::MASK, $content);
    }

    /**
     * Event "Queue.Job.created": neuer AppEmail-Job => Eintrag mit Status "queued".
     *
     * @param EventInterface<object> $event
     */
    public static function onJobCreated(EventInterface $event): void
    {
        $maskValues = self::$pendingMaskValues;
        self::$pendingMaskValues = [];
        self::guard(function () use ($event, $maskValues): void {
            $job = $event->getData('job');
            if ($job === null || (string)$job->get('job_task') !== self::JOB_TASK || !self::isEnabled()) {
                return;
            }
            $data = $job->get('data');
            if (is_string($data)) {
                $data = json_decode($data, true);
            }
            if (!is_array($data)) {
                return;
            }
            self::createQueuedEntry((int)$job->get('id'), $data, $maskValues, true);
        });
    }

    /**
     * AppEmailTask beginnt einen Versuch: Eintrag suchen (oder nachträglich anlegen), Versuch zählen.
     *
     * @param array<string, mixed> $data
     */
    public static function startQueuedAttempt(int $jobId, array $data): void
    {
        self::$activeLogId = null;
        self::guard(function () use ($jobId, $data): void {
            if (!self::isEnabled()) {
                return;
            }
            $mailLogsTable = self::getMailLogsTable();
            /** @var MailLog|null $mailLog */
            $mailLog = $mailLogsTable->find()
                ->where(['MailLogs.queued_job_id' => $jobId])
                ->orderBy(['MailLogs.id' => 'DESC'])
                ->first();
            if ($mailLog === null) {
                // z. B. Job wurde vor dem Einbau des Protokolls eingereiht
                $mailLog = self::createQueuedEntry($jobId, $data, [], false);
                if ($mailLog === null) {
                    return;
                }
            }
            $mailLog->attempts = (int)$mailLog->attempts + 1;
            $mailLogsTable->saveOrFail($mailLog);
            self::addEvent($mailLog->id, MailLogEvent::EVENT_ATTEMPT, __('Mail_log_attempt_{0}_job_{1}', [$mailLog->attempts, $jobId]));
            self::$activeLogId = $mailLog->id;
        });
    }

    /**
     * AppEmailTask: Versuch fehlgeschlagen (Transportfehler oder Fehler vor dem Versand).
     */
    public static function failQueuedAttempt(Throwable $e): void
    {
        $logId = self::$activeLogId;
        if ($logId === null) {
            return;
        }
        self::guard(function () use ($logId, $e): void {
            $mailLogsTable = self::getMailLogsTable();
            $mailLog = $mailLogsTable->get($logId);
            $error = self::formatError($e);
            $mailLog->status = MailLog::STATUS_FAILED;
            $mailLog->failed_at = DateTime::now();
            $mailLog->error_message = $error;
            $mailLogsTable->saveOrFail($mailLog);
            self::addEvent($logId, MailLogEvent::EVENT_FAILED, $error);
        });
    }

    public static function endQueuedAttempt(): void
    {
        self::$activeLogId = null;
    }

    /**
     * MailLogTransport: Mail wurde vom Transport angenommen.
     *
     * @param array<array{code: string, message: string}> $responseLines
     */
    public static function onTransportSuccess(Message $message, string $transportName, array $responseLines = []): void
    {
        $logId = self::$activeLogId;
        $mailType = self::consumeNextMailType();
        self::guard(function () use ($message, $transportName, $responseLines, $logId, $mailType): void {
            if (!self::isEnabled()) {
                return;
            }
            $mailLogsTable = self::getMailLogsTable();
            if ($logId !== null) {
                $mailLog = $mailLogsTable->get($logId);
            } else {
                $mailLog = self::newEntryFromMessage($message, $mailType ?? self::getTypeFromHeaders($message), []);
                $mailLog->attempts = 1;
            }
            $response = self::formatResponse($responseLines);
            $mailLog->status = MailLog::STATUS_SENT;
            $mailLog->sent_at = DateTime::now();
            $mailLog->error_message = null;
            $mailLog->transport = $transportName;
            $messageId = $message->getMessageId();
            $mailLog->message_id = is_string($messageId) ? mb_substr($messageId, 0, 255) : null;
            $mailLog->transport_response = $response !== '' ? $response : null;
            $mailLog->transport_message_id = self::extractTransportMessageId($responseLines);
            $mailLogsTable->saveOrFail($mailLog);
            if ($logId === null) {
                self::addEvent($mailLog->id, MailLogEvent::EVENT_ATTEMPT, null);
            }
            self::addEvent($mailLog->id, MailLogEvent::EVENT_SENT, $response !== '' ? $response : null);
        });
    }

    /**
     * MailLogTransport: Transport hat einen Fehler geworfen. Bei Queue-Mails übernimmt AppEmailTask
     * (failQueuedAttempt), hier werden nur direkt verschickte Mails protokolliert.
     */
    public static function onTransportFailure(Message $message, string $transportName, Throwable $e): void
    {
        $mailType = self::consumeNextMailType();
        if (self::$activeLogId !== null) {
            return;
        }
        self::guard(function () use ($message, $transportName, $e, $mailType): void {
            if (!self::isEnabled()) {
                return;
            }
            $mailLogsTable = self::getMailLogsTable();
            $mailLog = self::newEntryFromMessage($message, $mailType ?? self::getTypeFromHeaders($message), []);
            $error = self::formatError($e);
            $mailLog->attempts = 1;
            $mailLog->status = MailLog::STATUS_FAILED;
            $mailLog->failed_at = DateTime::now();
            $mailLog->error_message = $error;
            $mailLog->transport = $transportName;
            $mailLogsTable->saveOrFail($mailLog);
            self::addEvent($mailLog->id, MailLogEvent::EVENT_ATTEMPT, null);
            self::addEvent($mailLog->id, MailLogEvent::EVENT_FAILED, $error);
        });
    }

    /**
     * Baut die Nachricht aus den Daten eines AppEmail-Jobs (wie Queue\Queue\Task\EmailTask).
     *
     * @param array<string, mixed> $data
     */
    public static function messageFromJobData(array $data): ?Message
    {
        $settings = $data['settings'] ?? null;
        $class = $data['class'] ?? null;
        if (is_string($class) && is_a($class, Message::class, true) && !empty($data['serialized'])) {
            if (is_array($settings)) {
                $message = new $class();
                $message->createFromArray($settings);
                return $message;
            }
            if (is_string($settings)) {
                $message = unserialize($settings, ['allowed_classes' => [$class]]);
                return $message instanceof Message ? $message : null;
            }
            return null;
        }
        if (!is_array($settings)) {
            return null;
        }
        // einfache Jobs (to/from/subject + content)
        $message = new Message();
        foreach (['to', 'from', 'cc', 'bcc'] as $field) {
            if (!empty($settings[$field])) {
                $setter = 'set' . ucfirst($field);
                $message->{$setter}($settings[$field]);
            }
        }
        if (!empty($settings['subject'])) {
            $message->setSubject((string)$settings['subject']);
        }
        if (isset($data['content']) && is_string($data['content'])) {
            $message->setBodyText($data['content']);
        }
        return $message;
    }

    /**
     * @return list<array{name: string, size: int|null, mimetype: string|null}>
     */
    public static function extractAttachments(Message $message): array
    {
        $attachments = [];
        foreach ($message->getAttachments() as $name => $attachment) {
            $size = null;
            if (!empty($attachment['file']) && is_string($attachment['file']) && is_file($attachment['file'])) {
                $size = (int)filesize($attachment['file']);
            } elseif (isset($attachment['data']) && is_string($attachment['data'])) {
                $data = $attachment['data'];
                // in der Queue serialisierte Anhänge liegen base64-kodiert vor
                $compact = preg_replace('/\s+/', '', $data);
                if ($compact !== null && $compact !== '' && preg_match('#^[A-Za-z0-9+/]+={0,2}$#', $compact) && strlen($compact) % 4 === 0) {
                    $decoded = base64_decode($compact, true);
                    $size = $decoded !== false ? strlen($decoded) : strlen($data);
                } else {
                    $size = strlen($data);
                }
            }
            $attachments[] = [
                'name' => (string)$name,
                'size' => $size,
                'mimetype' => isset($attachment['mimetype']) ? (string)$attachment['mimetype'] : null,
            ];
        }
        return $attachments;
    }

    /**
     * Ordnet die Mail einem Benutzer zu (erste To-Adresse, die zu einem Kundenkonto gehört).
     *
     * @param list<string> $emails
     */
    public static function resolveCustomerId(array $emails): ?int
    {
        if (empty($emails)) {
            return null;
        }
        $customersTable = TableRegistry::getTableLocator()->get('Customers');
        $rows = $customersTable->find()
            ->select(['Customers.id_customer', 'Customers.email'])
            ->where(['Customers.email IN' => $emails])
            ->disableHydration()
            ->all()
            ->toList();
        foreach ($emails as $email) {
            foreach ($rows as $row) {
                if (mb_strtolower((string)$row['email']) === mb_strtolower($email)) {
                    return (int)$row['id_customer'];
                }
            }
        }
        return null;
    }

    /**
     * Löscht abgelaufene Einträge, höchstens alle 10 Minuten je Prozess (zusätzlich zum Cronjob,
     * damit auch ohne laufenden Cronjob nichts länger als eingestellt liegen bleibt).
     */
    public static function purgeExpiredIfDue(): void
    {
        if (time() - self::$lastPurge < self::PURGE_INTERVAL_SECONDS) {
            return;
        }
        self::$lastPurge = time();
        self::guard(function (): void {
            self::getMailLogsTable()->purgeExpired();
        });
    }

    /**
     * Nur für Tests: Zustand zurücksetzen.
     */
    public static function reset(): void
    {
        self::$activeLogId = null;
        self::$nextMailType = null;
        self::$pendingMaskValues = [];
        self::$reporting = false;
        self::$reportedErrors = [];
        self::$lastPurge = 0;
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $maskValues
     */
    private static function createQueuedEntry(int $jobId, array $data, array $maskValues, bool $queuedNow): ?MailLog
    {
        $message = self::messageFromJobData($data);
        if ($message === null) {
            return null;
        }
        $mailType = isset($data['mailType']) && is_string($data['mailType']) && $data['mailType'] !== ''
            ? $data['mailType']
            : self::getTypeFromHeaders($message);
        $mailLog = self::newEntryFromMessage($message, $mailType, $maskValues);
        $mailLog->status = MailLog::STATUS_QUEUED;
        $mailLog->queued_job_id = $jobId;
        $mailLog->queued_at = $queuedNow ? DateTime::now() : null;
        self::getMailLogsTable()->saveOrFail($mailLog);
        self::addEvent($mailLog->id, MailLogEvent::EVENT_QUEUED, __('Mail_log_job_{0}', [$jobId]));
        return $mailLog;
    }

    /**
     * @param list<string> $maskValues
     */
    private static function newEntryFromMessage(Message $message, ?string $mailType, array $maskValues): MailLog
    {
        self::purgeExpiredIfDue();

        $to = array_map('strval', array_keys($message->getTo()));
        /** @var MailLog $mailLog */
        $mailLog = self::getMailLogsTable()->newEmptyEntity();
        $mailLog->status = MailLog::STATUS_QUEUED;
        $mailLog->mail_type = $mailType !== null ? mb_substr($mailType, 0, 100) : MailLog::TYPE_OTHER;
        $mailLog->from_email = self::formatAddresses($message->getFrom(), true);
        $mailLog->to_emails = self::formatAddresses($message->getTo());
        $mailLog->cc_emails = self::formatAddresses($message->getCc());
        $mailLog->bcc_emails = self::formatAddresses($message->getBcc());
        $mailLog->customer_id = self::resolveCustomerId($to);
        $mailLog->subject = mb_substr(self::mask($message->getOriginalSubject(), $maskValues) ?? '', 0, 500);
        $mailLog->body_html = self::mask($message->getBodyHtml(), $maskValues);
        $mailLog->body_text = self::mask($message->getBodyText(), $maskValues);
        $attachments = self::extractAttachments($message);
        $mailLog->attachments = empty($attachments) ? null : (string)json_encode($attachments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $mailLog->attempts = 0;
        return $mailLog;
    }

    /**
     * @param array<string|int, string> $addresses
     */
    private static function formatAddresses(array $addresses, bool $withName = false): ?string
    {
        if (empty($addresses)) {
            return null;
        }
        $formatted = [];
        foreach ($addresses as $email => $name) {
            $email = (string)$email;
            $formatted[] = $withName && $name !== $email && $name !== '' ? $name . ' <' . $email . '>' : $email;
        }
        return implode(', ', $formatted);
    }

    /**
     * Mailtyp aus der SES-Markierung (Header X-SES-MESSAGE-TAGS: mail_type=newsletter).
     */
    private static function getTypeFromHeaders(Message $message): ?string
    {
        $headers = $message->getHeaders(['_headers']);
        $tags = (string)($headers['X-SES-MESSAGE-TAGS'] ?? '');
        if ($tags !== '' && preg_match('/(?:^|,)\s*mail_type=([A-Za-z0-9_\-]+)/', $tags, $matches)) {
            return $matches[1];
        }
        return null;
    }

    private static function consumeNextMailType(): ?string
    {
        $mailType = self::$nextMailType;
        self::$nextMailType = null;
        return $mailType;
    }

    /**
     * @param array<array<string, string>> $responseLines
     */
    private static function formatResponse(array $responseLines): string
    {
        $lines = [];
        foreach ($responseLines as $line) {
            $lines[] = trim(($line['code'] ?? '') . ' ' . ($line['message'] ?? ''));
        }
        return mb_substr(implode("\n", $lines), 0, self::MAX_ERROR_LENGTH);
    }

    /**
     * ID der Mail beim Mailweg: Amazon SES antwortet "250 Ok <ses-message-id>", Postfix u. a. "250 2.0.0 Ok: queued as <id>".
     *
     * @param array<array<string, string>> $responseLines
     */
    private static function extractTransportMessageId(array $responseLines): ?string
    {
        foreach (array_reverse($responseLines) as $line) {
            $text = trim((string)($line['message'] ?? ''));
            if (preg_match('/queued as\s+([A-Za-z0-9._\-]+)/i', $text, $matches)) {
                return mb_substr($matches[1], 0, 255);
            }
            if (preg_match('/^(?:2\.\d\.\d\s+)?Ok\s+([A-Za-z0-9._\-]{8,})$/i', $text, $matches)) {
                return mb_substr($matches[1], 0, 255);
            }
        }
        return null;
    }

    private static function formatError(Throwable $e): string
    {
        return mb_substr(get_class($e) . ': ' . $e->getMessage(), 0, self::MAX_ERROR_LENGTH);
    }

    private static function addEvent(int $mailLogId, string $event, ?string $details): void
    {
        $eventsTable = TableRegistry::getTableLocator()->get('MailLogEvents');
        $entity = $eventsTable->newEntity([
            'mail_log_id' => $mailLogId,
            'event' => $event,
            'source' => MailLogEvent::SOURCE_APP,
            'details' => $details,
        ], ['accessibleFields' => ['*' => true]]);
        $eventsTable->saveOrFail($entity);
    }

    private static function getMailLogsTable(): MailLogsTable
    {
        /** @var MailLogsTable */
        return TableRegistry::getTableLocator()->get('MailLogs');
    }

    /**
     * Führt Protokoll-Code aus, ohne dass ein Fehler nach außen dringt.
     */
    private static function guard(callable $callback): void
    {
        if (self::$reporting) {
            return;
        }
        try {
            $callback();
        } catch (Throwable $e) {
            self::report($e);
        }
    }

    private static function report(Throwable $e): void
    {
        $key = get_class($e) . $e->getMessage();
        if (isset(self::$reportedErrors[$key])) {
            return;
        }
        self::$reportedErrors[$key] = true;
        self::$reporting = true;
        try {
            Log::warning('Mail-Protokoll: Eintrag konnte nicht geschrieben werden (die Mail selbst ist davon nicht betroffen): ' . $e->getMessage());
        } catch (Throwable $ignored) {
            // nichts mehr tun
        } finally {
            self::$reporting = false;
        }
    }

}
