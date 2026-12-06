<?php
declare(strict_types=1);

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
 */
use App\Model\Entity\NewsletterSubscriber;
use App\Services\Ses\SesEventProcessor;
use App\Model\Table\NewsletterSuppressionsTable;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use App\Test\TestCase\Traits\LoginTrait;

/**
 * Sperrliste in der Abonnent:innen-Liste: Anzeige des Grunds und Entsperren pro Adresse.
 */
class NewsletterSubscribersControllerTest extends AppCakeTestCase
{

    use AppIntegrationTestTrait;
    use LoginTrait;

    public function setUp(): void
    {
        parent::setUp();
        $this->getTableLocator()->get('NewsletterSuppressions')->getConnection()->execute('DELETE FROM fcs_newsletter_suppressions');
    }

    private function createSubscriber(string $email, string $status = NewsletterSubscriber::STATUS_ACTIVE): int
    {
        $table = $this->getTableLocator()->get('NewsletterSubscribers');
        $subscriber = $table->newEntity([
            'email' => $email,
            'status' => $status,
            'token' => NewsletterSubscriber::generateToken(),
            'source' => NewsletterSubscriber::SOURCE_IMPORT,
        ]);
        $table->saveOrFail($subscriber);
        return (int)$subscriber->id;
    }

    private function suppress(string $email, string $reason): void
    {
        (new NewsletterSuppressionsTable())->suppress($email, $reason);
    }

    private function isSuppressed(string $email): bool
    {
        return $this->getTableLocator()->get('NewsletterSuppressions')->isSuppressed($email);
    }

    public function testSuppressedSubscriberShowsReasonAndReleaseAction(): void
    {
        $this->loginAsSuperadmin();
        $id = $this->createSubscriber('gesperrt-admin@example.test');
        $this->suppress('gesperrt-admin@example.test', NewsletterSuppressionsTable::REASON_BOUNCE);

        $this->get('/admin/newsletter-subscribers');
        $this->assertResponseOk();
        $this->assertResponseContains('Gesperrt (SES)');
        $this->assertResponseContains('Bounce permanent');
        $this->assertResponseContains('/admin/newsletter-subscribers/unsuppress/' . $id);
    }

    public function testTransientSeriesReasonIsShownWithLabel(): void
    {
        $this->loginAsSuperadmin();
        $this->createSubscriber('serie-admin@example.test');
        $this->suppress('serie-admin@example.test', NewsletterSuppressionsTable::REASON_TRANSIENT_SERIES);

        $this->get('/admin/newsletter-subscribers');
        $this->assertResponseContains('Transient-Serie');
    }

    public function testUnsuppressRemovesOnlyTheSelectedAddress(): void
    {
        $this->loginAsSuperadmin();
        $id = $this->createSubscriber('freigeben@example.test');
        $this->createSubscriber('bleibt@example.test');
        $this->suppress('freigeben@example.test', NewsletterSuppressionsTable::REASON_COMPLAINT);
        $this->suppress('bleibt@example.test', NewsletterSuppressionsTable::REASON_BOUNCE);

        $this->post('/admin/newsletter-subscribers/unsuppress/' . $id);
        $this->assertRedirect();
        $this->assertFalse($this->isSuppressed('freigeben@example.test'));
        $this->assertTrue($this->isSuppressed('bleibt@example.test'));
    }

    public function testUnsuppressWithoutSuppressionChangesNothing(): void
    {
        $this->loginAsSuperadmin();
        $id = $this->createSubscriber('nie-gesperrt@example.test');
        $this->post('/admin/newsletter-subscribers/unsuppress/' . $id);
        $this->assertRedirect();
        $this->assertFalse($this->isSuppressed('nie-gesperrt@example.test'));
    }

    private function addSesEvent(string $email, string $type = 'bounce_permanent'): void
    {
        $eventsTable = $this->getTableLocator()->get('SesEvents');
        $eventsTable->saveOrFail($eventsTable->newEntity([
            'type' => $type,
            'email' => $email,
            'raw_message_id' => 'test-' . $type . '-' . $email,
            'created' => \Cake\I18n\DateTime::now(),
        ]));
    }

    public function testUnsuppressKeepsBouncedStatusWithOnlyDeliveryEvent(): void
    {
        $this->loginAsSuperadmin();
        $id = $this->createSubscriber('nur-zugestellt@example.test', NewsletterSubscriber::STATUS_BOUNCED);
        $this->addSesEvent('nur-zugestellt@example.test', 'delivery');
        $this->suppress('nur-zugestellt@example.test', NewsletterSuppressionsTable::REASON_COMPLAINT);

        $this->post('/admin/newsletter-subscribers/unsuppress/' . $id);
        $this->assertRedirect();
        $subscriber = $this->getTableLocator()->get('NewsletterSubscribers')->get($id);
        $this->assertEquals(NewsletterSubscriber::STATUS_BOUNCED, $subscriber->status);
    }

    public function testUnsuppressStillWorksAfterSesEventCleanup(): void
    {
        $id = $this->createSubscriber('alt-bounced@example.test', NewsletterSubscriber::STATUS_BOUNCED);
        $this->addSesEvent('alt-bounced@example.test');
        $this->suppress('alt-bounced@example.test', NewsletterSuppressionsTable::REASON_BOUNCE);
        $eventsTable = $this->getTableLocator()->get('SesEvents');
        $eventsTable->updateAll(['created' => \Cake\I18n\DateTime::now()->subDays(90)], ['email' => 'alt-bounced@example.test']);

        // Aufräumen läuft über die Frist hinaus: Sperre und Meldung bleiben erhalten
        $this->exec('cleanup_mail_logs');
        $this->assertExitSuccess();
        $this->assertTrue($this->isSuppressed('alt-bounced@example.test'));
        $this->assertTrue($eventsTable->exists(['email' => 'alt-bounced@example.test']));

        // Seite "Rückmeldungen" zeigt nur die Frist (30 Tage) und weist darauf hin
        $this->loginAsSuperadmin();
        $this->get('/admin/newsletter-ses-events');
        $this->assertResponseOk();
        $this->assertResponseContains('Angezeigt werden die Rückmeldungen der letzten 30 Tage.');
        $this->assertResponseNotContains('alt-bounced@example.test');

        // Entsperren setzt den Status weiterhin zurück
        $this->post('/admin/newsletter-subscribers/unsuppress/' . $id);
        $this->assertRedirect();
        $subscriber = $this->getTableLocator()->get('NewsletterSubscribers')->get($id);
        $this->assertEquals(NewsletterSubscriber::STATUS_ACTIVE, $subscriber->status);
        $this->assertFalse($this->isSuppressed('alt-bounced@example.test'));

        // danach läuft die Meldung regulär ab
        $this->exec('cleanup_mail_logs');
        $this->assertFalse($eventsTable->exists(['email' => 'alt-bounced@example.test']));
    }

    public function testUnsuppressResetsBouncedSubscriberWithSesEvent(): void
    {
        $this->loginAsSuperadmin();
        $id = $this->createSubscriber('ses-bounced@example.test', NewsletterSubscriber::STATUS_BOUNCED);
        $this->addSesEvent('ses-bounced@example.test');
        $this->suppress('ses-bounced@example.test', NewsletterSuppressionsTable::REASON_BOUNCE);

        $this->post('/admin/newsletter-subscribers/unsuppress/' . $id);
        $this->assertRedirect();
        $subscriber = $this->getTableLocator()->get('NewsletterSubscribers')->get($id);
        $this->assertEquals(NewsletterSubscriber::STATUS_ACTIVE, $subscriber->status);
    }

    public function testUnsuppressKeepsBouncedStatusWithoutSesEvent(): void
    {
        $this->loginAsSuperadmin();
        $id = $this->createSubscriber('manuell-bounced@example.test', NewsletterSubscriber::STATUS_BOUNCED);
        $this->suppress('manuell-bounced@example.test', NewsletterSuppressionsTable::REASON_COMPLAINT);

        $this->post('/admin/newsletter-subscribers/unsuppress/' . $id);
        $this->assertRedirect();
        $subscriber = $this->getTableLocator()->get('NewsletterSubscribers')->get($id);
        $this->assertEquals(NewsletterSubscriber::STATUS_BOUNCED, $subscriber->status);
    }

    public function testSesBounceThenReleaseRestoresActiveStatus(): void
    {
        $this->loginAsSuperadmin();
        $id = $this->createSubscriber('ende-zu-ende@example.test');
        // echte SES-Meldung: Verarbeitung setzt Sperre und Status "unzustellbar"
        (new SesEventProcessor())->process([
            'MessageId' => 'admin-e2e-' . bin2hex(random_bytes(6)), // pro Lauf eindeutig, sonst Dublettenschutz
            'Message' => json_encode([
                'notificationType' => 'Bounce',
                'bounce' => ['bounceType' => 'Permanent', 'bouncedRecipients' => [['emailAddress' => 'ende-zu-ende@example.test']]],
            ]),
        ]);
        $this->assertEquals(NewsletterSubscriber::STATUS_BOUNCED, $this->getTableLocator()->get('NewsletterSubscribers')->get($id)->status);

        $this->post('/admin/newsletter-subscribers/unsuppress/' . $id);
        $this->assertRedirect();
        $this->assertFalse($this->isSuppressed('ende-zu-ende@example.test'));
        $this->assertEquals(NewsletterSubscriber::STATUS_ACTIVE, $this->getTableLocator()->get('NewsletterSubscribers')->get($id)->status);
    }

    public function testUnsuppressKeepsActiveSubscriberActive(): void
    {
        $this->loginAsSuperadmin();
        $id = $this->createSubscriber('aktiv-bleibt@example.test');
        $this->addSesEvent('aktiv-bleibt@example.test');
        $this->suppress('aktiv-bleibt@example.test', NewsletterSuppressionsTable::REASON_TRANSIENT_SERIES);

        $this->post('/admin/newsletter-subscribers/unsuppress/' . $id);
        $subscriber = $this->getTableLocator()->get('NewsletterSubscribers')->get($id);
        $this->assertEquals(NewsletterSubscriber::STATUS_ACTIVE, $subscriber->status);
    }

    public function testUnsuppressRequiresPost(): void
    {
        $this->loginAsSuperadmin();
        $id = $this->createSubscriber('nur-post@example.test');
        $this->suppress('nur-post@example.test', NewsletterSuppressionsTable::REASON_BOUNCE);

        $this->get('/admin/newsletter-subscribers/unsuppress/' . $id);
        $this->assertResponseCode(405);
        $this->assertTrue($this->isSuppressed('nur-post@example.test'));
    }
}
