<?php
declare(strict_types=1);

use App\Model\Entity\NewsletterSubscriber;
use App\Model\Table\NewsletterSuppressionsTable;
use App\Model\Table\SesEventsTable;
use App\Services\Ses\SesEventProcessor;
use App\Test\TestCase\AppCakeTestCase;
use Cake\I18n\DateTime;

/**
 * Aufbewahrung der SES-Meldungen (fcs_ses_events) und Schutz der Newsletter-Sperrliste.
 */
class SesEventsTableTest extends AppCakeTestCase
{

    public function setUp(): void
    {
        parent::setUp();
        // eigene Tabellen sind nicht in den Fixtures
        $connection = $this->getTableLocator()->get('SesEvents')->getConnection();
        $connection->execute('DELETE FROM fcs_ses_events');
        $connection->execute('DELETE FROM fcs_newsletter_suppressions');
    }

    private function addEvent(string $type, string $email, DateTime $created): int
    {
        $table = $this->getTableLocator()->get('SesEvents');
        $event = $table->newEntity([
            'type' => $type,
            'email' => $email,
            'raw_message_id' => uniqid('sns-', true),
            'created' => $created,
        ]);
        $table->saveOrFail($event);
        return (int)$event->id;
    }

    private function exists(int $id): bool
    {
        return $this->getTableLocator()->get('SesEvents')->exists(['id' => $id]);
    }

    private function createSubscriber(string $email, string $status): void
    {
        $table = $this->getTableLocator()->get('NewsletterSubscribers');
        $table->saveOrFail($table->newEntity([
            'email' => $email,
            'status' => $status,
            'token' => NewsletterSubscriber::generateToken(),
            'source' => NewsletterSubscriber::SOURCE_IMPORT,
        ]));
    }

    public function testDeliveryEventsFollowMailLogRetention(): void
    {
        $oldDelivery = $this->addEvent(SesEventsTable::TYPE_DELIVERY, 'a@example.test', DateTime::now()->subHours(73));
        $oldDelay = $this->addEvent(SesEventsTable::TYPE_DELIVERY_DELAY, 'a@example.test', DateTime::now()->subHours(73));
        $recentDelivery = $this->addEvent(SesEventsTable::TYPE_DELIVERY, 'a@example.test', DateTime::now()->subHours(71));
        $oldBounce = $this->addEvent(SesEventsTable::TYPE_BOUNCE_TRANSIENT, 'a@example.test', DateTime::now()->subHours(73));

        $this->exec('cleanup_mail_logs');
        $this->assertExitSuccess();

        $this->assertFalse($this->exists($oldDelivery));
        $this->assertFalse($this->exists($oldDelay));
        $this->assertTrue($this->exists($recentDelivery));
        // Fehlermeldungen haben eine eigene, längere Frist
        $this->assertTrue($this->exists($oldBounce));
    }

    public function testMailLogOffDeletesAllDeliveryEvents(): void
    {
        $this->changeConfiguration('FCS_MAIL_LOG_RETENTION_HOURS', 0);
        $delivery = $this->addEvent(SesEventsTable::TYPE_DELIVERY, 'a@example.test', DateTime::now()->subMinutes(5));
        $complaint = $this->addEvent(SesEventsTable::TYPE_COMPLAINT, 'b@example.test', DateTime::now()->subMinutes(5));

        $this->getTableLocator()->get('SesEvents')->purgeExpired();

        $this->assertFalse($this->exists($delivery));
        $this->assertTrue($this->exists($complaint));
    }

    public function testMailLogOffDoesNotStoreDeliveryEvents(): void
    {
        $this->changeConfiguration('FCS_MAIL_LOG_RETENTION_HOURS', 0);
        $processor = new SesEventProcessor();
        $delivery = $processor->process([
            'Type' => 'Notification',
            'MessageId' => 'sns-off-1',
            'Message' => json_encode(['eventType' => 'Delivery', 'mail' => ['messageId' => 'ses-off-1'], 'delivery' => ['recipients' => ['a@example.test']]]),
        ]);
        $bounce = $processor->process([
            'Type' => 'Notification',
            'MessageId' => 'sns-off-2',
            'Message' => json_encode(['notificationType' => 'Bounce', 'mail' => ['messageId' => 'ses-off-2'], 'bounce' => ['bounceType' => 'Permanent', 'bouncedRecipients' => [['emailAddress' => 'b@example.test']]]]),
        ]);

        $this->assertEquals('ignored', $delivery['status']);
        $this->assertEquals('processed', $bounce['status']);
        $types = $this->getTableLocator()->get('SesEvents')->find()->all()->extract('type')->toList();
        $this->assertEquals([SesEventsTable::TYPE_BOUNCE_PERMANENT], $types);
    }

    public function testFeedbackEventsAreDeletedAfterOwnRetention(): void
    {
        $oldBounce = $this->addEvent(SesEventsTable::TYPE_BOUNCE_PERMANENT, 'frei@example.test', DateTime::now()->subDays(31));
        $oldReject = $this->addEvent(SesEventsTable::TYPE_REJECT, 'frei@example.test', DateTime::now()->subDays(31));
        $oldComplaint = $this->addEvent(SesEventsTable::TYPE_COMPLAINT, 'frei@example.test', DateTime::now()->subDays(31));
        $recentBounce = $this->addEvent(SesEventsTable::TYPE_BOUNCE_PERMANENT, 'frei@example.test', DateTime::now()->subDays(29));

        $result = $this->getTableLocator()->get('SesEvents')->purgeExpired();

        $this->assertEquals(3, $result['feedback']);
        $this->assertFalse($this->exists($oldBounce));
        $this->assertFalse($this->exists($oldReject));
        $this->assertFalse($this->exists($oldComplaint));
        $this->assertTrue($this->exists($recentBounce));
    }

    public function testFeedbackRetentionIsConfigurableWithMinimum(): void
    {
        $this->changeConfiguration('FCS_SES_FEEDBACK_RETENTION_DAYS', 10);
        $this->assertEquals(10, SesEventsTable::getFeedbackRetentionDays());
        $old = $this->addEvent(SesEventsTable::TYPE_BOUNCE_TRANSIENT, 'frei@example.test', DateTime::now()->subDays(11));
        $recent = $this->addEvent(SesEventsTable::TYPE_BOUNCE_TRANSIENT, 'frei@example.test', DateTime::now()->subDays(9));
        $this->getTableLocator()->get('SesEvents')->purgeExpired();
        $this->assertFalse($this->exists($old));
        $this->assertTrue($this->exists($recent));

        // nie kürzer als das Fenster der Transient-Serien
        $this->assertEquals(SesEventProcessor::SOFT_BOUNCE_WINDOW_DAYS, SesEventsTable::MIN_FEEDBACK_RETENTION_DAYS);
        $this->changeConfiguration('FCS_SES_FEEDBACK_RETENTION_DAYS', 1);
        $this->assertEquals(SesEventsTable::MIN_FEEDBACK_RETENTION_DAYS, SesEventsTable::getFeedbackRetentionDays());
    }

    public function testEventsOfSuppressedOrBouncedAddressesAreKept(): void
    {
        $this->getTableLocator()->get('NewsletterSuppressions')->suppress('gesperrt@example.test', NewsletterSuppressionsTable::REASON_BOUNCE);
        $this->createSubscriber('unzustellbar@example.test', NewsletterSubscriber::STATUS_BOUNCED);
        $this->createSubscriber('aktiv@example.test', NewsletterSubscriber::STATUS_ACTIVE);

        $suppressedBounce = $this->addEvent(SesEventsTable::TYPE_BOUNCE_PERMANENT, 'gesperrt@example.test', DateTime::now()->subDays(60));
        $bouncedComplaint = $this->addEvent(SesEventsTable::TYPE_COMPLAINT, 'unzustellbar@example.test', DateTime::now()->subDays(60));
        $activeBounce = $this->addEvent(SesEventsTable::TYPE_BOUNCE_PERMANENT, 'aktiv@example.test', DateTime::now()->subDays(60));
        // Reject hat keine Wirkung auf die Sperre und läuft auch bei gesperrten Adressen ab
        $suppressedReject = $this->addEvent(SesEventsTable::TYPE_REJECT, 'gesperrt@example.test', DateTime::now()->subDays(60));

        $this->exec('cleanup_mail_logs');
        $this->assertExitSuccess();

        $this->assertTrue($this->exists($suppressedBounce));
        $this->assertTrue($this->exists($bouncedComplaint));
        $this->assertFalse($this->exists($activeBounce));
        $this->assertFalse($this->exists($suppressedReject));
        // Sperre unverändert
        $this->assertTrue($this->getTableLocator()->get('NewsletterSuppressions')->isSuppressed('gesperrt@example.test'));

        // nach dem Entsperren läuft die Meldung regulär ab
        $this->getTableLocator()->get('NewsletterSuppressions')->remove('gesperrt@example.test');
        $this->getTableLocator()->get('SesEvents')->purgeExpired();
        $this->assertFalse($this->exists($suppressedBounce));
    }

}
