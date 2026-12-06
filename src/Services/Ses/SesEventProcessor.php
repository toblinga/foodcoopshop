<?php
declare(strict_types=1);

namespace App\Services\Ses;

use App\Model\Entity\NewsletterSubscriber;
use App\Model\Table\MailLogsTable;
use App\Model\Table\NewsletterSuppressionsTable;
use App\Model\Table\SesEventsTable;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;

/**
 * Verarbeitet eine geprueften SNS-Notification von SES (Bounce, Complaint, Delivery, Reject, DeliveryDelay).
 *
 * - Jede Meldung wird je Empfaenger in fcs_ses_events protokolliert (auch transiente Bounces).
 * - Permanente Bounces und Complaints kommen auf die Newsletter-Sperrliste. Gibt es die Adresse als
 *   Abonnent:in, wird deren Status auf unzustellbar gesetzt (zusaetzlich zur Sperrliste).
 * - Einzelne transiente Bounces werden nur protokolliert. Kommen SOFT_BOUNCE_THRESHOLD in
 *   SOFT_BOUNCE_WINDOW_DAYS zusammen, wird die Adresse mit dem Grund Transient-Serie gesperrt.
 * - Delivery, Reject und DeliveryDelay werden nur protokolliert (fuer das Mail-Protokoll, Zuordnung ueber
 *   ses_message_id = mail.messageId). Sie wirken nicht auf Sperrliste oder Abonnentenstatus und erscheinen
 *   nicht unter Newsletter: Rueckmeldungen.
 * - Open und Click werden bewusst nicht ausgewertet.
 * - Eine Meldung mit bereits bekannter SNS-MessageId wird kein zweites Mal verarbeitet.
 */
class SesEventProcessor
{

    // Ab so vielen transienten Bounces innerhalb des Fensters wird die Adresse gesperrt (Grund: Transient-Serie)
    public const SOFT_BOUNCE_THRESHOLD = 3;
    public const SOFT_BOUNCE_WINDOW_DAYS = 7;

    /**
     * @param array<string, mixed> $snsMessage gepruefter SNS-Body vom Typ Notification
     * @return array{status: string, recorded: int, suppressed: int}
     */
    public function process(array $snsMessage): array
    {
        $result = ['status' => 'ignored', 'recorded' => 0, 'suppressed' => 0];

        $messageId = (string)($snsMessage['MessageId'] ?? '');
        if ($messageId === '') {
            return $result;
        }

        $payload = json_decode((string)($snsMessage['Message'] ?? ''), true);
        if (!is_array($payload)) {
            return $result;
        }

        $entries = $this->extractEvents($payload);
        if (MailLogsTable::getRetentionHours() === 0) {
            // Mail-Protokoll aus: Zustellmeldungen haben keinen Zweck (sie sind nur im Protokoll sichtbar) und werden
            // gar nicht erst gespeichert. Bounce, Complaint und Reject betrifft das nicht.
            $entries = array_values(array_filter(
                $entries,
                fn(array $entry): bool => !in_array($entry['type'], SesEventsTable::DELIVERY_TYPES, true),
            ));
        }
        if ($entries === []) {
            return $result;
        }

        $eventsTable = TableRegistry::getTableLocator()->get('SesEvents');
        if ($eventsTable->exists(['raw_message_id' => $messageId])) {
            $result['status'] = 'duplicate';
            return $result;
        }

        $suppressionsTable = TableRegistry::getTableLocator()->get('NewsletterSuppressions');
        $result['status'] = 'processed';
        $mailType = $this->extractMailType($payload);
        $sesMessageId = $this->extractSesMessageId($payload);
        foreach ($entries as $entry) {
            $type = $entry['type'];
            $email = $entry['email'];
            $event = $eventsTable->newEntity([
                'type' => $type,
                'email' => $email,
                'raw_message_id' => $messageId,
                'created' => DateTime::now(),
                'mail_type' => $mailType,
                'ses_message_id' => $sesMessageId,
                'event_at' => $entry['event_at'],
                'sub_type' => $entry['sub_type'],
                'diagnostic' => $entry['diagnostic'],
            ]);
            if ($eventsTable->save($event) !== false) {
                $result['recorded']++;
            }

            $reason = match (true) {
                $type === SesEventsTable::TYPE_BOUNCE_PERMANENT => NewsletterSuppressionsTable::REASON_BOUNCE,
                $type === SesEventsTable::TYPE_COMPLAINT => NewsletterSuppressionsTable::REASON_COMPLAINT,
                $type === SesEventsTable::TYPE_BOUNCE_TRANSIENT && $this->isTransientSeries($eventsTable, $email) => NewsletterSuppressionsTable::REASON_TRANSIENT_SERIES,
                default => null,
            };
            if ($reason !== null) {
                $suppressionsTable->suppress($email, $reason);
                $this->markSubscriberBounced($email);
                $result['suppressed']++;
            }
        }
        return $result;
    }

    /**
     * Setzt den Abonnenten-Status auf "unzustellbar" (NewsletterSubscriber::STATUS_BOUNCED), falls es die
     * Adresse als Abonnent:in gibt. Ohne Abonnent:in passiert nichts. Die Sperrliste bleibt davon unabhaengig.
     */
    private function markSubscriberBounced(string $email): void
    {
        TableRegistry::getTableLocator()->get('NewsletterSubscribers')->updateAll(
            ['status' => NewsletterSubscriber::STATUS_BOUNCED, 'modified' => DateTime::now()],
            // Abmeldung ist eine bewusste Entscheidung der Person und bleibt erhalten
            ['email' => $email, 'status !=' => NewsletterSubscriber::STATUS_UNSUBSCRIBED],
        );
    }

    /**
     * Wiederholte transiente Bounces: ab SOFT_BOUNCE_THRESHOLD Meldungen innerhalb von SOFT_BOUNCE_WINDOW_DAYS
     * gilt die Adresse als dauerhaft gestoert. Die Meldung, die gerade gespeichert wurde, zaehlt mit.
     */
    public function isTransientSeries(\Cake\ORM\Table $eventsTable, string $email): bool
    {
        $since = DateTime::now()->subDays(self::SOFT_BOUNCE_WINDOW_DAYS);
        $count = $eventsTable->find()->where([
            'email' => $email,
            'type' => SesEventsTable::TYPE_BOUNCE_TRANSIENT,
            'created >=' => $since,
        ])->count();
        return $count >= self::SOFT_BOUNCE_THRESHOLD;
    }

    /**
     * Mailtyp aus der SES-Markierung (Tag "mail_type") der urspruenglichen Mail, z. B. "newsletter".
     *
     * @param array<string, mixed> $payload
     */
    public function extractMailType(array $payload): ?string
    {
        $value = $payload['mail']['tags']['mail_type'][0] ?? null;
        if (!is_string($value) || $value === '') {
            return null;
        }
        return mb_substr($value, 0, 32);
    }

    /**
     * SES-Message-ID der urspruenglichen Mail (mail.messageId). Dieselbe ID gibt SES beim Versand per SMTP
     * zurueck ("250 Ok <id>"), im Mail-Protokoll steht sie als transport_message_id.
     *
     * @param array<string, mixed> $payload
     */
    public function extractSesMessageId(array $payload): ?string
    {
        $value = $payload['mail']['messageId'] ?? null;
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        return mb_substr(trim($value), 0, 255);
    }

    /**
     * Nur Bounce und Complaint, als Paare aus Typ und E-Mail-Adresse (Verhalten wie bisher).
     *
     * @param array<string, mixed> $payload
     * @return list<array{0: string, 1: string}> Paare aus Typ und E-Mail-Adresse
     */
    public function extractEntries(array $payload): array
    {
        $entries = [];
        foreach ($this->extractEvents($payload) as $event) {
            if (in_array($event['type'], SesEventsTable::FEEDBACK_TYPES, true)) {
                $entries[] = [$event['type'], $event['email']];
            }
        }
        return $entries;
    }

    /**
     * Alle gespeicherten Ereignisse je Empfaenger: Bounce, Complaint, Delivery, Reject, DeliveryDelay.
     *
     * @param array<string, mixed> $payload
     * @return list<array{type: string, email: string, event_at: ?DateTime, sub_type: ?string, diagnostic: ?string}>
     */
    public function extractEvents(array $payload): array
    {
        $events = [];
        // Ereignisziele eines Konfigurationssatzes schicken "eventType", Benachrichtigungen der Identitaet "notificationType"
        $notificationType = (string)($payload['notificationType'] ?? $payload['eventType'] ?? '');

        $add = function (string $type, mixed $email, mixed $timestamp, mixed $subType, mixed $diagnostic) use (&$events): void {
            $email = $this->normalizeEmail($email);
            if ($email === null) {
                return;
            }
            $events[] = [
                'type' => $type,
                'email' => $email,
                'event_at' => $this->parseTimestamp($timestamp),
                'sub_type' => is_string($subType) && $subType !== '' ? mb_substr($subType, 0, 64) : null,
                'diagnostic' => is_string($diagnostic) && trim($diagnostic) !== '' ? mb_substr(trim($diagnostic), 0, 2000) : null,
            ];
        };

        switch ($notificationType) {
            case 'Bounce':
                $bounce = (array)($payload['bounce'] ?? []);
                $permanent = (string)($bounce['bounceType'] ?? '') === 'Permanent';
                $type = $permanent ? SesEventsTable::TYPE_BOUNCE_PERMANENT : SesEventsTable::TYPE_BOUNCE_TRANSIENT;
                foreach ((array)($bounce['bouncedRecipients'] ?? []) as $recipient) {
                    $recipient = (array)$recipient;
                    $add($type, $recipient['emailAddress'] ?? null, $bounce['timestamp'] ?? null, $bounce['bounceSubType'] ?? null, $recipient['diagnosticCode'] ?? null);
                }
                break;
            case 'Complaint':
                $complaint = (array)($payload['complaint'] ?? []);
                foreach ((array)($complaint['complainedRecipients'] ?? []) as $recipient) {
                    $recipient = (array)$recipient;
                    $add(SesEventsTable::TYPE_COMPLAINT, $recipient['emailAddress'] ?? null, $complaint['timestamp'] ?? null, $complaint['complaintFeedbackType'] ?? null, null);
                }
                break;
            case 'Delivery':
                $delivery = (array)($payload['delivery'] ?? []);
                foreach ((array)($delivery['recipients'] ?? []) as $email) {
                    $add(SesEventsTable::TYPE_DELIVERY, $email, $delivery['timestamp'] ?? null, null, $delivery['smtpResponse'] ?? null);
                }
                break;
            case 'Reject':
                // Reject betrifft die ganze Mail; Empfaenger stehen nur in mail.destination
                $reject = (array)($payload['reject'] ?? []);
                foreach ((array)($payload['mail']['destination'] ?? []) as $email) {
                    $add(SesEventsTable::TYPE_REJECT, $email, $payload['mail']['timestamp'] ?? null, null, $reject['reason'] ?? null);
                }
                break;
            case 'DeliveryDelay':
                $delay = (array)($payload['deliveryDelay'] ?? []);
                foreach ((array)($delay['delayedRecipients'] ?? []) as $recipient) {
                    $recipient = (array)$recipient;
                    $add(SesEventsTable::TYPE_DELIVERY_DELAY, $recipient['emailAddress'] ?? null, $delay['timestamp'] ?? null, $delay['delayType'] ?? null, $recipient['diagnosticCode'] ?? null);
                }
                break;
        }

        return $events;
    }

    private function parseTimestamp(mixed $value): ?DateTime
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return (new DateTime($value))->setTimezone(date_default_timezone_get());
        } catch (\Exception) {
            return null;
        }
    }

    private function normalizeEmail(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $email = mb_strtolower(trim($value));
        if ($email === '' || mb_strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }
        return $email;
    }

}
