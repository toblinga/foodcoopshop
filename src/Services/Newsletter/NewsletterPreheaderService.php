<?php
declare(strict_types=1);

namespace App\Services\Newsletter;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Vorschautext (Preheader) einer Kampagne. Ist das Feld "Vorschautext" leer, wird er aus dem
 * sichtbaren Text der Mail erzeugt: die ersten rund 90 bis 110 Zeichen, ohne Platzhalter,
 * ohne Anrede-Zeile ("Hallo …", "Liebe …") und ohne Webansicht- bzw. Abmelde-Text, an der
 * Wortgrenze gekürzt. Ein eingetragener Vorschautext hat immer Vorrang.
 *
 * Eingefügt wird der Text beim Rendern (NewsletterRenderService::render()), daher verhalten
 * sich Vorschau, Testmail, Versand, Webansicht und HTML-Download gleich.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class NewsletterPreheaderService
{

    public const MIN_LENGTH = 90;
    public const MAX_LENGTH = 110;

    // Elemente, deren Inhalt eine eigene Zeile ist
    private const BLOCK_TAGS = [
        'address', 'article', 'blockquote', 'br', 'center', 'dd', 'div', 'dl', 'dt', 'figcaption', 'footer', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'header', 'hr', 'li', 'ol', 'p', 'section', 'table', 'tbody', 'td', 'th', 'thead', 'tr', 'ul',
    ];

    private const SKIP_TAGS = ['script', 'style', 'head', 'title', 'template', 'noscript', 'svg', 'math', 'img'];

    // Zeilen mit Webansicht- oder Abmelde-Text
    private const SKIP_LINE_PATTERN = '/(im browser|browseransicht|webansicht|web-ansicht|online ansehen|online lesen|nicht (richtig|korrekt) angezeigt|abmelden|abbestellen|abmeldung|unsubscribe|view (it |this (e-?mail|message) )?in (your |a )?browser|web ?version)/iu';

    // Anrede am Zeilenanfang
    private const GREETING_PATTERN = '/^(hallo|hallihallo|hello|hi|hey|moin|servus|griaß (di|eich|euch)|grüß (gott|dich|euch)|grüezi|guten (morgen|tag|abend)|sehr geehrte[rs]?|liebe[rs]?|liebe (alle|freundinnen|freunde|mitglieder))\b/iu';

    // Füllzeichen nach dem Vorschautext, damit das Postfach keinen weiteren Mailtext anhängt (wie nl-render.js)
    private const FILLER = '&#8199;&#65279;&#847;';

    /**
     * Automatischer Vorschautext aus dem sichtbaren Text des Mail-HTML ('' wenn kein Text).
     */
    public static function fromHtml(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }
        $doc = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        $body = $doc->body;
        if ($body === null) {
            return '';
        }
        $lines = [];
        $current = '';
        self::collectLines($body, $lines, $current);
        $lines[] = $current;

        $text = '';
        foreach ($lines as $line) {
            $line = self::cleanLine($line);
            if ($line === '') {
                continue;
            }
            if ($text === '') {
                $text = $line;
            } else {
                // Überschrift ohne Satzzeichen: mit Gedankenstrich an den folgenden Text hängen
                $text .= preg_match('/[.!?:…]$/u', $text) === 1 ? ' ' . $line : ' – ' . $line;
            }
            if (mb_strlen($text) > self::MAX_LENGTH) {
                break;
            }
        }
        return self::shorten($text);
    }

    /**
     * Vorschautext, der verwendet wird: der eingetragene oder der automatische.
     */
    public static function effective(?string $preheader, string $html): string
    {
        $preheader = trim((string)$preheader);
        return $preheader !== '' ? $preheader : self::fromHtml($html);
    }

    /**
     * Hat das HTML schon ein Vorschautext-Element (data-preheader oder class="preheader")?
     */
    public static function hasPreheaderElement(string $html): bool
    {
        return preg_match('/<[a-z][^>]*\s(data-preheader\b|class\s*=\s*["\'](?:[^"\']*\s)?preheader(?:\s[^"\']*)?["\'])/i', $html) === 1;
    }

    /**
     * Fehlt das Vorschautext-Element, wird es mit dem eingetragenen bzw. automatischen Text
     * direkt nach <body> eingefügt. Vorhandene Elemente bleiben unverändert.
     */
    public static function ensure(string $html, ?string $preheader): string
    {
        if (trim($html) === '' || self::hasPreheaderElement($html)) {
            return $html;
        }
        $text = self::effective($preheader, $html);
        if ($text === '') {
            return $html;
        }
        $div = '<div data-preheader="1" style="display:none;max-height:0;max-width:0;overflow:hidden;mso-hide:all;">'
            . htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8') . str_repeat(self::FILLER, 40) . '</div>';
        $count = 0;
        $result = (string)preg_replace('/<body\b[^>]*>/i', '$0' . "\n" . str_replace(['\\', '$'], ['\\\\', '\\$'], $div), $html, 1, $count);
        return $count > 0 ? $result : $div . $html;
    }

    /**
     * @param list<string> $lines
     */
    private static function collectLines(Node $node, array &$lines, string &$current): void
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof Text) {
                $current .= (string)$child->textContent;
                continue;
            }
            if (!$child instanceof Element) {
                continue;
            }
            $tag = strtolower($child->localName);
            if (in_array($tag, self::SKIP_TAGS, true) || self::isHidden($child)) {
                continue;
            }
            $isBlock = in_array($tag, self::BLOCK_TAGS, true);
            if ($isBlock) {
                $lines[] = $current;
                $current = '';
            }
            self::collectLines($child, $lines, $current);
            if ($isBlock) {
                $lines[] = $current;
                $current = '';
            }
        }
    }

    private static function isHidden(Element $el): bool
    {
        if ($el->hasAttribute('data-preheader') || $el->hasAttribute('hidden') || $el->classList->contains('preheader')) {
            return true;
        }
        $style = strtolower(str_replace(' ', '', (string)$el->getAttribute('style')));
        return str_contains($style, 'display:none') || str_contains($style, 'visibility:hidden') || str_contains($style, 'mso-hide:all');
    }

    private static function cleanLine(string $line): string
    {
        // Platzhalter ({{first_name}}, {{vorname|liebe Mitglieder}} …) weglassen
        $line = (string)preg_replace('/\{\{[^{}]*\}\}/u', '', $line);
        $line = str_replace(["\u{00A0}", "\u{2007}", "\u{200B}", "\u{200C}", "\u{200D}", "\u{FEFF}", "\u{034F}"], [' ', ' ', '', '', '', '', ''], $line);
        $line = trim((string)preg_replace('/\s+/u', ' ', $line));
        $line = (string)preg_replace('/\s+([,.!?;:])/u', '$1', $line);
        $line = trim($line, " \t,;:-–—|·•");
        if ($line === '' || preg_match('/[\p{L}\p{N}]/u', $line) !== 1) {
            return '';
        }
        if (preg_match(self::SKIP_LINE_PATTERN, $line) === 1 && mb_strlen($line) <= 160) {
            return '';
        }
        if (preg_match(self::GREETING_PATTERN, $line) === 1) {
            // "Liebe Mitglieder, heute gibt es …": nur die Anrede weglassen
            if (preg_match('/^[^,!.:?]{0,60}[,!:]\s*(.+)$/u', $line, $m) === 1) {
                return self::cleanLine(mb_strtoupper(mb_substr($m[1], 0, 1)) . mb_substr($m[1], 1));
            }
            if (mb_strlen($line) <= 60) {
                return '';
            }
        }
        return $line;
    }

    private static function shorten(string $text): string
    {
        if (mb_strlen($text) <= self::MAX_LENGTH) {
            return $text;
        }
        $window = mb_substr($text, 0, self::MAX_LENGTH);
        // Satzende im Bereich 80 bis 110 Zeichen: dort enden
        if (preg_match('/^(.{' . (self::MIN_LENGTH - 11) . ',' . (self::MAX_LENGTH - 1) . '}[.!?…])(?:\s|$)/u', mb_substr($text, 0, self::MAX_LENGTH + 1), $m) === 1) {
            return $m[1];
        }
        $pos = mb_strrpos(mb_substr($window, 0, self::MAX_LENGTH - 1), ' ');
        if ($pos === false || $pos < 40) {
            return rtrim(mb_substr($window, 0, self::MAX_LENGTH - 1)) . '…';
        }
        return rtrim(mb_substr($window, 0, $pos), " ,;:-–—") . '…';
    }

}
