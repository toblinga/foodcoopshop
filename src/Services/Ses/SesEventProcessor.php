<?php
declare(strict_types=1);

namespace App\Services\Ses;

use App\Model\Table\NewsletterSuppressionsTable;
use App\Model\Table\SesEventsTable;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;

/**
 * Verarbeitet eine geprueften SNS-Notification von SES (Bounce oder Complaint).
 *
 * - Jede Meldung wird je Empfaenger in fcs_ses_events protokolliert (auch transiente Bounces).
 * - Permanente Bounces und Complaints kommen auf die Newsletter-Sperrliste.
 * - Transiente Bounces werden nur protokolliert, nicht gesperrt.
 * - Delivery, Open und Click werden bewusst nicht ausgewertet.
 * - Eine Meldung mit bereits bekannter SNS-MessageId wird kein zweites Mal verarbeitet.
 */
class SesEventProcessor
{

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
        foreach ($entries as [$type, $email]) {
            $event = $eventsTable->newEntity([
                'type' => $type,
                'email' => $email,
                'raw_message_id' => $messageId,
                'created' => DateTime::now(),
            ]);
            if ($eventsTable->save($event) !== false) {
                $result['recorded']++;
            }

            if ($type === SesEventsTable::TYPE_BOUNCE_PERMANENT) {
                $suppressionsTable->suppress($email, NewsletterSuppressionsTable::REASON_BOUNCE);
                $result['suppressed']++;
            } elseif ($type === SesEventsTable::TYPE_COMPLAINT) {
                $suppressionsTable->suppress($email, NewsletterSuppressionsTable::REASON_COMPLAINT);
                $result['suppressed']++;
            }
        }
        return $result;
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<array{0: string, 1: string}> Paare aus Typ und E-Mail-Adresse
     */
    public function extractEntries(array $payload): array
    {
        $entries = [];
        $notificationType = (string)($payload['notificationType'] ?? '');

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
