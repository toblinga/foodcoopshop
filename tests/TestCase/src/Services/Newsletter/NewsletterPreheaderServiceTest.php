<?php
declare(strict_types=1);

namespace App\Test\TestCase\src\Services\Newsletter;

use App\Services\Newsletter\NewsletterPreheaderService;
use PHPUnit\Framework\TestCase;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Automatischer Vorschautext: erste rund 90-110 Zeichen des sichtbaren Textes, ohne Platzhalter,
 * Anrede, Webansicht- und Abmelde-Text, an der Wortgrenze gekuerzt.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class NewsletterPreheaderServiceTest extends TestCase
{

    /**
     * Aufbau wie nl-render.js: Webansicht oben, Kopf mit Logo, Anrede, Text, Fusszeile mit Abmeldelink.
     */
    private function editorHtml(string $content, string $preheaderDiv = '', bool $footer = true): string
    {
        return '<!DOCTYPE html><html lang="de"><head><title>Dezember</title><style>.x{color:red}</style></head>'
            . '<body style="margin:0;padding:0;">' . $preheaderDiv
            . '<div style="font-size:12px;"><a href="{{webansicht_url}}">Diese Mail im Browser ansehen</a></div>'
            . '<table role="presentation"><tr><td><img src="https://shop.example.test/logo.png" alt="Lieblingsspeis"></td></tr>'
            . '<tr><td>' . $content . '</td></tr>'
            . ($footer ? '<tr><td><p>Lieblingsspeis, Hauptplatz 1, 4020 Linz</p><p><a href="{{unsubscribe_url}}">Newsletter abmelden</a></p></td></tr>' : '')
            . '</table></body></html>';
    }

    public function testSkipsWebviewGreetingAndPlaceholders(): void
    {
        $html = $this->editorHtml(
            '<p>Hallo {{first_name|liebe Mitglieder}}!</p>'
            . '<p>Diese Woche gibt es frischen Kürbis vom Biohof Leitner und am Freitag eine Käseverkostung im Laden. '
            . 'Wir freuen uns auf euren Besuch und eure Bestellungen.</p>',
        );
        $text = NewsletterPreheaderService::fromHtml($html);
        $this->assertStringStartsWith('Diese Woche gibt es frischen Kürbis', $text);
        $this->assertStringNotContainsString('Hallo', $text);
        $this->assertStringNotContainsString('{{', $text);
        $this->assertStringNotContainsString('Browser', $text);
        $this->assertGreaterThanOrEqual(80, mb_strlen($text));
        $this->assertLessThanOrEqual(NewsletterPreheaderService::MAX_LENGTH, mb_strlen($text));
    }

    public function testCutsAtWordBoundary(): void
    {
        $html = $this->editorHtml('<p>' . str_repeat('Biogemüse aus dem Mühlviertel und Brot vom Bäcker ', 5) . '</p>');
        $text = NewsletterPreheaderService::fromHtml($html);
        $this->assertStringEndsWith('…', $text);
        $this->assertLessThanOrEqual(NewsletterPreheaderService::MAX_LENGTH, mb_strlen($text));
        $this->assertGreaterThanOrEqual(80, mb_strlen($text));
        // kein abgeschnittenes Wort vor den Auslassungspunkten
        $lastWord = (string)preg_replace('/^.* /u', '', mb_substr($text, 0, -1));
        $this->assertContains($lastWord, ['Biogemüse', 'aus', 'dem', 'Mühlviertel', 'und', 'Brot', 'vom', 'Bäcker']);
    }

    public function testEndsAtSentenceWithinRange(): void
    {
        $sentence = 'Am Samstag ist der Laden wegen Inventur geschlossen, die Abholung ist am Freitag bis 19 Uhr möglich.';
        $html = $this->editorHtml('<p>' . $sentence . ' Danach geht es wie gewohnt weiter mit allen Produkten.</p>');
        $this->assertSame($sentence, NewsletterPreheaderService::fromHtml($html));
    }

    public function testGreetingWithTextInSameLineKeepsText(): void
    {
        $html = $this->editorHtml('<p>Liebe {{vorname|Mitglieder}}, heute gibt es Neuigkeiten aus dem Laden.</p>', '', false);
        $this->assertSame('Heute gibt es Neuigkeiten aus dem Laden.', NewsletterPreheaderService::fromHtml($html));
    }

    public function testHeadingIsJoinedWithDash(): void
    {
        $html = $this->editorHtml('<h1>Weihnachtsmarkt</h1><p>Am 20. Dezember feiern wir im Hof.</p>', '', false);
        $this->assertSame('Weihnachtsmarkt – Am 20. Dezember feiern wir im Hof.', NewsletterPreheaderService::fromHtml($html));
    }

    public function testShortTextContinuesWithFollowingLines(): void
    {
        // kurzer Inhalt: die folgenden Zeilen (hier die Adresse) werden angehaengt, der Abmelde-Text nicht
        $html = $this->editorHtml('<p>Frohe Weihnachten!</p>');
        $this->assertSame('Frohe Weihnachten! Lieblingsspeis, Hauptplatz 1, 4020 Linz', NewsletterPreheaderService::fromHtml($html));
    }

    public function testHiddenTextIsIgnored(): void
    {
        $html = $this->editorHtml('<div style="display:none">Geheim</div><p>Sichtbarer Text.</p>', '', false);
        $this->assertSame('Sichtbarer Text.', NewsletterPreheaderService::fromHtml($html));
        $this->assertSame('', NewsletterPreheaderService::fromHtml(''));
        $this->assertSame('', NewsletterPreheaderService::fromHtml('<html><body><img src="x.png" alt="Nur ein Bild"></body></html>'));
    }

    public function testEnsureInsertsAutoPreheaderAfterBody(): void
    {
        $html = $this->editorHtml('<p>Frisches Brot jeden Donnerstag.</p>', '', false);
        $result = NewsletterPreheaderService::ensure($html, '');
        $this->assertMatchesRegularExpression('~<body[^>]*>\s*<div data-preheader="1" style="display:none;[^"]*">Frisches Brot jeden Donnerstag\.~', $result);
        $this->assertTrue(NewsletterPreheaderService::hasPreheaderElement($result));
        // nicht doppelt
        $this->assertSame($result, NewsletterPreheaderService::ensure($result, ''));
        // gleicher Text wie vorher (versteckter Vorschautext zaehlt nicht mit)
        $this->assertSame('Frisches Brot jeden Donnerstag.', NewsletterPreheaderService::fromHtml($result));
    }

    public function testOwnPreheaderHasPriority(): void
    {
        $html = $this->editorHtml('<p>Frisches Brot jeden Donnerstag.</p>');
        $this->assertSame('Eigener Text & mehr', NewsletterPreheaderService::effective(' Eigener Text & mehr ', $html));
        $result = NewsletterPreheaderService::ensure($html, 'Eigener Text & mehr');
        $this->assertStringContainsString('>Eigener Text &amp; mehr', $result);
        $this->assertStringNotContainsString('>Frisches Brot jeden Donnerstag.&', $result);

        // Element aus dem Editor (eigener Vorschautext) bleibt unverändert
        $withOwn = $this->editorHtml('<p>Frisches Brot.</p>', '<div data-preheader="1" style="display:none;">Vom Editor</div>');
        $this->assertSame($withOwn, NewsletterPreheaderService::ensure($withOwn, ''));
        $legacy = '<html><body><div class="preheader">Alt</div><p>Text</p></body></html>';
        $this->assertSame($legacy, NewsletterPreheaderService::ensure($legacy, ''));
    }

}
