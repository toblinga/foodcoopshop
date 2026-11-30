<?php
declare(strict_types=1);

namespace App\Test\TestCase\src\Services\Ses;

use App\Model\Entity\NewsletterCampaignRecipient;
use App\Model\Entity\NewsletterSubscriber;
use App\Model\Table\NewsletterSuppressionsTable;
use App\Services\Newsletter\NewsletterCampaignService;
use App\Test\TestCase\AppCakeTestCase;

/**
 * Gesperrte Adressen (SES Bounce/Complaint) bekommen keinen Newsletter.
 */
class NewsletterSuppressionExclusionTest extends AppCakeTestCase
{

    public function setUp(): void
    {
        parent::setUp();
        $this->changeConfiguration('FCS_NEWSLETTER_ENABLED', 1);
        $this->changeConfiguration('FCS_NEWSLETTER_SENDS_PER_MINUTE', 50);
        $connection = $this->getTableLocator()->get('NewsletterSuppressions')->getConnection();
        $connection->execute('DELETE FROM fcs_newsletter_suppressions');
    }

    private function createSubscriber(string $email): void
    {
        $table = $this->getTableLocator()->get('NewsletterSubscribers');
        $table->saveOrFail($table->newEntity([
            'email' => $email,
            'status' => NewsletterSubscriber::STATUS_ACTIVE,
            'token' => NewsletterSubscriber::generateToken(),
            'source' => NewsletterSubscriber::SOURCE_IMPORT,
        ]));
    }

    private function createCampaign(NewsletterCampaignService $service): \App\Model\Entity\NewsletterCampaign
    {
        return $service->create([
            'subject' => 'Ausgabe Sperrliste',
            'blocks' => [['type' => 'text', 'html' => '<p>Inhalt</p>']],
        ]);
    }

    /**
     * @return array<string, string> E-Mail => Status der Empfaengerzeile
     */
    private function recipientStatuses(int $campaignId): array
    {
        $rows = $this->getTableLocator()->get('NewsletterCampaignRecipients')->find()
            ->select(['email', 'status'])
            ->where(['campaign_id' => $campaignId])
            ->disableHydration()
            ->all();
        $result = [];
        foreach ($rows as $row) {
            $result[(string)$row['email']] = (string)$row['status'];
        }
        ksort($result);
        return $result;
    }

    public function testSuppressedAddressIsSkippedWhenCampaignStarts(): void
    {
        $this->createSubscriber('ok1@example.test');
        $this->createSubscriber('gesperrt@example.test');
        $this->createSubscriber('ok2@example.test');
        (new NewsletterSuppressionsTable())->suppress('Gesperrt@Example.test', NewsletterSuppressionsTable::REASON_BOUNCE);

        $service = new NewsletterCampaignService();
        $campaign = $this->createCampaign($service);
        $this->assertEquals(3, $service->start($campaign));

        $this->assertEquals([
            'gesperrt@example.test' => NewsletterCampaignRecipient::STATUS_SKIPPED,
            'ok1@example.test' => NewsletterCampaignRecipient::STATUS_QUEUED,
            'ok2@example.test' => NewsletterCampaignRecipient::STATUS_QUEUED,
        ], $this->recipientStatuses($campaign->id));

        $result = $service->processBatch($campaign->id, false);
        $this->assertEquals(2, $result['sent']);
        $this->assertEquals(0, $result['remaining']);
        $this->assertEquals(
            NewsletterCampaignRecipient::STATUS_SKIPPED,
            $this->recipientStatuses($campaign->id)['gesperrt@example.test'],
        );
    }

    public function testComplaintDuringCampaignStopsSendingToThatAddress(): void
    {
        $this->createSubscriber('a@example.test');
        $this->createSubscriber('b@example.test');

        $service = new NewsletterCampaignService();
        $campaign = $this->createCampaign($service);
        $service->start($campaign);

        // Beschwerde kommt nach dem Start, aber vor dem Versand der Portion
        (new NewsletterSuppressionsTable())->suppress('b@example.test', NewsletterSuppressionsTable::REASON_COMPLAINT);

        $result = $service->processBatch($campaign->id, false);
        $this->assertEquals(1, $result['sent']);
        $this->assertEquals(1, $result['skipped']);
        $this->assertEquals(
            NewsletterCampaignRecipient::STATUS_SKIPPED,
            $this->recipientStatuses($campaign->id)['b@example.test'],
        );
    }

    public function testSkippedTextCoversAllSuppressionReasons(): void
    {
        $this->createSubscriber('serie-text@example.test');
        (new NewsletterSuppressionsTable())->suppress('serie-text@example.test', NewsletterSuppressionsTable::REASON_TRANSIENT_SERIES);

        $service = new NewsletterCampaignService();
        $campaign = $this->createCampaign($service);
        $service->start($campaign);

        $error = (string)$this->getTableLocator()->get('NewsletterCampaignRecipients')->find()
            ->select(['error'])
            ->where(['campaign_id' => $campaign->id, 'email' => 'serie-text@example.test'])
            ->firstOrFail()->error;
        $this->assertEquals(NewsletterCampaignService::SUPPRESSED_ERROR, $error);
        $this->assertStringContainsString('Bounce', $error);
        $this->assertStringContainsString('Beschwerde', $error);
        $this->assertStringContainsString('Transient-Serie', $error);
    }

    public function testCampaignWithoutSuppressionsSendsToEveryone(): void
    {
        $this->createSubscriber('x@example.test');
        $this->createSubscriber('y@example.test');

        $service = new NewsletterCampaignService();
        $campaign = $this->createCampaign($service);
        $service->start($campaign);
        $result = $service->processBatch($campaign->id, false);

        $this->assertEquals(2, $result['sent']);
        $this->assertEquals(0, $result['skipped']);
    }
}
