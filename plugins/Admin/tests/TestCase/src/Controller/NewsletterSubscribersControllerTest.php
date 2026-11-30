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

    private function createSubscriber(string $email): int
    {
        $table = $this->getTableLocator()->get('NewsletterSubscribers');
        $subscriber = $table->newEntity([
            'email' => $email,
            'status' => NewsletterSubscriber::STATUS_ACTIVE,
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
