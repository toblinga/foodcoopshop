<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Model\Entity\NewsletterCampaign;
use App\Model\Entity\NewsletterCampaignRecipient;
use App\Services\MailTransportService;
use Cake\I18n\DateTime;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 *
 * Zustellstatus je Empfänger:in einer Kampagne. Wird nach FCS_NEWSLETTER_DELIVERY_STATUS_RETENTION_MONTHS
 * (Standard 12) gelöscht (Datenschutzerklärung 3.7.6), siehe purgeExpired(). Die Kampagne und ihre Summen
 * (count_total, count_sent, count_failed) bleiben.
 *
 * @extends \App\Model\Table\AppTable<\App\Model\Entity\NewsletterCampaignRecipient>
 */
class NewsletterCampaignRecipientsTable extends AppTable
{

    public function initialize(array $config): void
    {
        $this->setTable('newsletter_campaign_recipients');
        parent::initialize($config);
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
        $this->belongsTo('NewsletterCampaigns', [
            'foreignKey' => 'campaign_id',
        ]);
        $this->belongsTo('NewsletterSubscribers', [
            'foreignKey' => 'subscriber_id',
        ]);
    }

    public const DEFAULT_RETENTION_MONTHS = 12;
    public const MIN_RETENTION_MONTHS = 1;
    public const MAX_RETENTION_MONTHS = 120;

    private const PURGE_BATCH_SIZE = 1000;

    public static function getRetentionMonths(): int
    {
        $value = MailTransportService::readSetting('FCS_NEWSLETTER_DELIVERY_STATUS_RETENTION_MONTHS');
        if ($value === null || $value === '' || !is_numeric($value)) {
            return self::DEFAULT_RETENTION_MONTHS;
        }
        return min(self::MAX_RETENTION_MONTHS, max(self::MIN_RETENTION_MONTHS, (int)$value));
    }

    /**
     * Löscht Empfängerzeilen, die älter als die Frist sind (maßgeblich: Versandzeit, sonst Anlage).
     * Kampagnen, die gerade versendet werden, bleiben unberührt. Vor dem Löschen werden die Summen der Kampagne
     * aus den Zeilen nachgeführt, damit die Statistik erhalten bleibt. Mit $dryRun wird nur gezählt.
     */
    public function purgeExpired(?int $retentionMonths = null, bool $dryRun = false): int
    {
        $retentionMonths ??= self::getRetentionMonths();
        $cutoff = DateTime::now()->subMonths($retentionMonths);

        $sendingCampaignIds = $this->NewsletterCampaigns->find()
            ->select(['id'])
            ->where(['NewsletterCampaigns.status' => NewsletterCampaign::STATUS_SENDING])
            ->disableHydration()
            ->all()
            ->extract('id')
            ->toList();

        $conditions = [
            'NewsletterCampaignRecipients.created <' => $cutoff,
            'OR' => [
                'NewsletterCampaignRecipients.sent_at IS' => null,
                'NewsletterCampaignRecipients.sent_at <' => $cutoff,
            ],
        ];
        if ($sendingCampaignIds !== []) {
            $conditions['NewsletterCampaignRecipients.campaign_id NOT IN'] = $sendingCampaignIds;
        }

        if ($dryRun) {
            return $this->find()->where($conditions)->count();
        }

        $campaignIds = $this->find()
            ->select(['campaign_id'])
            ->distinct(['campaign_id'])
            ->where($conditions)
            ->disableHydration()
            ->all()
            ->extract('campaign_id')
            ->toList();
        foreach ($campaignIds as $campaignId) {
            $this->storeCampaignCounts((int)$campaignId);
        }

        $deleted = 0;
        do {
            $ids = $this->find()
                ->select(['id'])
                ->where($conditions)
                ->orderBy(['NewsletterCampaignRecipients.id' => 'ASC'])
                ->limit(self::PURGE_BATCH_SIZE)
                ->disableHydration()
                ->all()
                ->extract('id')
                ->toList();
            if ($ids !== []) {
                $deleted += $this->deleteAll(['id IN' => $ids]);
            }
        } while (count($ids) === self::PURGE_BATCH_SIZE);

        return $deleted;
    }

    /**
     * Summen der Kampagne aus den (noch vorhandenen) Empfängerzeilen übernehmen. Nur wenn die Zeilen mindestens so
     * viele sind wie die gespeicherte Summe – nach einer teilweisen Bereinigung bleibt die alte Summe stehen.
     */
    protected function storeCampaignCounts(int $campaignId): void
    {
        $rows = $this->find()
            ->select(['status', 'cnt' => $this->find()->func()->count('*')])
            ->where(['NewsletterCampaignRecipients.campaign_id' => $campaignId])
            ->groupBy(['status'])
            ->disableHydration()
            ->all();
        $counts = [];
        foreach ($rows as $row) {
            $counts[(string)$row['status']] = (int)$row['cnt'];
        }
        $total = array_sum($counts);
        $campaign = $this->NewsletterCampaigns->find()->where(['NewsletterCampaigns.id' => $campaignId])->first();
        if ($campaign === null || $total < (int)$campaign->count_total) {
            return;
        }
        $this->NewsletterCampaigns->updateAll([
            'count_total' => $total,
            'count_sent' => $counts[NewsletterCampaignRecipient::STATUS_SENT] ?? 0,
            'count_failed' => $counts[NewsletterCampaignRecipient::STATUS_FAILED] ?? 0,
        ], ['id' => $campaignId]);
    }

}
