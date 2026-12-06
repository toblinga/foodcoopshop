<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Model\Entity\NewsletterSubscriber;
use App\Services\MailTransportService;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;

/**
 * Protokoll der SES-Meldungen, siehe SesEventProcessor.
 *
 * Bounce und Complaint (FEEDBACK_TYPES) steuern Sperrliste und Abonnentenstatus und erscheinen unter
 * Newsletter: Rückmeldungen. Delivery, Reject und DeliveryDelay werden nur gespeichert, damit das
 * Mail-Protokoll sie über ses_message_id (= fcs_mail_logs.transport_message_id) anzeigen kann.
 *
 * Aufbewahrung (siehe purgeExpired): Delivery und DeliveryDelay wie das Mail-Protokoll
 * (FCS_MAIL_LOG_RETENTION_HOURS), Bounce, Complaint und Reject nach FCS_SES_FEEDBACK_RETENTION_DAYS.
 *
 * @extends \App\Model\Table\AppTable<\Cake\ORM\Entity>
 */
class SesEventsTable extends AppTable
{

    public const TYPE_BOUNCE_PERMANENT = 'bounce_permanent';
    public const TYPE_BOUNCE_TRANSIENT = 'bounce_transient';
    public const TYPE_COMPLAINT = 'complaint';
    public const TYPE_DELIVERY = 'delivery';
    public const TYPE_REJECT = 'reject';
    public const TYPE_DELIVERY_DELAY = 'delivery_delay';

    // Rückmeldungen im bisherigen Sinn (Sperrliste, Seite "Rückmeldungen", Abonnentenstatus)
    public const FEEDBACK_TYPES = [
        self::TYPE_BOUNCE_PERMANENT,
        self::TYPE_BOUNCE_TRANSIENT,
        self::TYPE_COMPLAINT,
    ];

    // Zustellmeldungen: gleiche Frist wie das Mail-Protokoll (FCS_MAIL_LOG_RETENTION_HOURS)
    public const DELIVERY_TYPES = [
        self::TYPE_DELIVERY,
        self::TYPE_DELIVERY_DELAY,
    ];

    // Fehlermeldungen: eigene Frist (FCS_SES_FEEDBACK_RETENTION_DAYS)
    public const PROBLEM_TYPES = [
        self::TYPE_BOUNCE_PERMANENT,
        self::TYPE_BOUNCE_TRANSIENT,
        self::TYPE_COMPLAINT,
        self::TYPE_REJECT,
    ];

    public const DEFAULT_FEEDBACK_RETENTION_DAYS = 30;
    // nicht kürzer als das Fenster, in dem SesEventProcessor transiente Bounces zu einer Serie zählt
    public const MIN_FEEDBACK_RETENTION_DAYS = 7;
    public const MAX_FEEDBACK_RETENTION_DAYS = 3650;

    private const PURGE_BATCH_SIZE = 500;

    public function initialize(array $config): void
    {
        $this->setTable('ses_events');
        parent::initialize($config);
        $this->setPrimaryKey('id');
    }

    /**
     * Frist für Bounce, Complaint und Reject in Tagen. Frisch aus der Datenbank gelesen (lange laufende Prozesse).
     */
    public static function getFeedbackRetentionDays(): int
    {
        $value = MailTransportService::readSetting('FCS_SES_FEEDBACK_RETENTION_DAYS');
        if ($value === null || $value === '' || !is_numeric($value)) {
            return self::DEFAULT_FEEDBACK_RETENTION_DAYS;
        }
        return min(self::MAX_FEEDBACK_RETENTION_DAYS, max(self::MIN_FEEDBACK_RETENTION_DAYS, (int)$value));
    }

    public static function getFeedbackCutoff(?int $retentionDays = null): DateTime
    {
        $retentionDays ??= self::getFeedbackRetentionDays();
        return DateTime::now()->subDays($retentionDays);
    }

    /**
     * Löscht abgelaufene SES-Meldungen:
     * - Delivery und DeliveryDelay nach der Frist des Mail-Protokolls (bei 0 = Protokoll aus: alle).
     * - Bounce, Complaint und Reject nach FCS_SES_FEEDBACK_RETENTION_DAYS.
     *
     * Schutz der Sperrliste: Die Sperre selbst steht in fcs_newsletter_suppressions bzw. im Abonnentenstatus und
     * hängt nicht an diesen Zeilen. Beim Entsperren wird der Status "unzustellbar" aber nur dann auf aktiv
     * zurückgesetzt, wenn es zur Adresse eine Bounce- oder Complaint-Meldung gibt (NewsletterSubscribersController).
     * Deshalb bleiben diese Meldungen erhalten, solange die Adresse auf der Sperrliste steht oder als Abonnent:in
     * "unzustellbar" ist. Erst danach laufen sie regulär ab.
     *
     * @return array{delivery: int, feedback: int}
     */
    public function purgeExpired(?int $mailLogRetentionHours = null, ?int $feedbackRetentionDays = null): array
    {
        $deleted = ['delivery' => 0, 'feedback' => 0];

        $deliveryCutoff = MailLogsTable::getCutoff($mailLogRetentionHours);
        do {
            $ids = $this->find()
                ->select(['id'])
                ->where(['SesEvents.type IN' => self::DELIVERY_TYPES, 'SesEvents.created <' => $deliveryCutoff])
                ->orderBy(['SesEvents.id' => 'ASC'])
                ->limit(self::PURGE_BATCH_SIZE)
                ->disableHydration()
                ->all()
                ->extract('id')
                ->toList();
            if ($ids !== []) {
                $deleted['delivery'] += $this->deleteAll(['id IN' => $ids]);
            }
        } while (count($ids) === self::PURGE_BATCH_SIZE);

        $feedbackCutoff = self::getFeedbackCutoff($feedbackRetentionDays);
        $lastId = 0;
        do {
            $rows = $this->find()
                ->select(['id', 'email', 'type'])
                ->where([
                    'SesEvents.type IN' => self::PROBLEM_TYPES,
                    'SesEvents.created <' => $feedbackCutoff,
                    'SesEvents.id >' => $lastId,
                ])
                ->orderBy(['SesEvents.id' => 'ASC'])
                ->limit(self::PURGE_BATCH_SIZE)
                ->disableHydration()
                ->all()
                ->toList();
            if ($rows === []) {
                break;
            }
            $lastId = (int)$rows[count($rows) - 1]['id'];
            $protected = $this->getProtectedEmails(array_map(fn(array $row): string => (string)$row['email'], $rows));
            $ids = [];
            foreach ($rows as $row) {
                if (in_array($row['type'], self::FEEDBACK_TYPES, true) && isset($protected[mb_strtolower((string)$row['email'])])) {
                    continue;
                }
                $ids[] = $row['id'];
            }
            if ($ids !== []) {
                $deleted['feedback'] += $this->deleteAll(['id IN' => $ids]);
            }
        } while (count($rows) === self::PURGE_BATCH_SIZE);

        return $deleted;
    }

    /**
     * Adressen, deren Bounce-/Complaint-Meldungen erhalten bleiben müssen (Sperrliste oder Status "unzustellbar").
     *
     * @param list<string> $emails
     * @return array<string, true> kleingeschriebene Adresse als Schlüssel
     */
    private function getProtectedEmails(array $emails): array
    {
        $emails = array_values(array_unique(array_map(fn(string $e): string => mb_strtolower(trim($e)), $emails)));
        if ($emails === []) {
            return [];
        }
        $protected = [];
        /** @var NewsletterSuppressionsTable $suppressionsTable */
        $suppressionsTable = TableRegistry::getTableLocator()->get('NewsletterSuppressions');
        foreach (array_keys($suppressionsTable->findForEmails($emails)) as $email) {
            $protected[mb_strtolower((string)$email)] = true;
        }
        $bounced = TableRegistry::getTableLocator()->get('NewsletterSubscribers')->find()
            ->select(['email'])
            ->where(['email IN' => $emails, 'status' => NewsletterSubscriber::STATUS_BOUNCED])
            ->disableHydration()
            ->all();
        foreach ($bounced as $row) {
            $protected[mb_strtolower((string)$row['email'])] = true;
        }
        return $protected;
    }

    /**
     * Alle Meldungen zu den angegebenen SES-Message-IDs, gruppiert nach ID, je ID zeitlich sortiert.
     *
     * @param array<mixed> $sesMessageIds
     * @return array<string, list<\Cake\Datasource\EntityInterface>>
     */
    public function findGroupedBySesMessageId(array $sesMessageIds): array
    {
        $sesMessageIds = array_values(array_unique(array_filter($sesMessageIds, fn($id) => is_string($id) && $id !== '')));
        if ($sesMessageIds === []) {
            return [];
        }
        $events = $this->find()
            ->where(['SesEvents.ses_message_id IN' => $sesMessageIds])
            ->orderBy(['SesEvents.event_at' => 'ASC', 'SesEvents.created' => 'ASC', 'SesEvents.id' => 'ASC'])
            ->all();
        $grouped = [];
        foreach ($events as $event) {
            $grouped[(string)$event->get('ses_message_id')][] = $event;
        }
        return $grouped;
    }

}
