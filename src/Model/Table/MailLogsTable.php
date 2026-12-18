<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Model\Entity\MailLog;
use App\Services\MailTransportService;
use Cake\I18n\DateTime;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\TableRegistry;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Mail-Protokoll: jede verschickte Mail mit Inhalt und Status (nur für Superadmins sichtbar).
 * Einträge werden nach FCS_MAIL_LOG_RETENTION_HOURS Stunden gelöscht.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 *
 * @extends \App\Model\Table\AppTable<\App\Model\Entity\MailLog>
 */
class MailLogsTable extends AppTable
{

    public const DEFAULT_RETENTION_HOURS = 72;
    public const MAX_RETENTION_HOURS = 2160; // 90 Tage

    public function initialize(array $config): void
    {
        $this->setTable('mail_logs');
        parent::initialize($config);
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
        $this->belongsTo('Customers', [
            'foreignKey' => 'customer_id',
        ]);
    }

    /**
     * Aufbewahrungsfrist in Stunden (0 = Mail-Protokoll aus). Wird frisch aus der Datenbank gelesen,
     * weil Queue-Worker länger laufen als ein Request.
     */
    public static function getRetentionHours(): int
    {
        $value = MailTransportService::readSetting('FCS_MAIL_LOG_RETENTION_HOURS');
        if ($value === null || $value === '' || !is_numeric($value)) {
            return self::DEFAULT_RETENTION_HOURS;
        }
        return min(self::MAX_RETENTION_HOURS, max(0, (int)$value));
    }

    public static function getCutoff(?int $retentionHours = null): DateTime
    {
        $retentionHours ??= self::getRetentionHours();
        return DateTime::now()->subHours($retentionHours);
    }

    /**
     * Löscht alle Einträge (samt Inhalt), die älter als die Aufbewahrungsfrist sind. Ist das Protokoll
     * ausgeschaltet (0 Stunden), wird alles gelöscht. SES-Meldungen räumt SesEventsTable::purgeExpired auf.
     *
     * @return int Anzahl gelöschter Einträge
     */
    public function purgeExpired(?int $retentionHours = null): int
    {
        $cutoff = self::getCutoff($retentionHours);
        $deleted = 0;
        // in Portionen, damit große Löschungen die Tabelle nicht lange sperren
        do {
            $ids = $this->find()
                ->select(['id'])
                ->where(['MailLogs.created <' => $cutoff])
                ->orderBy(['MailLogs.id' => 'ASC'])
                ->limit(500)
                ->disableHydration()
                ->all()
                ->extract('id')
                ->toList();
            if (empty($ids)) {
                break;
            }
            $deleted += $this->deleteAll(['id IN' => $ids]);
        } while (count($ids) === 500);

        return $deleted;
    }

    /**
     * Liste für die Superadmin-Seite: nur Einträge innerhalb der Aufbewahrungsfrist
     * (auch wenn die Löschung einmal nicht gelaufen ist).
     *
     * @return SelectQuery<\App\Model\Entity\MailLog>
     */
    /**
     * @param string $sesEventType SES-Meldungstyp (fcs_ses_events.type), z. B. bounce_permanent; nur Mails mit einer solchen Meldung
     */
    public function findForOverview(string $search = '', string $status = '', string $type = '', string $sesEventType = ''): SelectQuery
    {
        $query = $this->find()
            ->select([
                'MailLogs.id', 'MailLogs.status', 'MailLogs.mail_type', 'MailLogs.to_emails', 'MailLogs.cc_emails',
                'MailLogs.bcc_emails', 'MailLogs.customer_id', 'MailLogs.subject', 'MailLogs.attempts',
                'MailLogs.created', 'MailLogs.sent_at', 'MailLogs.failed_at', 'MailLogs.transport_message_id',
                'Customers.id_customer', 'Customers.firstname', 'Customers.lastname',
            ])
            ->leftJoinWith('Customers')
            ->where(['MailLogs.created >=' => self::getCutoff()]);

        $search = trim($search);
        if ($search !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
            $fullName = $query->func()->concat(['Customers.firstname' => 'identifier', ' ', 'Customers.lastname' => 'identifier']);
            $fullNameReversed = $query->func()->concat(['Customers.lastname' => 'identifier', ' ', 'Customers.firstname' => 'identifier']);
            $query->where(['OR' => [
                'MailLogs.to_emails LIKE' => $like,
                'MailLogs.cc_emails LIKE' => $like,
                'MailLogs.bcc_emails LIKE' => $like,
                $query->expr()->like($fullName, $like),
                $query->expr()->like($fullNameReversed, $like),
            ]]);
        }

        if (in_array($status, [MailLog::STATUS_QUEUED, MailLog::STATUS_SENT, MailLog::STATUS_FAILED], true)) {
            $query->where(['MailLogs.status' => $status]);
        }

        if ($type !== '') {
            if ($type === MailLog::TYPE_OTHER) {
                $query->where(['OR' => ['MailLogs.mail_type IS' => null, 'MailLogs.mail_type IN' => ['', MailLog::TYPE_OTHER]]]);
            } else {
                $query->where(['MailLogs.mail_type' => $type]);
            }
        }

        if (array_key_exists($sesEventType, MailLog::getSesEventLabels())) {
            // IDs getrennt laden: ein Unterselect über zwei Tabellen scheitert an unterschiedlichen Collations
            $sesMessageIds = TableRegistry::getTableLocator()->get('SesEvents')->find()
                ->select(['SesEvents.ses_message_id'])
                ->where(['SesEvents.type' => $sesEventType])
                ->disableHydration()
                ->all()
                ->extract('ses_message_id')
                ->toArray();
            if ($sesMessageIds === []) {
                $query->where(['1 = 0']);
            } else {
                $query->where(['MailLogs.transport_message_id IN' => array_values(array_unique($sesMessageIds))]);
            }
        }

        return $query;
    }

}
