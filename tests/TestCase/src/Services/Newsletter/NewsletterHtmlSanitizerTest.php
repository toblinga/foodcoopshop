<?php
declare(strict_types=1);

namespace App\Test\TestCase\src\Services\Newsletter;

use App\Model\Entity\NewsletterCampaign;
use App\Services\Newsletter\NewsletterEditorService;
use App\Services\Newsletter\NewsletterHtmlSanitizer;
use App\Services\Newsletter\NewsletterRenderService;
use Cake\TestSuite\TestCase;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Security-Review F5: Newsletter-HTML wird nach Whitelist bereinigt (Speichern und Ausgeben).
 * Payloads aus dem Review (poc/nl_sanitize.php, poc/nl_xss.py) und weitere Umgehungsversuche;
 * eine normale Editor-Mail (fixtures/editor-campaign.html, erzeugt mit nl-render.js) bleibt unverändert.
 * Ohne Datenbank.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class NewsletterHtmlSanitizerTest extends TestCase
{

    private const BODY_ELEMENTS = [
        'html', 'body', 'a', 'b', 'blockquote', 'br', 'center', 'div', 'em', 'font', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr',
        'i', 'img', 'li', 'ol', 'p', 's', 'small', 'span', 'strike', 'strong', 'sub', 'sup', 'table', 'tbody', 'td', 'tfoot',
        'th', 'thead', 'tr', 'u', 'ul',
    ];
    private const HEAD_ELEMENTS = ['head', 'meta', 'title', 'style'];

    // 1x1 PNG
    private const PNG_DATA_URI = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    /**
     * Payloads aus poc/nl_sanitize.php (Review 2026-12) und weitere bekannte Umgehungen.
     *
     * @return array<string, string>
     */
    private static function fragmentPayloads(): array
    {
        return [
            // Review poc/nl_sanitize.php
            'onerror normal' => '<img src=x onerror=alert(1)>',
            'Slash statt Leerzeichen' => '<img/src=x/onerror=alert(1)>',
            'Entity javascript:' => '<a href="&#106;avascript:alert(1)">x</a>',
            'Tab in javascript' => "<a href=\"java\tscript:alert(1)\">x</a>",
            'ohne Anfuehrungszeichen' => '<a href=javascript:alert(1)>x</a>',
            'data: URL' => '<a href="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==">x</a>',
            'style expression' => '<span style="background:url(javascript:alert(1))">x</span>',
            'verschachtelt' => '<img src=x o<b>nerror=alert(1)>',
            // Review poc/nl_xss.py (Inhalt)
            'svg onload' => '<p>Hallo</p><svg/onload=alert("XSS-newsletter-"+document.domain)></svg><a href=javascript:alert(2)>Link</a>',
            // weitere
            'Grossschreibung' => '<a href="JaVaScRiPt:alert(1)">x</a>',
            'Leerzeichen davor' => '<a href="  javascript:alert(1)">x</a>',
            'Zeilenumbruch-Entity' => '<a href="java&#x0A;script:alert(1)">x</a>',
            'vbscript' => '<a href="vbscript:msgbox(1)">x</a>',
            'data svg Bild' => '<img src="data:image/svg+xml;base64,PHN2ZyBvbmxvYWQ9YWxlcnQoMSk+">',
            'data text Bild' => '<img src="data:text/html,<script>alert(1)</script>">',
            'style expression()' => '<div style="width:expression(alert(1))">x</div>',
            'style url javascript gequotet' => '<td style="background-image:url(\'javascript:alert(1)\')">x</td>',
            'style behavior' => '<div style="behavior:url(x.htc);-moz-binding:url(x.xml#x)">x</div>',
            'style Escape' => '<div style="background:u\\72l(javascript:alert(1))">x</div>',
            'script' => '<script>alert(1)</script><scr<script>ipt>alert(1)</script>',
            'iframe' => '<iframe src="https://evil.test" srcdoc="<script>alert(1)</script>"></iframe>',
            'object embed' => '<object data="javascript:alert(1)"></object><embed src="javascript:alert(1)">',
            'form' => '<form action="https://evil.test"><input autofocus onfocus=alert(1)><button formaction=javascript:alert(1)>x</button></form>',
            'math' => '<math><mtext><table><mglyph><style><img src=x onerror=alert(1)></style></mglyph></table></mtext></math>',
            'details' => '<details open ontoggle=alert(1)>x</details>',
            'body onload' => '<body onload=alert(1)>x',
            'meta refresh' => '<meta http-equiv="refresh" content="0;url=javascript:alert(1)">',
            'base link' => '<base href="https://evil.test/"><link rel="stylesheet" href="https://evil.test/x.css">',
            'style-Block' => '<style>@import "https://evil.test/x.css"; body{background:url(javascript:alert(1))}</style>',
            'noscript Ausbruch' => '<noscript><p title="</noscript><img src=x onerror=alert(1)>"></p></noscript>',
            'IE-Kommentar' => '<!--[if IE]><script>alert(1)</script><![endif]-->',
            'mso-Kommentar mit Skript' => '<!--[if mso]><script>alert(1)</script><![endif]-->',
            'mso-Kommentar mit Handler' => '<!--[if mso]><table onclick="alert(1)"><![endif]-->',
            'Kommentar-Ausbruch' => '<!--[if mso]>--><img src=x onerror=alert(1)><!--<![endif]-->',
            'Kommentar-Ausbruch --!>' => '<!--[if mso]>--!><table title="x"><![endif]--><p>a</p><!--[if mso]><table title="--!><img src=x onerror=alert(1)>"><![endif]-->',
            'Platzhalter mit Handler' => '<a href="{{unsubscribe_url}}" onclick="alert(1)">ab</a>',
            'Platzhalter-Ersatz mit HTML' => '<p>{{first_name|<img src=x onerror=alert(1)>}}</p>',
            'table background' => '<table background="javascript:alert(1)"><tr><td>x</td></tr></table>',
            'formaction a' => '<a href="#" xlink:href="javascript:alert(1)" formaction="javascript:alert(1)">x</a>',
            'srcset' => '<img src="https://ok.test/a.jpg" srcset="javascript:alert(1) 1x">',
            'textarea xmp' => '<textarea><script>alert(1)</script></textarea><xmp><img src=x onerror=alert(1)></xmp>',
        ];
    }

    public function testReviewPayloadsInTextBlocks(): void
    {
        $service = new NewsletterRenderService();
        foreach (self::fragmentPayloads() as $name => $payload) {
            $this->assertSafeHtml($service->sanitizeHtml($payload), $name . ' (Text-Baustein)');
        }
    }

    public function testReviewPayloadsInEditorHtml(): void
    {
        $service = new NewsletterEditorService();
        foreach (self::fragmentPayloads() as $name => $payload) {
            $this->assertSafeHtml($service->sanitizeEditorHtml($payload), $name . ' (Ausschnitt)');
            $doc = '<!DOCTYPE html><html><head><title>t</title></head><body>' . $payload . '<p><a href="{{unsubscribe_url}}">Abmelden</a></p></body></html>';
            $this->assertSafeHtml($service->sanitizeEditorHtml($doc), $name . ' (ganze Mail)');
        }
    }

    public function testReviewPayloadNlXssDocument(): void
    {
        // Review poc/nl_xss.py: vom Browser geliefertes Mail-HTML beim Speichern
        $html = '<html><body><p>Hallo</p><svg/onload=alert("XSS-newsletter-"+document.domain)></svg>'
            . '<a href=javascript:alert(2)>Link</a><p><a href="{{unsubscribe_url}}">Abmelden</a></p></body></html>';
        $clean = (new NewsletterEditorService())->sanitizeEditorHtml($html);
        $this->assertSafeHtml($clean, 'nl_xss');
        $this->assertStringNotContainsString('<svg', $clean);
        $this->assertStringNotContainsString('onload', $clean);
        $this->assertStringNotContainsString('javascript:', $clean);
        $this->assertStringContainsString('<p>Hallo</p>', $clean);
        $this->assertStringContainsString('<a href="{{unsubscribe_url}}">Abmelden</a>', $clean);
        $this->assertStringContainsString('Link', $clean);
    }

    public function testReviewSanitizeUrlPayloads(): void
    {
        $service = new NewsletterRenderService();
        $this->assertSame('', $service->sanitizeUrl('javascript:alert(1)'));
        $this->assertSame('', $service->sanitizeUrl('https://x" onmouseover="alert(1)'));
        $this->assertSame('', $service->sanitizeUrl("https://x'onmouseover='alert(1)"));
        $this->assertSame('', $service->sanitizeUrl('https://x<script>'));
        $this->assertSame('', $service->sanitizeUrl("https://x\n.test"));
        $this->assertSame('', $service->sanitizeUrl('data:text/html,x'));
        $this->assertSame('', $service->sanitizeUrl('https:///evil'));
        $this->assertSame('https://shop.example.test/a?b=1&c=2#d', $service->sanitizeUrl('https://shop.example.test/a?b=1&c=2#d'));
        $this->assertSame('https://shop.example.test/a%20b.jpg', $service->sanitizeUrl('https://shop.example.test/a b.jpg'));
        $this->assertSame('mailto:post@example.test', $service->sanitizeUrl('mailto:post@example.test'));
        $this->assertSame('tel:+43123', $service->sanitizeUrl('tel:+43123'));
    }

    public function testHeadIsRebuiltFromAllowedParts(): void
    {
        $html = '<!DOCTYPE html><html lang="de"><head>'
            . '<meta charset="utf-8"><meta http-equiv="refresh" content="0;url=javascript:alert(1)">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="description" content="x"><meta http-equiv="Set-Cookie" content="a=b">'
            . '<title>Betreff <b>fett</b></title><script>alert(1)</script></title>'
            . '<style>body{background:url(javascript:alert(1))}</style><script>alert(2)</script><style>.a{color:red}</style>'
            . '<base href="https://evil.test/"><link rel="stylesheet" href="https://evil.test/x.css">'
            . '<!--[if IE]><script>alert(3)</script><![endif]-->'
            . '</head><body onload="alert(4)" style="margin:0;background:url(javascript:alert(5));color:#333333;">'
            . '<p>Text {{unsubscribe_url}}</p></body></html>';
        $clean = (new NewsletterEditorService())->sanitizeEditorHtml($html);
        $this->assertSafeHtml($clean, 'head');
        $this->assertStringContainsString('<meta charset="utf-8" />', $clean);
        $this->assertStringContainsString('<meta name="viewport" content="width=device-width, initial-scale=1" />', $clean);
        $this->assertStringContainsString('<title>Betreff fett</title>', $clean);
        $this->assertStringContainsString('<style>.a{color:red}</style>', $clean);
        $this->assertStringContainsString('<body style="margin:0;color:#333333;">', $clean);
        $this->assertStringNotContainsString('refresh', $clean);
        $this->assertStringNotContainsString('description', $clean);
        $this->assertStringNotContainsString('Set-Cookie', $clean);
        $this->assertStringNotContainsString('evil.test', $clean);
        $this->assertStringNotContainsString('alert', $clean);
    }

    public function testCssInStyleBlocks(): void
    {
        $sanitizer = new NewsletterHtmlSanitizer();
        $this->assertSame('a{color:red}', $sanitizer->sanitizeCss('a{color:red}'));
        $this->assertSame('@media only screen and (max-width:620px){.wrap{width:100%!important;}}', $sanitizer->sanitizeCss('@media only screen and (max-width:620px){.wrap{width:100%!important;}}'));
        $this->assertSame('a{background:url(https://x.test/a.png)}', $sanitizer->sanitizeCss('a{background:url(https://x.test/a.png)}'));
        $out = $sanitizer->sanitizeCss('@import url(x.css); a{width:expression(alert(1));background:url(javascript:alert(1));behavior:url(x.htc)} </style><script>alert(1)</script> b{x:\\65xpression(1)}');
        $this->assertStringNotContainsString('<', $out);
        $this->assertStringNotContainsString('\\', $out);
        $this->assertDoesNotMatchRegularExpression('~expression|javascript|behavior|@import|url\((?!https?://)~i', $out);
    }

    public function testNormalEditorCampaignIsUnchanged(): void
    {
        $html = (string)file_get_contents(__DIR__ . DS . 'fixtures' . DS . 'editor-campaign.html');
        $service = new NewsletterEditorService();
        $clean = $service->sanitizeEditorHtml($html);

        $this->assertSafeHtml($clean, 'Editor-Kampagne');
        $this->assertSame($this->signature($html), $this->signature($clean));
        // Platzhalter bleiben fuer personalize() erhalten
        $this->assertStringContainsString('href="{{unsubscribe_url}}"', $clean);
        $this->assertStringContainsString('href="{{webansicht_url}}"', $clean);
        $this->assertStringContainsString('Hallo {{first_name|liebe Mitglieder}}!', $clean);
        // Outlook-Kommentare (Kopf und Spalten) bleiben erhalten
        $this->assertSame(substr_count($html, '<!--[if mso]>'), substr_count($clean, '<!--[if mso]>'));
        // zweimal bereinigen aendert nichts (Speichern und Ausgeben)
        $this->assertSame($clean, $service->sanitizeEditorHtml($clean));
    }

    public function testLegacyBlocksAreUnchanged(): void
    {
        $service = new NewsletterRenderService();
        $blocks = $service->prepareBlocks([
            ['type' => 'heading', 'text' => 'Kürbiszeit', 'level' => 1],
            ['type' => 'text', 'html' => '<p>Hallo {{first_name}}, <strong>fett</strong>, <b>b</b>, <em>kursiv</em> und <a href="https://shop.example.test/neu" target="_blank">Link</a>.</p><ul><li>Eins</li><li>Zwei</li></ul><h2>Titel</h2><p><span style="color:#a64d4d;">farbig</span><br><img src="https://shop.example.test/a.jpg" alt="A" width="200"></p>'],
            ['type' => 'image', 'src' => 'https://shop.example.test/files/images/kuerbis.jpg', 'alt' => 'Kürbis', 'href' => 'https://shop.example.test/kuerbis'],
            ['type' => 'button', 'label' => 'Jetzt bestellen', 'href' => 'https://shop.example.test/neue-produkte'],
        ]);
        $this->assertSame(
            '<p>Hallo {{first_name}}, <strong>fett</strong>, <b>b</b>, <em>kursiv</em> und <a href="https://shop.example.test/neu" target="_blank" rel="noreferrer noopener">Link</a>.</p><ul><li>Eins</li><li>Zwei</li></ul><h2>Titel</h2><p><span style="color:#a64d4d;">farbig</span><br /><img src="https://shop.example.test/a.jpg" alt="A" width="200" /></p>',
            $blocks[1]['html'],
        );
        $this->assertSame('https://shop.example.test/files/images/kuerbis.jpg', $blocks[2]['src']);
        $this->assertSame('https://shop.example.test/kuerbis', $blocks[2]['href']);
        $this->assertSame(['type' => 'button', 'label' => 'Jetzt bestellen', 'href' => 'https://shop.example.test/neue-produkte'], $blocks[3]);
    }

    public function testStoredCampaignIsSanitizedOnRender(): void
    {
        // vor der Whitelist gespeicherte Kampagne mit Skript im html_cache (Webansicht, Vorschau, Versand)
        $campaign = new NewsletterCampaign([
            'subject' => 'alt',
            'blocks' => '{"format":"fcs-newsletter-blocks","version":1,"blocks":[]}',
            'html_cache' => '<html><body><p>Hallo</p><svg/onload=alert(1)></svg><img src=x onerror=alert(1)><a href=javascript:alert(2)>Link</a><a href="{{unsubscribe_url}}">ab</a></body></html>',
        ]);
        $html = (new NewsletterRenderService())->render($campaign);
        $this->assertSafeHtml($html, 'gespeicherte Kampagne');
        $this->assertStringNotContainsString('alert', $html);
        $this->assertStringContainsString('<a href="{{unsubscribe_url}}">ab</a>', $html);
    }

    public function testDataImagesAndRelativeUrlsAreKept(): void
    {
        $clean = (new NewsletterEditorService())->sanitizeEditorHtml(
            '<p><img src="' . self::PNG_DATA_URI . '" alt=""><img src="/files/images/newsletter/archiv/a.jpg" alt="">'
            . '<a href="#oben">oben</a> <a href="tel:+43123">Tel</a></p>'
        );
        $this->assertStringContainsString('src="' . self::PNG_DATA_URI . '"', $clean);
        $this->assertStringContainsString('src="/files/images/newsletter/archiv/a.jpg"', $clean);
        $this->assertStringContainsString('href="#oben"', $clean);
        $this->assertStringContainsString('href="tel:+43123"', $clean);
    }

    /**
     * Prueft das Ergebnis unabhaengig vom Filter mit einem DOM-Parser: nur erlaubte Elemente,
     * keine Event-Attribute, URLs nur mit erlaubtem Schema, kein Skript in style, nur mso-Kommentare.
     */
    private function assertSafeHtml(string $html, string $name): void
    {
        $dom = $this->loadDom($html);
        $xpath = new DOMXPath($dom);
        $inHead = [];
        foreach ($xpath->query('//head//*') ?: [] as $el) {
            $inHead[spl_object_id($el)] = true;
        }
        foreach ($xpath->query('//*') ?: [] as $el) {
            /** @var DOMElement $el */
            $tag = strtolower($el->nodeName);
            $allowed = isset($inHead[spl_object_id($el)]) || $tag === 'head' ? self::HEAD_ELEMENTS : self::BODY_ELEMENTS;
            $this->assertContains($tag, $allowed, $name . ': Element <' . $tag . '> nicht erlaubt in ' . $html);
            foreach ($el->attributes as $attr) {
                $attrName = strtolower($attr->nodeName);
                $value = (string)$attr->nodeValue;
                $this->assertStringStartsNotWith('on', $attrName, $name . ': Event-Attribut ' . $attrName);
                $this->assertNotContains($attrName, ['srcdoc', 'srcset', 'formaction', 'background', 'xlink:href', 'action', 'data'], $name . ': Attribut ' . $attrName);
                if (in_array($attrName, ['href', 'src'], true)) {
                    $normalized = strtolower((string)preg_replace('~[\x00-\x20]~', '', $value));
                    $this->assertMatchesRegularExpression('~^(https?:|mailto:|tel:|data:image/(png|gif|jpe?g|webp);|\{\{[a-z_]+\}\}$|#|/|[^:]*$)~', $normalized, $name . ': URL ' . $value);
                }
                if ($attrName === 'style') {
                    $this->assertDoesNotMatchRegularExpression('~expression|javascript|vbscript|behavior|binding|url\s*\(|\\\\~i', $value, $name . ': style ' . $value);
                }
                if ($attrName === 'http-equiv') {
                    $this->assertContains(strtolower($value), ['content-type', 'x-ua-compatible'], $name . ': meta http-equiv');
                }
            }
            if ($tag === 'style') {
                $this->assertDoesNotMatchRegularExpression('~<|expression|javascript|behavior|@import~i', (string)$el->textContent, $name . ': style-Block');
            }
        }
        foreach ($xpath->query('//comment()') ?: [] as $comment) {
            $data = (string)$comment->nodeValue;
            $this->assertMatchesRegularExpression(NewsletterHtmlSanitizer::MSO_COMMENT_REGEXP, trim($data), $name . ': Kommentar ' . $data);
            $this->assertDoesNotMatchRegularExpression('~<script|script:|\son[a-z]+\s*=~i', $data, $name . ': Kommentar ' . $data);
        }
    }

    private function loadDom(string $html): DOMDocument
    {
        $previous = libxml_use_internal_errors(true);
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        return $dom;
    }

    /**
     * Darstellungsrelevante Struktur: Elemente mit Attributen (ohne rel), Styles normalisiert, Texte, Kommentare.
     *
     * @return list<string>
     */
    private function signature(string $html): array
    {
        $dom = $this->loadDom($html);
        $xpath = new DOMXPath($dom);
        $out = [];
        foreach ($xpath->query('//*|//text()[normalize-space()]|//comment()') ?: [] as $node) {
            if ($node instanceof DOMElement) {
                $attrs = [];
                foreach ($node->attributes as $attr) {
                    // rel kommt bei target=_blank dazu, leere Attribute (bgcolor="") fallen weg
                    if ($attr->nodeName === 'rel' || (string)$attr->nodeValue === '') {
                        continue;
                    }
                    $value = (string)$attr->nodeValue;
                    if ($attr->nodeName === 'style') {
                        $decls = array_filter(array_map('trim', explode(';', $value)));
                        $decls = array_map(fn($d) => strtolower(trim(explode(':', $d, 2)[0])) . ':' . (string)preg_replace('~\s*,\s*~', ',', trim(explode(':', $d, 2)[1] ?? '')), $decls);
                        $value = implode(';', $decls);
                    }
                    $attrs[] = $attr->nodeName . '=' . $value;
                }
                sort($attrs);
                $out[] = '<' . $node->nodeName . ' ' . implode(' ', $attrs) . '>';
            } elseif ($node->nodeType === XML_COMMENT_NODE) {
                $out[] = '<!--' . $node->nodeValue . '-->';
            } else {
                $out[] = trim((string)preg_replace('~\s+~u', ' ', (string)$node->nodeValue));
            }
        }
        return $out;
    }

    public function testTextColorInsideBoldTextIsKept(): void
    {
        // So schreibt nl-render.js (cleanRich) farbigen fetten Text
        $html = '<p style="margin:0 0 12px 0;color:rgb(77, 122, 47);"><strong><span style="color:rgb(77, 122, 47);">fett</span></strong>'
            . '<a href="https://example.org"><span style="color:#4d7a2f;">Link</span></a></p>';
        $result = (new NewsletterHtmlSanitizer())->sanitizeMail($html);
        $this->assertMatchesRegularExpression('~<p style="[^"]*color:\s*(?:#4d7a2f|rgb\(77, ?122, ?47\))~i', $result);
        $this->assertMatchesRegularExpression('~<strong><span style="color:\s*(?:#4d7a2f|rgb\(77, ?122, ?47\));?">fett</span></strong>~i', $result);
        $this->assertMatchesRegularExpression('~<span style="color:\s*#4d7a2f;?">Link</span></a>~i', $result);
    }

}
