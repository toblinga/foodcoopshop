<?php
declare(strict_types=1);

namespace Admin\Controller;

use App\Model\Table\SesEventsTable;
use Cake\ORM\Query\SelectQuery;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Newsletter-Rueckmeldungen: Zustellrueckmeldungen von Amazon SES (Bounces, Beschwerden), neueste zuerst.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class NewsletterSesEventsController extends AdminAppController
{

    public const TYPE_FILTERS = [
        'dauerhaft' => SesEventsTable::TYPE_BOUNCE_PERMANENT,
        'voruebergehend' => SesEventsTable::TYPE_BOUNCE_TRANSIENT,
        'beschwerde' => SesEventsTable::TYPE_COMPLAINT,
    ];

    public const TYPE_LABELS = [
        SesEventsTable::TYPE_BOUNCE_PERMANENT => 'Dauerhafter Fehler',
        SesEventsTable::TYPE_BOUNCE_TRANSIENT => 'Vorübergehender Fehler',
        SesEventsTable::TYPE_COMPLAINT => 'Beschwerde',
    ];

    public const MAIL_TYPE_LABELS = [
        'newsletter' => 'Newsletter',
        'bestellbestaetigung' => 'Bestellbestätigung',
        'bestellerinnerung' => 'Bestellerinnerung',
    ];

    // Filterwert fuer Eintraege ohne Mailtyp (mail_type leer)
    public const MAIL_TYPE_UNMARKED = 'unmarkiert';

    /**
     * @return SelectQuery<\App\Model\Entity\Entity>
     */
    protected function filteredQuery(): SelectQuery
    {
        $request = $this->getRequest();
        // nur Bounce und Complaint; Delivery, Reject und DeliveryDelay sind fuer das Mail-Protokoll gespeichert
        // Meldungen gesperrter Adressen bleiben ueber die Frist hinaus gespeichert (SesEventsTable::purgeExpired),
        // angezeigt wird trotzdem nur der Zeitraum der Aufbewahrungsfrist
        $query = $this->getTableLocator()->get('SesEvents')->find()
            ->where([
                'SesEvents.type IN' => SesEventsTable::FEEDBACK_TYPES,
                'SesEvents.created >=' => SesEventsTable::getFeedbackCutoff(),
            ]);

        $q = trim((string)$request->getQuery('q'));
        if ($q !== '') {
            $query->where(['SesEvents.email LIKE' => '%' . $q . '%']);
        }

        $type = (string)$request->getQuery('type');
        if (isset(self::TYPE_FILTERS[$type])) {
            $query->where(['SesEvents.type' => self::TYPE_FILTERS[$type]]);
        }

        $mailType = (string)$request->getQuery('mail_type');
        if ($mailType === self::MAIL_TYPE_UNMARKED) {
            $query->where(['OR' => ['SesEvents.mail_type IS' => null, 'SesEvents.mail_type' => '']]);
        } elseif (isset(self::MAIL_TYPE_LABELS[$mailType])) {
            $query->where(['SesEvents.mail_type' => $mailType]);
        }

        return $query;
    }

    public function index(): void
    {
        /** @var SesEventsTable $sesEventsTable */
        $sesEventsTable = $this->getTableLocator()->get('SesEvents');
        $sesEventsTable->purgeExpired();
        $this->set('retentionDays', SesEventsTable::getFeedbackRetentionDays());

        $events = $this->paginate($this->filteredQuery(), [
            'limit' => 50,
            'maxLimit' => 200,
            'order' => ['SesEvents.created' => 'DESC', 'SesEvents.id' => 'DESC'],
        ]);
        $this->set('events', $events);
        $this->set('q', (string)$this->getRequest()->getQuery('q'));
        $this->set('type', (string)$this->getRequest()->getQuery('type'));
        $this->set('mailType', (string)$this->getRequest()->getQuery('mail_type'));
        $this->set('typeFilters', [
            'dauerhaft' => 'Dauerhafter Fehler',
            'voruebergehend' => 'Vorübergehender Fehler',
            'beschwerde' => 'Beschwerde',
        ]);
        $this->set('mailTypeFilters', self::MAIL_TYPE_LABELS + [self::MAIL_TYPE_UNMARKED => 'nicht markiert']);
        $this->set('typeLabels', self::TYPE_LABELS);
        $this->set('mailTypeLabels', self::MAIL_TYPE_LABELS);
        $this->set('title_for_layout', 'Newsletter: Rückmeldungen');
    }

}
