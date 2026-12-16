<?php
declare(strict_types=1);

namespace App\Services\Search;

use Cake\I18n\I18n;
use Normalizer;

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

/**
 * Textvergleich der Shop-Suche: prüft, ob ein Suchbegriff im sichtbaren Text eines Feldes vorkommt.
 *
 * - HTML-Tags, Attribute, Kommentare und Dateinamen zählen nicht, HTML-Entities werden aufgelöst
 *   (in der Datenbank steht je nach Herkunft "A & B" oder "A &amp; B").
 * - Groß-/Kleinschreibung und Umlaute wie LIKE mit utf8mb4_german2_ci: "käse" findet "KÄSE", aber weder "Kase"
 *   noch "Kaese"; andere Akzente sind egal ("cafe" findet "Café"). In anderen Sprachen gilt das auch für Umlaute.
 * - Der Begriff wird wörtlich gesucht, % und _ sind keine Platzhalter.
 */
class SearchTextMatcher
{

    private const array UMLAUT_PLACEHOLDERS = [
        'ä' => "\u{E000}",
        'ö' => "\u{E001}",
        'ü' => "\u{E002}",
    ];

    private string $needle;
    private bool $umlautsAreDistinct;

    public function __construct(string $term)
    {
        $this->umlautsAreDistinct = I18n::getLocale() == 'de_DE';
        $this->needle = $this->fold($this->normalizeWhitespace(mb_scrub($term, 'UTF-8')));
    }

    public function contains(?string $html): bool
    {
        return $this->needle !== '' && str_contains($this->fold($this->toPlainText($html)), $this->needle);
    }

    public function isPrefixOf(?string $html): bool
    {
        return $this->needle !== '' && str_starts_with($this->fold($this->toPlainText($html)), $this->needle);
    }

    private function toPlainText(?string $html): string
    {
        if ($html === null || $html === '') {
            return '';
        }
        $text = mb_scrub($html, 'UTF-8');
        if (str_contains($text, '<')) {
            $text = (string) preg_replace('#<(script|style)\b.*?</\1\s*>#is', ' ', $text);
            // Blockelemente trennen Wörter, Auszeichnungen im Wort (z. B. Son<b>nen</b>blume) nicht
            $text = (string) preg_replace('#<(?=/?(?:address|blockquote|br|dd|div|dl|dt|figcaption|figure|h[1-6]|hr|img|li|ol|p|pre|section|table|td|th|tr|ul)\b)#i', ' <', $text);
            $text = strip_tags($text);
        }
        return $this->normalizeWhitespace(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private function normalizeWhitespace(string $text): string
    {
        // weiche Trennzeichen und Zeichen ohne Breite sind unsichtbar
        $text = (string) preg_replace('/[\x{00AD}\x{200B}\x{FEFF}]/u', '', $text);
        return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $text));
    }

    private function fold(string $text): string
    {
        $text = mb_strtolower((string) Normalizer::normalize($text, Normalizer::FORM_C), 'UTF-8');
        if ($this->umlautsAreDistinct) {
            $text = strtr($text, self::UMLAUT_PLACEHOLDERS);
        }
        $text = (string) Normalizer::normalize($text, Normalizer::FORM_D);
        return (string) preg_replace('/(\p{Latin})\p{Mn}+/u', '$1', $text);
    }

}
