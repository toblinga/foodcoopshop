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
use App\Services\Newsletter\NewsletterEditorService;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use App\Test\TestCase\Traits\LoginTrait;

/**
 * HTML-Download (Server statt Blob im Browser) und automatischer Vorschautext im Editor.
 */
class NewsletterCampaignsControllerTest extends AppCakeTestCase
{

    use AppIntegrationTestTrait;
    use LoginTrait;

    private const HTML = '<!DOCTYPE html><html><head><title>Kürbis</title></head><body style="margin:0;">'
        . '<div><a href="{{webansicht_url}}">Diese Mail im Browser ansehen</a></div>'
        . '<p>Hallo {{first_name|liebe Mitglieder}}!</p>'
        . '<p>Diese Woche gibt es Kürbis, Käse und Brot vom Biohof. Am Freitag laden wir zur Verkostung in den Laden ein.</p>'
        . '<p><a href="{{unsubscribe_url}}">Abmelden</a></p></body></html>';

    private function createCampaign(string $preheader = ''): int
    {
        $table = $this->getTableLocator()->get('NewsletterCampaigns');
        $campaign = $table->newEntity([
            'subject' => 'Kürbiszeit & Käse am Freitag!',
            'preheader' => $preheader,
            'blocks' => json_encode(['format' => NewsletterEditorService::FORMAT, 'version' => 1, 'blocks' => [['id' => 'b1', 'type' => 'text', 'html' => '<p>x</p>']]]),
            'status' => 'draft',
        ]);
        $table->saveOrFail($campaign);
        $table->updateAll(['html_cache' => self::HTML], ['id' => $campaign->id]);
        return (int)$campaign->id;
    }

    private function downloadUrl(int $campaignId): string
    {
        return '/admin/newsletter-campaigns/download/' . $campaignId;
    }

    public function testDownloadDeliversRenderedHtmlAsFile(): void
    {
        $id = $this->createCampaign();
        $this->loginAsAdmin();
        $this->get($this->downloadUrl($id));
        $this->assertResponseOk();
        $this->assertHeader('Content-Type', 'text/html; charset=utf-8');
        $this->assertHeader('Content-Disposition', 'attachment; filename="newsletter-' . $id . '-kurbiszeit-kase-am-freitag.html"');
        $body = (string)$this->_response->getBody();
        $this->assertHeader('Content-Length', (string)strlen($body));
        // wie gespeichert bzw. verschickt: Platzhalter bleiben, automatischer Vorschautext ist drin
        $this->assertStringContainsString('{{unsubscribe_url}}', $body);
        $this->assertStringContainsString('<div data-preheader="1"', $body);
        $this->assertStringContainsString('Diese Woche gibt es Kürbis, Käse und Brot vom Biohof.', $body);
    }

    public function testDownloadAccess(): void
    {
        $id = $this->createCampaign();

        $this->get($this->downloadUrl($id));
        $this->assertRedirectContains($this->Slug->getLogin());

        $this->loginAsCustomer();
        $this->get($this->downloadUrl($id));
        $this->assertRedirectContains($this->Slug->getLogin());

        $this->loginAsSuperadmin();
        $this->get($this->downloadUrl($id));
        $this->assertResponseOk();
        $this->get($this->downloadUrl(999999));
        $this->assertResponseCode(404);
    }

    public function testDownloadOfEmptyEditorCampaignIsNotFound(): void
    {
        $id = $this->createCampaign();
        $this->getTableLocator()->get('NewsletterCampaigns')->updateAll(['html_cache' => null], ['id' => $id]);
        $this->loginAsAdmin();
        $this->get($this->downloadUrl($id));
        $this->assertResponseCode(404);
    }

    public function testEditorShowsAutomaticPreheader(): void
    {
        $id = $this->createCampaign();
        $this->loginAsAdmin();
        $this->get('/admin/newsletter-campaigns/edit/' . $id);
        $this->assertResponseOk();
        $this->assertResponseContains('"autoPreheader":"Diese Woche gibt es Kürbis, Käse und Brot vom Biohof.');
        $this->assertResponseContains('/admin/newsletter-campaigns/download/{id}');

        // Speichern liefert den aktuellen automatischen Text zurück
        $this->ajaxPost('/admin/newsletter-campaigns/save/' . $id, [
            'blocks' => json_encode(['format' => NewsletterEditorService::FORMAT, 'version' => 1, 'blocks' => [['id' => 'b1', 'type' => 'text', 'html' => '<p>x</p>']]]),
            'html' => str_replace('Diese Woche gibt es Kürbis', 'Heute gibt es Kürbis', self::HTML),
            'subject' => 'Kürbiszeit',
            'preheader' => '',
        ]);
        $this->assertResponseOk();
        $json = json_decode((string)$this->_response->getBody(), true);
        $this->assertTrue($json['ok']);
        $this->assertStringStartsWith('Heute gibt es Kürbis, Käse und Brot vom Biohof.', $json['autoPreheader']);
    }

}
