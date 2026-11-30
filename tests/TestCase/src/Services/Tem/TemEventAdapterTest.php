<?php
declare(strict_types=1);

namespace App\Test\TestCase\src\Services\Tem;

use App\Services\Tem\TemEventAdapter;
use PHPUnit\Framework\TestCase;

/**
 * Übersetzung der Scaleway-TEM-Ereignisse in das interne SNS-Format (ohne Datenbank).
 */
class TemEventAdapterTest extends TestCase
{

    private function translate(array $event): ?array
    {
        $raw = (string)json_encode($event);
        $result = (new TemEventAdapter())->toSnsMessage($event, $raw);
        if ($result === null) {
            return null;
        }
        $this->assertStringStartsWith('tem-', $result['MessageId']);
        return ['MessageId' => $result['MessageId'], 'payload' => json_decode($result['Message'], true)];
    }

    public function testHardBounceBecomesPermanentBounce(): void
    {
        $result = $this->translate(['type' => 'email_dropped', 'email_to' => 'Test.Person@example.test']);
        $this->assertEquals('Bounce', $result['payload']['notificationType']);
        $this->assertEquals('Permanent', $result['payload']['bounce']['bounceType']);
        $this->assertEquals([['emailAddress' => 'test.person@example.test']], $result['payload']['bounce']['bouncedRecipients']);
    }

    public function testSoftBounceBecomesTransientBounce(): void
    {
        $result = $this->translate(['type' => 'email_deferred', 'email_to' => 'soft@example.test']);
        $this->assertEquals('Transient', $result['payload']['bounce']['bounceType']);
    }

    public function testSpamBecomesComplaint(): void
    {
        $result = $this->translate(['type' => 'email_spam', 'email_to' => 'spam@example.test']);
        $this->assertEquals('Complaint', $result['payload']['notificationType']);
        $this->assertEquals([['emailAddress' => 'spam@example.test']], $result['payload']['complaint']['complainedRecipients']);
    }

    public function testRecipientListIsDeduplicated(): void
    {
        $result = $this->translate(['type' => 'email_dropped', 'email_to' => ['a@example.test', 'A@example.test', 'b@example.test']]);
        $this->assertCount(2, $result['payload']['bounce']['bouncedRecipients']);
    }

    public function testOtherEventsAreIgnored(): void
    {
        $this->assertNull($this->translate(['type' => 'email_processed', 'email_to' => 'ok@example.test']));
        $this->assertNull($this->translate(['type' => 'email_dropped', 'email_to' => 'kein-gueltige-adresse']));
        $this->assertNull($this->translate(['type' => 'email_dropped']));
    }

    public function testSameBodyGivesSameMessageId(): void
    {
        $event = ['type' => 'email_dropped', 'email_to' => 'x@example.test'];
        $raw = (string)json_encode($event);
        $adapter = new TemEventAdapter();
        $this->assertEquals($adapter->toSnsMessage($event, $raw)['MessageId'], $adapter->toSnsMessage($event, $raw)['MessageId']);
    }

}
