<?php
declare(strict_types=1);

namespace App\Services\Ses;

use App\Model\Entity\NewsletterSubscriber;
use App\Model\Table\NewsletterSuppressionsTable;
use App\Model\Table\SesEventsTable;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;

/**
 * Verarbeitet eine geprueften SNS-Notification von SES (Bounce oder Complaint).
 *
 * - Jede Meldung wird je Empfaenger in fcs_ses_events protokolliert (auch transiente Bounces).
 * - Permanente Bounces und Complaints kommen auf die Newsletter-Sperrliste. Gibt es die Adresse als
 *   Abonnent:in, wird deren Status auf unzustellbar gesetzt (zusaetzlich zur Sperrliste).
 * - Einzelne transiente Bounces werden nur protokolliert. Kommen SOFT_BOUNCE_THRESHOLD in
 *   SOFT_BOUNCE_WINDOW_DAYS zusammen, wird die Adresse mit dem Grund Transient-Serie gesperrt.
 * - Delivery, Open und Click werden bewusst nicht ausgewertet.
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

        $entries = $this->extractEntries($payload);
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
        foreach ($entries as [$type, $email]) {
            $event = $eventsTable->newEntity([
                'type' => $type,
                'email' => $email,
                'raw_message_id' => $messageId,
                'created' => DateTime::now(),
                'mail_type' => $mailType,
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
     * @param array<string, mixed> $payload
     * @return list<array{0: string, 1: string}> Paare aus Typ und E-Mail-Adresse
     */
    /**
     * Mailtyp aus der SES-Markierung (Tag "mail_type") der urspruenglichen Mail, z. B. "newsletter".
     */
    public function extractMailType(array $payload): ?string
    {
        $value = $payload['mail']['tags']['mail_type'][0] ?? null;
        if (!is_string($value) || $value === '') {
            return null;
        }
        return mb_substr($value, 0, 32);
    }

    public function extractEntries(array $payload): array
    {
        $entries = [];
        // Ereignisziele eines Konfigurationssatzes schicken "eventType", Benachrichtigungen der Identitaet "notificationType"
        $notificationType = (string)($payload['notificationType'] ?? $payload['eventType'] ?? '');

        if ($notificationType === 'Bounce') {
            $permanent = (string)($payload['bounce']['bounceType'] ?? '') === 'Permanent';
            $type = $permanent ? SesEventsTable::TYPE_BOUNCE_PERMANENT : SesEventsTable::TYPE_BOUNCE_TRANSIENT;
            foreach ((array)($payload['bounce']['bouncedRecipients'] ?? []) as $recipient) {
                $email = $this->normalizeEmail($recipient['emailAddress'] ?? null);
                if ($email !== null) {
                    $entries[] = [$type, $email];
                }
            }
        } elseif ($notificationType === 'Complaint') {
            foreach ((array)($payload['complaint']['complainedRecipients'] ?? []) as $recipient) {
                $email = $this->normalizeEmail($recipient['emailAddress'] ?? null);
                if ($email !== null) {
                    $entries[] = [SesEventsTable::TYPE_COMPLAINT, $email];
                }
            }
        }

        return $entries;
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
