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
use App\Services\Ses\SesEventProcessor;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use App\Test\TestCase\Traits\LoginTrait;

/**
 * Seite "Rückmeldungen": Meldungen ohne Mailtyp (kein SES-Tag) werden ohne PHP-Deprecation angezeigt.
 */
class NewsletterSesEventsControllerTest extends AppCakeTestCase
{

    use AppIntegrationTestTrait;
    use LoginTrait;

    private function processBounce(string $snsMessageId, string $email, ?string $mailType): void
    {
        $mail = ['messageId' => 'ses-' . $snsMessageId];
        if ($mailType !== null) {
            $mail['tags'] = ['mail_type' => [$mailType]];
        }
        (new SesEventProcessor())->process([
            'Type' => 'Notification',
            'MessageId' => $snsMessageId,
            'Message' => json_encode([
                'notificationType' => 'Bounce',
                'mail' => $mail,
                'bounce' => [
                    'bounceType' => 'Permanent',
                    'bounceSubType' => 'General',
                    'timestamp' => '2026-12-06T09:00:05.000Z',
                    'bouncedRecipients' => [['emailAddress' => $email]],
                ],
            ]),
        ]);
    }

    public function testEventWithoutMailTypeRendersWithoutDeprecation(): void
    {
        $this->getTableLocator()->get('SesEvents')->getConnection()->execute('DELETE FROM fcs_ses_events');
        $this->processBounce('sns-ohne-typ', 'ohne-typ@example.test', null);
        $this->processBounce('sns-newsletter', 'newsletter@example.test', 'newsletter');
        $event = $this->getTableLocator()->get('SesEvents')->find()->where(['email' => 'ohne-typ@example.test'])->firstOrFail();
        $this->assertNull($event->mail_type);

        $this->loginAsAdmin();
        $deprecations = [];
        set_error_handler(function (int $errno, string $errstr) use (&$deprecations): bool {
            $deprecations[] = $errstr;
            return true;
        }, E_DEPRECATED | E_USER_DEPRECATED);
        try {
            $this->get('/admin/newsletter-ses-events');
        } finally {
            restore_error_handler();
        }
        $this->assertResponseOk();
        $this->assertSame([], $deprecations);
        $this->assertResponseNotContains('array offset');
        $this->assertResponseContains('ohne-typ@example.test');
        $this->assertResponseContains('nicht markiert');
        $this->assertResponseContains('newsletter@example.test');

        // Filter "nicht markiert" zeigt nur die Meldung ohne Mailtyp
        $this->get('/admin/newsletter-ses-events?mail_type=' . urlencode($this->unmarkedFilterValue()));
        $this->assertResponseOk();
        $this->assertResponseContains('ohne-typ@example.test');
        $this->assertResponseNotContains('newsletter@example.test');
    }

    private function unmarkedFilterValue(): string
    {
        $constant = new ReflectionClassConstant(\Admin\Controller\NewsletterSesEventsController::class, 'MAIL_TYPE_UNMARKED');
        return (string)$constant->getValue();
    }

}
