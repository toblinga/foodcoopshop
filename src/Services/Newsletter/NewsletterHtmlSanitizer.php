<?php
declare(strict_types=1);

namespace App\Services\Newsletter;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Bereinigt Newsletter-HTML nach einer Whitelist (HTMLPurifier): nur bekannte Tags, Attribute,
 * CSS-Eigenschaften und URL-Schemata bleiben erhalten, alles andere faellt weg.
 *
 * - sanitizeMail(): ganze Mail aus dem Bausteineditor (nl-render.js) oder ein HTML-Ausschnitt
 *   (Baustein "Originalinhalt"). Der <head> wird aus erlaubten Teilen neu aufgebaut
 *   (meta, title, style, Outlook-Kommentar), der <body>-Inhalt geht durch HTMLPurifier.
 * - sanitizeRichText(): Text-Bausteine der alten Bausteine (Phase 1), kleine Tag-Auswahl.
 *
 * Erlaubte URL-Schemata: http, https, mailto, tel, relative Pfade/Anker; data: nur fuer
 * echte Bilder (prueft HTMLPurifier). Platzhalter wie {{unsubscribe_url}} bleiben erhalten.
 * Bedingte Kommentare bleiben nur in der Form <!--[if mso]>…<![endif]--> mit Tabellen-Markup.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class NewsletterHtmlSanitizer
{

    // Bei Aenderungen an Definitionen (Elemente, Attribute, CSS) hochzaehlen, sonst greift der Cache
    private const DEFINITION_REV = 1;

    public const URI_SCHEMES = ['http' => true, 'https' => true, 'mailto' => true, 'tel' => true, 'data' => true];

    public const MAIL_ELEMENTS = [
        'a', 'b', 'blockquote', 'br', 'center', 'div', 'em', 'font', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'i', 'img',
        'li', 'ol', 'p', 's', 'small', 'span', 'strike', 'strong', 'sub', 'sup', 'table', 'tbody', 'td', 'tfoot', 'th',
        'thead', 'tr', 'u', 'ul',
    ];

    public const MAIL_ATTRIBUTES = [
        '*.style', '*.class', '*.align', '*.title', '*.dir',
        'a.href', 'a.target',
        'img.src', 'img.alt', 'img.width', 'img.height',
        'table.width', 'table.cellpadding', 'table.cellspacing', 'table.border', 'table.bgcolor', 'table.role', 'table.data-block-id',
        'tr.bgcolor', 'tr.valign',
        'td.width', 'td.height', 'td.valign', 'td.bgcolor', 'td.colspan', 'td.rowspan',
        'th.width', 'th.height', 'th.valign', 'th.bgcolor', 'th.colspan', 'th.rowspan',
        'div.data-preheader', 'div.data-locked',
        'font.color', 'font.face', 'font.size',
        'ol.start', 'ol.type', 'ul.type',
    ];

    public const RICH_TEXT_ALLOWED = 'p,br,strong,b,em,i,u,a[href|title|target],ul,ol,li,h2,h3,span[style],img[src|alt|width|height],blockquote';

    /**
     * Bedingter Outlook-Kommentar: nur [if mso] (Internet Explorer wertet das nicht aus) und darin
     * nur Tabellen-/Office-Markup ohne Event-Attribute und ohne script:-Werte.
     */
    private const MSO_TAG = '<\/?(?:table|tbody|tr|td|th|div|center|span|p|noscript|xml|[ov]:[a-z]+)'
        . '(?:\s+(?!on)[a-z][a-z:-]*(?:\s*=\s*(?:"(?![^"]*script:)[^"<>]*"|\'(?![^\']*script:)[^\'<>]*\'|[^\s"\'<>=`]+))?)*\s*\/?>';
    // kein "--" im Kommentar: Browser beenden Kommentare auch mit --!>
    public const MSO_COMMENT_REGEXP = '~^(?![\s\S]*--)\[if (?:(?:gte?|lte?) )?mso(?: \d+)?\]>(?:[^<]|' . self::MSO_TAG . ')*<!\[endif\]$~i';

    private const META_NAMES = [
        'viewport', 'x-apple-disable-message-reformatting', 'format-detection', 'color-scheme', 'supported-color-schemes',
    ];

    private const PLACEHOLDER_REGEXP = '/\{\{[a-z_]+(?:\|[^{}<>"\']*)?\}\}/';

    private ?\HTMLPurifier $mailPurifier = null;
    private ?\HTMLPurifier $richTextPurifier = null;

    /**
     * Ganze Mail (mit <html>/<body>) oder HTML-Ausschnitt.
     */
    public function sanitizeMail(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }
        if (preg_match('~<(?:html|head|body)\b~i', $html) !== 1) {
            return trim($this->purifyMailFragment($html));
        }

        $head = preg_match('~<head\b[^>]*>(.*?)</head\s*>~is', $html, $m) === 1 ? $m[1] : '';
        $bodyAttributes = '';
        if (preg_match('~<body\b([^>]*)>(.*?)(?:</body\s*>|$)~is', $html, $m) === 1) {
            $bodyAttributes = $m[1];
            $body = $m[2];
        } else {
            $body = (string)preg_replace(['~^.*?</head\s*>~is', '~<!DOCTYPE[^>]*>~i', '~</?html\b[^>]*>~i'], '', $html);
        }
        $lang = 'de';
        if (preg_match('~<html\b[^>]*\blang\s*=\s*["\']?([a-zA-Z]{2,3}(?:-[a-zA-Z0-9]{2,8})?)["\'\s>]~i', $html, $m) === 1) {
            $lang = $m[1];
        }
        $bodyStyle = $this->sanitizeStyleAttribute($this->getAttribute($bodyAttributes, 'style'));

        return '<!DOCTYPE html>' . "\n"
            . '<html lang="' . $lang . '" xmlns="http://www.w3.org/1999/xhtml" xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office">' . "\n"
            . '<head>' . "\n" . $this->sanitizeHead($head) . '</head>' . "\n"
            . '<body' . ($bodyStyle !== '' ? ' style="' . h($bodyStyle) . '"' : '') . '>' . "\n"
            . trim($this->purifyMailFragment($body)) . "\n"
            . '</body>' . "\n" . '</html>' . "\n";
    }

    /**
     * Text der alten Bausteine (Phase 1).
     */
    public function sanitizeRichText(string $html): string
    {
        if ($this->richTextPurifier === null) {
            $config = $this->createBaseConfig();
            $config->set('HTML.Allowed', self::RICH_TEXT_ALLOWED);
            $this->richTextPurifier = new \HTMLPurifier($config);
        }
        return trim($this->purifyKeepingPlaceholders($this->richTextPurifier, $html));
    }

    private function purifyMailFragment(string $html): string
    {
        if ($this->mailPurifier === null) {
            $this->mailPurifier = new \HTMLPurifier($this->createMailConfig());
        }
        return $this->purifyKeepingPlaceholders($this->mailPurifier, $html);
    }

    /**
     * Platzhalter ({{unsubscribe_url}}, {{first_name|Ersatz}}) wuerde HTMLPurifier in href als URL kodieren.
     * Darum vorher durch harmlose Kennungen ersetzen und danach zurueck. Ersatztexte mit <, >, " oder '
     * werden nicht geschuetzt und normal bereinigt.
     */
    private function purifyKeepingPlaceholders(\HTMLPurifier $purifier, string $html): string
    {
        $nonce = 'nlph' . bin2hex(random_bytes(4));
        $placeholders = [];
        $html = (string)preg_replace_callback(self::PLACEHOLDER_REGEXP, function (array $m) use (&$placeholders, $nonce): string {
            $token = $nonce . count($placeholders) . 'x';
            $placeholders[$token] = $m[0];
            return $token;
        }, $html);
        $html = $purifier->purify($html);
        if ($placeholders !== []) {
            $html = strtr($html, $placeholders);
        }
        return $html;
    }

    private function createBaseConfig(): \HTMLPurifier_Config
    {
        $config = \HTMLPurifier_Config::createDefault();
        $config->set('Cache.SerializerPath', TMP . 'cache' . DS . 'html_purifier');
        $config->set('URI.AllowedSchemes', self::URI_SCHEMES);
        $config->set('Attr.AllowedFrameTargets', ['_blank']);
        return $config;
    }

    private function createMailConfig(): \HTMLPurifier_Config
    {
        $config = $this->createBaseConfig();
        $config->set('HTML.Doctype', 'XHTML 1.0 Transitional');
        // keine Umwandlung von bgcolor/align/width in CSS: Outlook braucht die Attribute
        $config->set('HTML.TidyLevel', 'none');
        $config->set('HTML.AllowedElements', self::MAIL_ELEMENTS);
        $config->set('HTML.AllowedAttributes', self::MAIL_ATTRIBUTES);
        $config->set('HTML.AllowedCommentsRegexp', self::MSO_COMMENT_REGEXP);
        // display/overflow/opacity fuer Vorschautext und Spalten (fluid hybrid)
        $config->set('CSS.AllowTricky', true);
        // border-radius (Buttons, Bilder) steht bei HTMLPurifier unter "proprietaer"
        $config->set('CSS.Proprietary', true);
        $config->set('HTML.DefinitionID', 'fcs-newsletter-mail');
        $config->set('HTML.DefinitionRev', self::DEFINITION_REV);

        $def = $config->maybeGetRawHTMLDefinition();
        if ($def !== null) {
            $def->addAttribute('table', 'role', 'Enum#presentation,none');
            $def->addAttribute('table', 'data-block-id', 'Text');
            $def->addAttribute('div', 'data-preheader', 'Text');
            $def->addAttribute('div', 'data-locked', 'Text');
        }
        // HTMLPurifier kennt keine eigene CSS-Definition (CSS.DefinitionID); die fertige Definition gilt nur
        // fuer diese Konfiguration und wird hier um zwei harmlose Eigenschaften ergaenzt.
        // Outlook: Vorschautext ausblenden (mso-hide); Bilder ohne Rahmen (outline)
        $css = $config->getCSSDefinition();
        $css->info['mso-hide'] = new \HTMLPurifier_AttrDef_Enum(['all', 'none']);
        $css->info['outline'] = new \HTMLPurifier_AttrDef_Enum(['none', '0']);
        return $config;
    }

    /**
     * Inline-Style (z. B. von <body>) mit denselben CSS-Regeln wie im Inhalt.
     */
    private function sanitizeStyleAttribute(string $style): string
    {
        if (trim($style) === '') {
            return '';
        }
        $purified = $this->purifyMailFragment('<div style="' . h($style) . '">x</div>');
        if (preg_match('~<div style="([^"]*)"~', $purified, $m) !== 1) {
            return '';
        }
        return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * <head> neu aufbauen: nur bekannte meta-Angaben, title (Text), style (CSS ohne Skript-Konstrukte)
     * und der Outlook-Kommentar.
     */
    private function sanitizeHead(string $head): string
    {
        $parts = [];
        $charsetDone = false;
        preg_match_all('~<!--(.*?)-->|<meta\b([^>]*)>|<title\b[^>]*>(.*?)</title\s*>|<style\b[^>]*>(.*?)</style\s*>~is', $head, $matches, PREG_SET_ORDER);
        foreach ($matches as $m) {
            $token = $m[0];
            if (str_starts_with($token, '<!--')) {
                if (preg_match(self::MSO_COMMENT_REGEXP, trim($m[1] ?? '')) === 1) {
                    $parts[] = '<!--' . ($m[1] ?? '') . '-->';
                }
                continue;
            }
            if (stripos($token, '<meta') === 0) {
                $meta = $this->sanitizeMeta($m[2] ?? '', $charsetDone);
                if ($meta !== '') {
                    $parts[] = $meta;
                }
                continue;
            }
            if (stripos($token, '<title') === 0) {
                $title = html_entity_decode(strip_tags($m[3] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $parts[] = '<title>' . h(trim($title)) . '</title>';
                continue;
            }
            $css = $this->sanitizeCss($m[4] ?? '');
            if ($css !== '') {
                $parts[] = '<style>' . $css . '</style>';
            }
        }
        return $parts === [] ? '' : implode("\n", $parts) . "\n";
    }

    private function sanitizeMeta(string $attributes, bool &$charsetDone): string
    {
        $charset = $this->getAttribute($attributes, 'charset');
        $httpEquiv = strtolower($this->getAttribute($attributes, 'http-equiv'));
        $name = strtolower($this->getAttribute($attributes, 'name'));
        $content = $this->getAttribute($attributes, 'content');

        if ($charset !== '' || $httpEquiv === 'content-type') {
            if ($charsetDone) {
                return '';
            }
            $charsetDone = true;
            return '<meta charset="utf-8" />';
        }
        if ($httpEquiv === 'x-ua-compatible') {
            return preg_match('~^IE=edge$~i', trim($content)) === 1 ? '<meta http-equiv="X-UA-Compatible" content="IE=edge" />' : '';
        }
        if (in_array($name, self::META_NAMES, true) && preg_match('~^[a-zA-Z0-9 =,.;:-]*$~', $content) === 1) {
            return '<meta name="' . $name . '"' . ($content !== '' ? ' content="' . h($content) . '"' : '') . ' />';
        }
        return '';
    }

    /**
     * CSS aus <style>: kein HTML, keine Escapes, kein @import, keine Skript-Konstrukte,
     * url() nur mit http(s).
     */
    public function sanitizeCss(string $css): string
    {
        $css = (string)preg_replace('~/\*.*?\*/~s', '', $css);
        $css = str_replace(['<', '\\', "\0"], '', $css);
        $css = (string)preg_replace('~@(?:import|charset|namespace)\b[^;]*;?~i', '', $css);
        $css = (string)preg_replace('~url\s*\(\s*(?![\'"]?https?://)[^)]*\)~i', 'none', $css);
        $css = (string)preg_replace('~(?:expression|-moz-binding|behavior|javascript|vbscript)\s*[:(]?~i', '', $css);
        return trim($css);
    }

    private function getAttribute(string $attributes, string $name): string
    {
        if (preg_match('~(?:^|\s)' . preg_quote($name, '~') . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))~i', $attributes, $m) !== 1) {
            return '';
        }
        return html_entity_decode($m[1] !== '' ? $m[1] : (($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

}
