<?php
declare(strict_types=1);

namespace App\Test\TestCase\src\Services\Ses;

use App\Model\Entity\NewsletterSubscriber;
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

    /**
     * @param list<string> $emails
     * @return array<string, mixed>
     */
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

    /**
     * @param list<string> $emails
     * @return array<string, mixed>
     */
    private function complaint(array $emails): array
    {
        return [
            'notificationType' => 'Complaint',
            'complaint' => [
                'complainedRecipients' => array_map(fn (string $e): array => ['emailAddress' => $e], $emails),
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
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

    public function testOpenAndClickNotificationsAreIgnored(): void
    {
        $processor = new SesEventProcessor();
        foreach (['Open', 'Click', 'Send'] as $i => $eventType) {
            $result = $processor->process($this->snsNotification('msg-other-' . $i, [
                'eventType' => $eventType,
                'mail' => ['messageId' => 'ses-other-' . $i, 'destination' => ['jemand@example.test']],
            ]));
            $this->assertEquals('ignored', $result['status']);
        }
        $this->assertEquals(0, $this->getTableLocator()->get('SesEvents')->find()->count());
        $this->assertEmpty($this->suppressionEmails());
    }

    public function testDeliveryRejectAndDelayAreRecordedWithoutSuppression(): void
    {
        $this->createSubscriber('zugestellt@example.test');
        $processor = new SesEventProcessor();

        $delivery = $processor->process($this->snsNotification('msg-delivery-1', [
            'eventType' => 'Delivery',
            'mail' => ['messageId' => 'ses-mail-1', 'timestamp' => '2026-12-06T09:00:00.000Z', 'tags' => ['mail_type' => ['newsletter']]],
            'delivery' => ['timestamp' => '2026-12-06T09:00:02.000Z', 'recipients' => ['Zugestellt@example.test'], 'smtpResponse' => '250 2.0.0 OK'],
        ]));
        $reject = $processor->process($this->snsNotification('msg-reject-1', [
            'eventType' => 'Reject',
            'mail' => ['messageId' => 'ses-mail-2', 'timestamp' => '2026-12-06T09:05:00.000Z', 'destination' => ['abgelehnt@example.test']],
            'reject' => ['reason' => 'Bad content'],
        ]));
        $delay = $processor->process($this->snsNotification('msg-delay-1', [
            'eventType' => 'DeliveryDelay',
            'mail' => ['messageId' => 'ses-mail-3'],
            'deliveryDelay' => [
                'timestamp' => '2026-12-06T09:10:00.000Z',
                'delayType' => 'MailboxFull',
                'delayedRecipients' => [['emailAddress' => 'voll@example.test', 'diagnosticCode' => '452 4.2.2 Mailbox full']],
            ],
        ]));

        $this->assertEquals(['processed', 'processed', 'processed'], [$delivery['status'], $reject['status'], $delay['status']]);
        $this->assertEquals(0, $delivery['suppressed'] + $reject['suppressed'] + $delay['suppressed']);
        $this->assertEmpty($this->suppressionEmails());
        $subscriber = $this->getTableLocator()->get('NewsletterSubscribers')->find()->where(['email' => 'zugestellt@example.test'])->firstOrFail();
        $this->assertEquals(NewsletterSubscriber::STATUS_ACTIVE, $subscriber->status);

        $events = $this->getTableLocator()->get('SesEvents')->find()->orderBy(['id' => 'ASC'])->all()->toList();
        $this->assertCount(3, $events);
        $this->assertEquals([SesEventsTable::TYPE_DELIVERY, 'zugestellt@example.test', 'ses-mail-1', 'newsletter', '250 2.0.0 OK'], [$events[0]->type, $events[0]->email, $events[0]->ses_message_id, $events[0]->mail_type, $events[0]->diagnostic]);
        $this->assertEquals('2026-12-06 09:00:02', $events[0]->event_at->setTimezone('UTC')->format('Y-m-d H:i:s'));
        $this->assertEquals([SesEventsTable::TYPE_REJECT, 'abgelehnt@example.test', 'ses-mail-2', 'Bad content'], [$events[1]->type, $events[1]->email, $events[1]->ses_message_id, $events[1]->diagnostic]);
        $this->assertEquals([SesEventsTable::TYPE_DELIVERY_DELAY, 'voll@example.test', 'ses-mail-3', 'MailboxFull', '452 4.2.2 Mailbox full'], [$events[2]->type, $events[2]->email, $events[2]->ses_message_id, $events[2]->sub_type, $events[2]->diagnostic]);
    }

    public function testBounceStoresSesMessageIdSubTypeAndDiagnostic(): void
    {
        (new SesEventProcessor())->process($this->snsNotification('msg-bounce-details', [
            'notificationType' => 'Bounce',
            'mail' => ['messageId' => '0100018c-abc-000000'],
            'bounce' => [
                'bounceType' => 'Permanent',
                'bounceSubType' => 'NoEmail',
                'timestamp' => '2026-12-06T08:00:00.000Z',
                'bouncedRecipients' => [['emailAddress' => 'weg@example.test', 'diagnosticCode' => 'smtp; 550 5.1.1 user unknown']],
            ],
        ]));
        $event = $this->getTableLocator()->get('SesEvents')->find()->firstOrFail();
        $this->assertEquals(SesEventsTable::TYPE_BOUNCE_PERMANENT, $event->type);
        $this->assertEquals('0100018c-abc-000000', $event->ses_message_id);
        $this->assertEquals('NoEmail', $event->sub_type);
        $this->assertEquals('smtp; 550 5.1.1 user unknown', $event->diagnostic);
        $this->assertNotNull($event->event_at);
        // Sperrliste wie bisher
        $this->assertEquals([['email' => 'weg@example.test', 'reason' => NewsletterSuppressionsTable::REASON_BOUNCE]], $this->suppressionEmails());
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

    private function createSubscriber(string $email, string $status = NewsletterSubscriber::STATUS_ACTIVE): void
    {
        $table = $this->getTableLocator()->get('NewsletterSubscribers');
        $table->saveOrFail($table->newEntity([
            'email' => $email,
            'status' => $status,
            'token' => NewsletterSubscriber::generateToken(),
            'source' => NewsletterSubscriber::SOURCE_IMPORT,
        ]));
    }

    private function subscriberStatus(string $email): ?string
    {
        $subscriber = $this->getTableLocator()->get('NewsletterSubscribers')->find()->where(['email' => $email])->first();
        return $subscriber === null ? null : (string)$subscriber->status;
    }

    public function testPermanentBounceSetsSubscriberToBounced(): void
    {
        $this->createSubscriber('status-bounce@example.test');
        (new SesEventProcessor())->process($this->snsNotification('status-1', $this->bounce('Permanent', ['status-bounce@example.test'])));
        $this->assertEquals(NewsletterSubscriber::STATUS_BOUNCED, $this->subscriberStatus('status-bounce@example.test'));
    }

    public function testComplaintSetsSubscriberToBounced(): void
    {
        $this->createSubscriber('status-complaint@example.test');
        (new SesEventProcessor())->process($this->snsNotification('status-2', $this->complaint(['status-complaint@example.test'])));
        $this->assertEquals(NewsletterSubscriber::STATUS_BOUNCED, $this->subscriberStatus('status-complaint@example.test'));
    }

    public function testTransientSeriesSetsSubscriberToBounced(): void
    {
        $this->createSubscriber('status-serie@example.test');
        $processor = new SesEventProcessor();
        foreach (['status-s1', 'status-s2', 'status-s3'] as $messageId) {
            $processor->process($this->snsNotification($messageId, $this->bounce('Transient', ['status-serie@example.test'])));
        }
        $this->assertEquals(NewsletterSubscriber::STATUS_BOUNCED, $this->subscriberStatus('status-serie@example.test'));
    }

    public function testTransientBelowThresholdKeepsSubscriberActive(): void
    {
        $this->createSubscriber('status-unter@example.test');
        $processor = new SesEventProcessor();
        $processor->process($this->snsNotification('status-u1', $this->bounce('Transient', ['status-unter@example.test'])));
        $processor->process($this->snsNotification('status-u2', $this->bounce('Transient', ['status-unter@example.test'])));
        $this->assertEquals(NewsletterSubscriber::STATUS_ACTIVE, $this->subscriberStatus('status-unter@example.test'));
    }

    public function testUnsubscribedStatusIsNotOverwrittenButSuppressionIsStillSet(): void
    {
        $this->createSubscriber('status-abgemeldet@example.test', NewsletterSubscriber::STATUS_UNSUBSCRIBED);
        (new SesEventProcessor())->process($this->snsNotification('status-ab', $this->bounce('Permanent', ['status-abgemeldet@example.test'])));
        $this->assertEquals(NewsletterSubscriber::STATUS_UNSUBSCRIBED, $this->subscriberStatus('status-abgemeldet@example.test'));
        $this->assertEquals([
            ['email' => 'status-abgemeldet@example.test', 'reason' => NewsletterSuppressionsTable::REASON_BOUNCE],
        ], $this->suppressionEmails());
    }

    public function testUnknownAddressGetsSuppressionButNoSubscriber(): void
    {
        (new SesEventProcessor())->process($this->snsNotification('status-unbekannt', $this->bounce('Permanent', ['niemand-status@example.test'])));
        $this->assertNull($this->subscriberStatus('niemand-status@example.test'));
        $this->assertEquals([
            ['email' => 'niemand-status@example.test', 'reason' => NewsletterSuppressionsTable::REASON_BOUNCE],
        ], $this->suppressionEmails());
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
