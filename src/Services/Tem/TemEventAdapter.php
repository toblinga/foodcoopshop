<?php
declare(strict_types=1);

namespace App\Services\Tem;

/**
 * Übersetzt Scaleway-TEM-Ereignisse in das interne SNS-Format, das SesEventProcessor erwartet.
 * So läuft die Sperrlogik (Sperrliste, Abonnenten-Status, Schwelle für transiente Bounces) nur an einer Stelle.
 *
 * Zuordnung (Ereignisnamen laut Scaleway-Suche, Feldnamen nicht vollständig belegt, siehe Bericht):
 *   email_dropped  => Bounce, Permanent   (hart)
 *   email_deferred => Bounce, Transient   (weich)
 *   email_spam     => Complaint           (Beschwerde)
 * Alle anderen Ereignisse (z. B. Zustellung) werden ignoriert.
 */
class TemEventAdapter
{

    public const EVENT_DROPPED = 'email_dropped';
    public const EVENT_DEFERRED = 'email_deferred';
    public const EVENT_SPAM = 'email_spam';

    /**
     * @param array<string, mixed> $event decodierter TEM-Webhook-Body
     * @return array{MessageId: string, Message: string}|null null, wenn das Ereignis nicht ausgewertet wird
     */
    public function toSnsMessage(array $event, string $rawBody): ?array
    {
        $name = (string)($event['type'] ?? $event['event_type'] ?? '');
        $emails = $this->extractRecipients($event);
        if ($emails === []) {
            return null;
        }

        $recipients = array_map(fn(string $email): array => ['emailAddress' => $email], $emails);
        $payload = match ($name) {
            self::EVENT_DROPPED => ['notificationType' => 'Bounce', 'bounce' => ['bounceType' => 'Permanent', 'bouncedRecipients' => $recipients]],
            self::EVENT_DEFERRED => ['notificationType' => 'Bounce', 'bounce' => ['bounceType' => 'Transient', 'bouncedRecipients' => $recipients]],
            self::EVENT_SPAM => ['notificationType' => 'Complaint', 'complaint' => ['complainedRecipients' => $recipients]],
            default => null,
        };
        if ($payload === null) {
            return null;
        }

        return [
            // Ohne eigene Ereignis-ID: Hash des rohen Bodys, damit dieselbe Zustellung nicht doppelt zählt
            'MessageId' => 'tem-' . hash('sha256', $rawBody),
            'Message' => (string)json_encode($payload),
        ];
    }

    /**
     * @param array<string, mixed> $event
     * @return list<string> normalisierte Adressen
     */
    private function extractRecipients(array $event): array
    {
        $raw = $event['email_to'] ?? $event['recipient'] ?? null;
        $list = is_array($raw) ? $raw : [$raw];
        $emails = [];
        foreach ($list as $value) {
            if (!is_string($value)) {
                continue;
            }
            $email = mb_strtolower(trim($value));
            if ($email !== '' && mb_strlen($email) <= 255 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                $emails[] = $email;
            }
        }
        return array_values(array_unique($emails));
    }

}
