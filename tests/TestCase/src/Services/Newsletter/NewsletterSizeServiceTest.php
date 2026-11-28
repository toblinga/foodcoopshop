<?php
declare(strict_types=1);

namespace App\Test\TestCase\src\Services\Newsletter;

use App\Application;
use App\Model\Entity\NewsletterCampaign;
use App\Services\Newsletter\NewsletterCampaignService;
use App\Services\Newsletter\NewsletterSizeService;
use App\Services\Newsletter\NewsletterTooLargeException;
use App\Test\TestCase\AppCakeTestCase;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Groesse der Newsletter-Mail: Berechnung (eingebettete vs. verlinkte Bilder, Textteil),
 * Stufen an den Grenzwerten und Verweigerung des Versands ab der Stop-Grenze.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class NewsletterSizeServiceTest extends AppCakeTestCase
{

    public function setUp(): void
    {
        parent::setUp();
        Application::registerGlobalListeners();
        $this->changeConfiguration('FCS_NEWSLETTER_ENABLED', 1);
    }

    public function testEmbeddedImageIsCountedFully(): void
    {
        $dataUri = 'data:image/png;base64,' . str_repeat('A', 3000);
        $html = '<p>Hallo</p><img src="' . $dataUri . '" alt="">';
        $size = (new NewsletterSizeService())->calculate($html, 'Hallo');

        $this->assertSame(strlen($html), $size['htmlBytes']);
        $this->assertSame(strlen($html) + strlen('Hallo') + NewsletterSizeService::OVERHEAD_BYTES, $size['bytes']);
        $this->assertSame(0, $size['linkedImageCount']);
        $this->assertSame([], $size['linkedImages']);
    }

    public function testLinkedImageIsNotCountedButListed(): void
    {
        $withoutImage = '<p>Hallo</p>';
        $withLinkedImage = '<p>Hallo</p><img src="https://img.example.test/bild.jpg" alt="">';
        $service = new NewsletterSizeService();

        $size = $service->calculate($withLinkedImage, 'Hallo');
        // Die Bilddatei selbst zaehlt nicht: nur der Tag-Text im HTML geht ein
        $this->assertSame(strlen($withLinkedImage) + strlen('Hallo') + NewsletterSizeService::OVERHEAD_BYTES, $size['bytes']);
        $this->assertSame(1, $size['linkedImageCount']);
        $this->assertSame(['https://img.example.test/bild.jpg'], $size['linkedImages']);
        $this->assertGreaterThan(
            $service->calculate($withoutImage, 'Hallo')['bytes'],
            $size['bytes'],
            'nur der Tag selbst wird gezaehlt, kein Bild',
        );
    }

    public function testFindLinkedImagesIgnoresDataUrisAndDeduplicates(): void
    {
        $html = '<img src="data:image/gif;base64,R0lGOD"><img src="https://img.example.test/a.png">'
            . '<img alt="x" src=\'https://img.example.test/a.png\'><img src="http://img.example.test/b.png">';
        $this->assertSame(
            ['https://img.example.test/a.png', 'http://img.example.test/b.png'],
            (new NewsletterSizeService())->findLinkedImages($html),
        );
    }

    public function testTextPartIsCounted(): void
    {
        $service = new NewsletterSizeService();
        $html = '<p>Inhalt</p>';
        $withoutText = $service->calculate($html, '');
        $withText = $service->calculate($html, str_repeat('t', 500));

        $this->assertSame(0, $withoutText['textBytes']);
        $this->assertSame(500, $withText['textBytes']);
        $this->assertSame($withoutText['bytes'] + 500, $withText['bytes']);
        $this->assertSame(NewsletterSizeService::OVERHEAD_BYTES, $withText['overheadBytes']);
    }

    public function testLevelAtAndAroundWarningAndStop(): void
    {
        $warningKb = 200;
        $stopKb = 500;
        $warning = $warningKb * 1024;
        $stop = $stopKb * 1024;

        $this->assertSame(NewsletterSizeService::LEVEL_OK, NewsletterSizeService::levelFor(0, $warningKb, $stopKb));
        $this->assertSame(NewsletterSizeService::LEVEL_OK, NewsletterSizeService::levelFor($warning - 1, $warningKb, $stopKb));
        $this->assertSame(NewsletterSizeService::LEVEL_WARNING, NewsletterSizeService::levelFor($warning, $warningKb, $stopKb));
        $this->assertSame(NewsletterSizeService::LEVEL_WARNING, NewsletterSizeService::levelFor($stop - 1, $warningKb, $stopKb));
        $this->assertSame(NewsletterSizeService::LEVEL_STOP, NewsletterSizeService::levelFor($stop, $warningKb, $stopKb));
        $this->assertSame(NewsletterSizeService::LEVEL_STOP, NewsletterSizeService::levelFor($stop + 1, $warningKb, $stopKb));
    }

    public function testThresholdsAreReadFromConfiguration(): void
    {
        $this->changeConfiguration('FCS_NEWSLETTER_SIZE_WARNING_KB', 10);
        $this->changeConfiguration('FCS_NEWSLETTER_SIZE_STOP_KB', 20);
        $this->assertSame(['warningKb' => 10, 'stopKb' => 20], NewsletterSizeService::getThresholds());

        // Gesamtgroesse genau an der Warnung: 10 KB = 10240 Bytes (HTML 3+n+4, Text 1, Overhead 2048)
        $html = '<p>' . str_repeat('x', 10240 - NewsletterSizeService::OVERHEAD_BYTES - 7 - 1) . '</p>';
        $size = (new NewsletterSizeService())->calculate($html, 'x');
        $this->assertSame(10240, $size['bytes']);
        $this->assertSame(NewsletterSizeService::LEVEL_WARNING, $size['level']);
    }

    public function testStartIsRefusedAtOrAboveStopAndCampaignStaysUnchanged(): void
    {
        $this->changeConfiguration('FCS_NEWSLETTER_SIZE_WARNING_KB', 1);
        $this->changeConfiguration('FCS_NEWSLETTER_SIZE_STOP_KB', 3);

        $service = new NewsletterCampaignService();
        $campaign = $service->create([
            'subject' => 'Zu grosse Ausgabe',
            'blocks' => [
                ['type' => 'text', 'html' => '<p>' . str_repeat('Lorem ipsum dolor sit amet ', 150) . '</p>'],
            ],
        ]);

        $thrown = null;
        try {
            $service->start($campaign);
        } catch (NewsletterTooLargeException $e) {
            $thrown = $e;
        }
        $this->assertNotNull($thrown, 'Versand muss ab der Stop-Grenze verweigert werden');
        $this->assertStringContainsString('Zu groß zum Versenden', $thrown->getMessage());

        $fresh = $service->get($campaign->id);
        $this->assertSame(NewsletterCampaign::STATUS_DRAFT, $fresh->status);
        $this->assertSame('', (string)$fresh->html_cache, 'gespeicherte Kampagne bleibt bei Verweigerung unveraendert');
        $this->assertNull($fresh->started_at);
        $this->assertSame(0, $this->getTableLocator()->get('NewsletterCampaignRecipients')->find()
            ->where(['campaign_id' => $campaign->id])
            ->count());
    }

    public function testMeasureUsesUnsavedHtmlWhenGiven(): void
    {
        $service = new NewsletterCampaignService();
        $campaign = $service->create([
            'subject' => 'Groesse',
            'blocks' => [['type' => 'text', 'html' => '<p>kurz</p>']],
        ]);
        $small = (new NewsletterSizeService())->measure($campaign, '<p>{{unsubscribe_url}}</p>');
        $large = (new NewsletterSizeService())->measure($campaign, '<p>{{unsubscribe_url}}</p>' . str_repeat('<p>mehr</p>', 500));
        $this->assertGreaterThan($small['bytes'], $large['bytes']);
        $this->assertSame(NewsletterSizeService::OVERHEAD_BYTES, $small['overheadBytes']);
    }

}
