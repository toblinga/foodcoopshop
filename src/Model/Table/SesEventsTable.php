<?php
declare(strict_types=1);

namespace App\Model\Table;

/**
 * Protokoll der SES-Meldungen (Bounce, Complaint), siehe SesEventProcessor.
 *
 * @extends \App\Model\Table\AppTable<\Cake\ORM\Entity>
 */
class SesEventsTable extends AppTable
{

    public const TYPE_BOUNCE_PERMANENT = 'bounce_permanent';
    public const TYPE_BOUNCE_TRANSIENT = 'bounce_transient';
    public const TYPE_COMPLAINT = 'complaint';

    public function initialize(array $config): void
    {
        $this->setTable('ses_events');
        parent::initialize($config);
        $this->setPrimaryKey('id');
    }

}
