<?php
declare(strict_types=1);

namespace App\Model\Table;

/**
 * Protokoll der SES-Meldungen, siehe SesEventProcessor.
 *
 * Bounce und Complaint (FEEDBACK_TYPES) steuern Sperrliste und Abonnentenstatus und erscheinen unter
 * Newsletter: Rückmeldungen. Delivery, Reject und DeliveryDelay werden nur gespeichert, damit das
 * Mail-Protokoll sie über ses_message_id (= fcs_mail_logs.transport_message_id) anzeigen kann.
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

    public function initialize(array $config): void
    {
        $this->setTable('ses_events');
        parent::initialize($config);
        $this->setPrimaryKey('id');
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
