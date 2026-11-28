<?php
declare(strict_types=1);

namespace App\Services\Newsletter;

use App\Model\Entity\NewsletterCampaign;
use App\Model\Entity\NewsletterSubscriber;
use App\Services\MailTransportService;
use Cake\Core\Configure;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Groesse einer Newsletter-Mail in Bytes (Amazon SES rechnet das Datenvolumen ab).
 *
 * Gezaehlt wird die Nachricht, so wie sie verschickt wird:
 *  - HTML-Teil (personalisiert) mit allen eingebetteten Bildern (data:-URIs stehen im HTML, werden also vollstaendig gezaehlt)
 *  - Textteil (multipart/alternative)
 *  - pauschal OVERHEAD_BYTES fuer Header (Absender, Betreff, MIME-Grenzen, List-Unsubscribe ...)
 * Verlinkte Bilder (http/https) werden NICHT mitgezaehlt, sondern nur als Hinweis aufgelistet.
 *
 * Repraesentative Empfaengerin: Platzhalter werden mit Beispielwerten ersetzt (Vorname, Beispiel-Adresse,
 * Abmeldelink mit 64-stelligem Token). Der Unterschied je Empfaenger:in ist nur wenige Bytes.
 *
 * Grenzen (KB = 1024 Bytes): ab warningKb "warning" (Ampel rot, Mail ist gross), ab stopKb "stop" (Versand gesperrt).
 */
class NewsletterSizeService
{

    public const OVERHEAD_BYTES = 2048;
    public const DEFAULT_WARNING_KB = 200;
    public const DEFAULT_STOP_KB = 500;
    public const MAX_LISTED_IMAGES = 50;

    public const LEVEL_OK = 'ok';
    public const LEVEL_WARNING = 'warning';
    public const LEVEL_STOP = 'stop';

    protected NewsletterRenderService $renderService;

    public function __construct(?NewsletterRenderService $renderService = null)
    {
        $this->renderService = $renderService ?? new NewsletterRenderService();
    }

    /**
     * Grenzwerte aus fcs_configuration (frisch gelesen, Fallback: Standardwerte).
     *
     * @return array{warningKb: int, stopKb: int}
     */
    public static function getThresholds(): array
    {
        $warning = MailTransportService::readSetting('FCS_NEWSLETTER_SIZE_WARNING_KB');
        $stop = MailTransportService::readSetting('FCS_NEWSLETTER_SIZE_STOP_KB');
        return [
            'warningKb' => is_numeric($warning) ? max(0, (int)$warning) : self::DEFAULT_WARNING_KB,
            'stopKb' => is_numeric($stop) ? max(0, (int)$stop) : self::DEFAULT_STOP_KB,
        ];
    }

    /**
     * Stufe fuer eine Groesse. Genau am Grenzwert gilt die hoehere Stufe (>=).
     */
    public static function levelFor(int $bytes, int $warningKb, int $stopKb): string
    {
        if ($bytes >= $stopKb * 1024) {
            return self::LEVEL_STOP;
        }
        if ($bytes >= $warningKb * 1024) {
            return self::LEVEL_WARNING;
        }
        return self::LEVEL_OK;
    }

    /**
     * Einheitliche Meldung fuer Editor und Server (Versand verweigert).
     *
     * @param array{bytes: int, warningKb: int, stopKb: int} $size
     */
    public static function stopMessage(array $size): string
    {
        return 'Zu groß zum Versenden: Die Mail ist ' . self::formatKb($size['bytes'])
            . ' KB groß, die Grenze liegt bei ' . $size['stopKb'] . ' KB. Bitte Bilder verkleinern oder Inhalt kürzen.';
    }

    public static function formatKb(int $bytes): string
    {
        return number_format($bytes / 1024, 1, ',', '.');
    }

    /**
     * Groesse der Kampagne. $html: fertiges HTML mit Platzhaltern (z. B. ungespeicherter Stand aus dem Editor);
     * null = so wie beim Versand (html_cache bzw. Renderer, ohne Speichern).
     *
     * @return array{bytes: int, level: string, warningKb: int, stopKb: int, htmlBytes: int, textBytes: int, overheadBytes: int, linkedImages: list<string>, linkedImageCount: int}
     */
    public function measure(NewsletterCampaign $campaign, ?string $html = null): array
    {
        if ($html === null || trim($html) === '') {
            $html = $this->renderService->render($campaign);
        }
        $unsubscribeUrl = Configure::read('App.fullBaseUrl') . '/newsletter/abmelden/' . str_repeat('0', 64);
        $subscriber = new NewsletterSubscriber(['first_name' => 'Vorname', 'email' => 'vorschau@example.test']);
        $personalized = $this->renderService->personalize($html, $subscriber, $unsubscribeUrl, NewsletterWebviewService::url((int)$campaign->id));
        $text = $this->renderService->toText($personalized, $unsubscribeUrl);
        return $this->calculate($personalized, $text);
    }

    /**
     * Rechnet aus fertigem HTML- und Textteil.
     *
     * @return array{bytes: int, level: string, warningKb: int, stopKb: int, htmlBytes: int, textBytes: int, overheadBytes: int, linkedImages: list<string>, linkedImageCount: int}
     */
    public function calculate(string $htmlPart, string $textPart): array
    {
        $thresholds = self::getThresholds();
        $htmlBytes = strlen($htmlPart);
        $textBytes = strlen($textPart);
        $bytes = $htmlBytes + $textBytes + self::OVERHEAD_BYTES;

        $linked = $this->findLinkedImages($htmlPart);
        return [
            'bytes' => $bytes,
            'level' => self::levelFor($bytes, $thresholds['warningKb'], $thresholds['stopKb']),
            'warningKb' => $thresholds['warningKb'],
            'stopKb' => $thresholds['stopKb'],
            'htmlBytes' => $htmlBytes,
            'textBytes' => $textBytes,
            'overheadBytes' => self::OVERHEAD_BYTES,
            'linkedImages' => array_slice($linked, 0, self::MAX_LISTED_IMAGES),
            'linkedImageCount' => count($linked),
        ];
    }

    /**
     * Verlinkte Bilder (http/https) im HTML; eindeutige URLs in Reihenfolge des Auftretens.
     *
     * @return list<string>
     */
    public function findLinkedImages(string $html): array
    {
        preg_match_all('/<img\b[^>]*\bsrc\s*=\s*["\']?(https?:\/\/[^"\'\s>]+)/i', $html, $matches);
        return array_values(array_unique($matches[1] ?? []));
    }

}
