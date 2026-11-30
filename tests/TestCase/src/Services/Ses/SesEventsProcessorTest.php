<?php
declare(strict_types=1);

namespace App\Test\TestCase\src\Services\Ses;

use App\Model\Table\NewsletterSuppressionsTable;
use App\Model\Table\SesEventsTable;
use App\Services\Ses\SesEventProcessor;
use App\Test\TestCase\AppCakeTestCase;
use Cake\I18n\DateTime;

/**
 * Verarbeitung von Bounce- und Complaint-Meldungen (ohne Signaturpruefung, die liegt in SnsMessageVerifierTest).
 */
class SesEventsProcessorTest extends AppCakeTestCase
{

    public function setUp(): void
    {
        parent::setUp();
        // eigene Tabellen sind nicht in den Fixtures, daher vor jedem Test leeren
        $connection = $this->getTableLocator()->get('SesEvents')->getConnection();
        $connection->execute('DELETE FROM fcs_ses_events');
        $connection->execute('DELETE FROM fcs_newsletter_suppressions');
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, string>
     */
    private function snsNotification(string $messageId, array $payload): array
    {
        return [
            'Type' => 'Notification',
            'MessageId' => $messageId,
            'Message' => json_encode($payload),
        ];
    }

    private function bounce(string $bounceType, array $emails): array
    {
        return [
            'notificationType' => 'Bounce',
            'bounce' => [
                'bounceType' => $bounceType,
                'bouncedRecipients' => array_map(fn (string $e): array => ['emailAddress' => $e], $emails),
            ],
        ];
    }

    private function complaint(array $emails): array
    {
        return [
            'notificationType' => 'Complaint',
            'complaint' => [
                'complainedRecipients' => array_map(fn (string $e): array => ['emailAddress' => $e], $emails),
            ],
        ];
    }

    private function suppressionEmails(): array
    {
        return $this->getTableLocator()->get('NewsletterSuppressions')->find()
            ->select(['email', 'reason'])->orderBy(['email' => 'ASC'])->disableHydration()->all()->toList();
    }

    public function testPermanentBounceIsRecordedAndSuppressedForEachRecipient(): void
    {
        $result = (new SesEventProcessor())->process($this->snsNotification('msg-bounce-1', $this->bounce('Permanent', [
            'Harte.Bounce@Example.test',
            'zweiter@example.test',
        ])));

        $this->assertEquals('processed', $result['status']);
        $this->assertEquals(2, $result['recorded']);
        $this->assertEquals(2, $result['suppressed']);
        $events = $this->getTableLocator()->get('SesEvents')->find()->orderBy(['email' => 'ASC'])->all()->toList();
        $this->assertEquals([SesEventsTable::TYPE_BOUNCE_PERMANENT, SesEventsTable::TYPE_BOUNCE_PERMANENT], [$events[0]->type, $events[1]->type]);
        $this->assertEquals('harte.bounce@example.test', $events[0]->email);
        $this->assertEquals('msg-bounce-1', $events[0]->raw_message_id);

        $this->assertEquals([
            ['email' => 'harte.bounce@example.test', 'reason' => NewsletterSuppressionsTable::REASON_BOUNCE],
            ['email' => 'zweiter@example.test', 'reason' => NewsletterSuppressionsTable::REASON_BOUNCE],
        ], $this->suppressionEmails());
    }

    public function testTransientBounceIsOnlyRecorded(): void
    {
        $result = (new SesEventProcessor())->process($this->snsNotification('msg-transient-1', $this->bounce('Transient', [
            'postfach.voll@example.test',
        ])));

        $this->assertEquals(1, $result['recorded']);
        $this->assertEquals(0, $result['suppressed']);
        $this->assertEquals(SesEventsTable::TYPE_BOUNCE_TRANSIENT, $this->getTableLocator()->get('SesEvents')->find()->firstOrFail()->type);
        $this->assertEmpty($this->suppressionEmails());
    }

    public function testComplaintIsRecordedAndSuppressed(): void
    {
        $result = (new SesEventProcessor())->process($this->snsNotification('msg-complaint-1', $this->complaint([
            'beschwerde@example.test',
        ])));

        $this->assertEquals('processed', $result['status']);
        $this->assertEquals(1, $result['suppressed']);
        $this->assertEquals(SesEventsTable::TYPE_COMPLAINT, $this->getTableLocator()->get('SesEvents')->find()->firstOrFail()->type);
        $this->assertEquals([
            ['email' => 'beschwerde@example.test', 'reason' => NewsletterSuppressionsTable::REASON_COMPLAINT],
        ], $this->suppressionEmails());
    }

    public function testSameMessageIdIsProcessedOnlyOnce(): void
    {
        $processor = new SesEventProcessor();
        $message = $this->snsNotification('msg-dup-1', $this->bounce('Permanent', ['doppelt@example.test']));
        $this->assertEquals('processed', $processor->process($message)['status']);
        $second = $processor->process($message);

        $this->assertEquals('duplicate', $second['status']);
        $this->assertEquals(0, $second['recorded']);
        $this->assertEquals(1, $this->getTableLocator()->get('SesEvents')->find()->count());
    }

    public function testDeliveryAndOtherNotificationsAreIgnored(): void
    {
        $processor = new SesEventProcessor();
        $delivery = $processor->process($this->snsNotification('msg-delivery-1', [
            'notificationType' => 'Delivery',
            'delivery' => ['recipients' => ['zugestellt@example.test']],
        ]));
        $this->assertEquals('ignored', $delivery['status']);
        $this->assertEquals(0, $this->getTableLocator()->get('SesEvents')->find()->count());
        $this->assertEmpty($this->suppressionEmails());
    }

    public function testInvalidAddressesAreSkipped(): void
    {
        $result = (new SesEventProcessor())->process($this->snsNotification('msg-invalid-1', $this->bounce('Permanent', [
            'kein-mail-adresse',
            'gueltig@example.test',
        ])));

        $this->assertEquals(1, $result['recorded']);
        $this->assertEquals([
            ['email' => 'gueltig@example.test', 'reason' => NewsletterSuppressionsTable::REASON_BOUNCE],
        ], $this->suppressionEmails());
    }

    public function testRepeatedBounceKeepsSingleSuppressionRow(): void
    {
        $processor = new SesEventProcessor();
        $processor->process($this->snsNotification('msg-a', $this->bounce('Permanent', ['mehrfach@example.test'])));
        $processor->process($this->snsNotification('msg-b', $this->complaint(['mehrfach@example.test'])));

        $this->assertCount(1, $this->suppressionEmails());
        $this->assertEquals(2, $this->getTableLocator()->get('SesEvents')->find()->count());
    }

    public function testSoftBounceThresholdAndWindowAreConstants(): void
    {
        $this->assertSame(3, SesEventProcessor::SOFT_BOUNCE_THRESHOLD);
        $this->assertSame(7, SesEventProcessor::SOFT_BOUNCE_WINDOW_DAYS);
    }

    public function testTwoTransientBouncesDoNotSuppress(): void
    {
        $processor = new SesEventProcessor();
        $processor->process($this->snsNotification('soft-1', $this->bounce('Transient', ['serie@example.test'])));
        $processor->process($this->snsNotification('soft-2', $this->bounce('Transient', ['serie@example.test'])));

        $this->assertEquals(2, $this->getTableLocator()->get('SesEvents')->find()->count());
        $this->assertEmpty($this->suppressionEmails());
    }

    public function testThirdTransientBounceWithinWindowSuppressesWithSeriesReason(): void
    {
        $processor = new SesEventProcessor();
        foreach (['soft-1', 'soft-2', 'soft-3'] as $messageId) {
            $processor->process($this->snsNotification($messageId, $this->bounce('Transient', ['serie@example.test'])));
        }

        $this->assertEquals([
            ['email' => 'serie@example.test', 'reason' => NewsletterSuppressionsTable::REASON_TRANSIENT_SERIES],
        ], $this->suppressionEmails());
        $this->assertEquals('Transient-Serie', NewsletterSuppressionsTable::reasonLabel(NewsletterSuppressionsTable::REASON_TRANSIENT_SERIES));
    }

    public function testTransientBouncesOutsideWindowDoNotCount(): void
    {
        // zwei alte Meldungen, deutlich ausserhalb des Fensters
        $eventsTable = $this->getTableLocator()->get('SesEvents');
        $old = DateTime::now()->subDays(SesEventProcessor::SOFT_BOUNCE_WINDOW_DAYS + 1);
        foreach (['alt-1', 'alt-2'] as $messageId) {
            $eventsTable->saveOrFail($eventsTable->newEntity([
                'type' => SesEventsTable::TYPE_BOUNCE_TRANSIENT,
                'email' => 'langsam@example.test',
                'raw_message_id' => $messageId,
                'created' => $old,
            ]));
        }

        // eine neue Meldung: nur sie liegt im Fenster, also keine Sperre
        (new SesEventProcessor())->process($this->snsNotification('neu-1', $this->bounce('Transient', ['langsam@example.test'])));
        $this->assertEmpty($this->suppressionEmails());
    }

    public function testFiveTransientBouncesWithinWindowStillOnlySuppressOnce(): void
    {
        $processor = new SesEventProcessor();
        foreach (range(1, 5) as $i) {
            $processor->process($this->snsNotification('mehr-' . $i, $this->bounce('Transient', ['oft@example.test'])));
        }
        $this->assertCount(1, $this->suppressionEmails());
        $this->assertEquals(5, $this->getTableLocator()->get('SesEvents')->find()->count());
    }
}
