<?php
declare(strict_types=1);

use App\Services\Newsletter\NewsletterCaptchaService;
use App\Test\TestCase\AppCakeTestCase;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * ALTCHA (Challenge Version 1, SHA-256) ohne externe Dienste.
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class NewsletterCaptchaServiceTest extends AppCakeTestCase
{

    public function testChallengeHasAltchaFormat(): void
    {
        $challenge = NewsletterCaptchaService::createChallenge(1000, 1_900_000_000, 42);
        $this->assertSame('SHA-256', $challenge['algorithm']);
        $this->assertSame(1000, $challenge['maxnumber']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{24}\?expires=1900000000$/', $challenge['salt']);
        $this->assertSame(hash('sha256', $challenge['salt'] . '42'), $challenge['challenge']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $challenge['signature']);
        $this->assertTrue(NewsletterCaptchaService::isEnabled());
        $this->assertSame(NewsletterCaptchaService::DEFAULT_MAX_NUMBER, NewsletterCaptchaService::getMaxNumber());
    }

    public function testSolvedChallengeIsAcceptedOnlyOnce(): void
    {
        $service = new NewsletterCaptchaService();
        $payload = NewsletterCaptchaService::solve(NewsletterCaptchaService::createChallenge(200));
        $this->assertNotNull($payload);
        $this->assertSame(NewsletterCaptchaService::RESULT_OK, $service->verify($payload));
        $this->assertSame(NewsletterCaptchaService::RESULT_REPLAYED, $service->verify($payload));
    }

    public function testMissingTamperedAndExpiredPayloadsAreRejected(): void
    {
        $service = new NewsletterCaptchaService();
        $this->assertSame(NewsletterCaptchaService::RESULT_MISSING, $service->verify(''));
        $this->assertSame(NewsletterCaptchaService::RESULT_MISSING, $service->verify(null));
        $this->assertSame(NewsletterCaptchaService::RESULT_INVALID, $service->verify('kein base64 {'));
        $this->assertSame(NewsletterCaptchaService::RESULT_INVALID, $service->verify(base64_encode('{"a":1}')));

        $challenge = NewsletterCaptchaService::createChallenge(100, time() + 600, 7);
        $data = json_decode((string)base64_decode((string)NewsletterCaptchaService::solve($challenge)), true);

        // falsche Zahl
        $wrong = $data;
        $wrong['number'] = 8;
        $this->assertSame(NewsletterCaptchaService::RESULT_INVALID, $service->verify(base64_encode((string)json_encode($wrong))));

        // selbst erzeugte Challenge ohne gültige Signatur
        $forged = $data;
        $forged['salt'] = 'abc?expires=' . (time() + 600);
        $forged['number'] = 1;
        $forged['challenge'] = hash('sha256', $forged['salt'] . '1');
        $this->assertSame(NewsletterCaptchaService::RESULT_INVALID, $service->verify(base64_encode((string)json_encode($forged))));

        // Ablaufzeit im Salt verändert => Challenge passt nicht mehr
        $later = $data;
        $later['salt'] = preg_replace('/expires=\d+/', 'expires=' . (time() + 99999), $data['salt']);
        $this->assertSame(NewsletterCaptchaService::RESULT_INVALID, $service->verify(base64_encode((string)json_encode($later))));

        // anderer Algorithmus
        $algo = $data;
        $algo['algorithm'] = 'SHA-1';
        $this->assertSame(NewsletterCaptchaService::RESULT_INVALID, $service->verify(base64_encode((string)json_encode($algo))));

        // abgelaufen
        $expired = NewsletterCaptchaService::solve(NewsletterCaptchaService::createChallenge(100, time() - 1));
        $this->assertSame(NewsletterCaptchaService::RESULT_EXPIRED, $service->verify($expired));

        // die unveränderte Lösung bleibt gültig
        $this->assertSame(NewsletterCaptchaService::RESULT_OK, $service->verify(base64_encode((string)json_encode($data))));
    }

}
