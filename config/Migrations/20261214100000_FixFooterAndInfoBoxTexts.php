<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Korrekturen an Texten, die in den Einstellungen gespeichert sind und auf jeder Seite erscheinen.
 *
 * Box "Abholzeiten" (FCS_RIGHT_INFO_BOX_HTML, im Menü "Infos"):
 * - Bestellschluss überall als "23:59 Uhr" statt "24:00 Uhr" bzw. "Mitternacht"
 * - Herstellername wie in der Herstellerliste: "Bio-Hof-Fleischerei Höglinger"
 * - "volles" -> "volles Sortiment", "vis-a-vis" -> "vis-à-vis"
 *
 * Footer-Text (FCS_FOOTER_CMS_TEXT):
 * - WhatsApp-Link ohne überzählige 0 (wa.me/4368110398152), Schreibweise "WhatsApp"
 * - Förderlogo mit Alt-Text, relativer Pfad statt Bild von shop3.test.lieblingsspeis.at,
 *   skaliert am Handy mit, kaputte <strong>-Verschachtelung bereinigt
 *
 * Facebook und Instagram: https statt http.
 *
 * Geändert wird nur, wenn der alte Text noch unverändert drinsteht. Wurde er inzwischen
 * im Admin angepasst, bleibt er so, wie er ist.
 */
class FixFooterAndInfoBoxTexts extends BaseMigration
{
    private const OLD_INFO_BOX = <<<'HTML'
<h3><strong>Abholzeiten</strong></h3>

<p>Du kannst jede Woche bis&nbsp;<strong>Mittwoch 24:00 Uhr bestellen</strong>&nbsp;und die Produkte am&nbsp;<strong>Freitag zwischen 10:00 und 18:00 Uhr</strong>&nbsp;in der&nbsp;<strong>LieblingsSpeis (Stadtplatz 16&nbsp;</strong>/ Weberpassage, vis-a-vis von Optik Laher / Bipa)&nbsp;<strong>abholen</strong>.</p>

<h3><strong>AUSNAHMEN BESTELLSCHLUSS</strong></h3>
&nbsp; &nbsp;- <u>Fleischerei-Hoeglinger &amp; Biohof Aichbauer;</u>&nbsp;Bestellschluss am Dienstag Mitternacht.<br />
&nbsp; &nbsp;-&nbsp;<u>Alles Schaf</u>: Bis Dienstag 22:00 Uhr volles, bis Mittwoch Mitternacht eingeschr&auml;nktes Sortiment<br />
<br />
&nbsp;
HTML;

    private const NEW_INFO_BOX = <<<'HTML'
<h3><strong>Abholzeiten</strong></h3>

<p>Du kannst jede Woche bis&nbsp;<strong>Mittwoch 23:59 Uhr bestellen</strong>&nbsp;und die Produkte am&nbsp;<strong>Freitag zwischen 10:00 und 18:00 Uhr</strong>&nbsp;in der&nbsp;<strong>LieblingsSpeis (Stadtplatz 16</strong> / Weberpassage, vis-&agrave;-vis von Optik Laher / Bipa)&nbsp;<strong>abholen</strong>.</p>

<h3><strong>AUSNAHMEN BESTELLSCHLUSS</strong></h3>
&nbsp; &nbsp;- <u>Bio-Hof-Fleischerei H&ouml;glinger</u> und <u>Biohof Aichbauer</u>: Bestellschluss am Dienstag 23:59 Uhr.<br />
&nbsp; &nbsp;- <u>Alles Schaf</u>: Bis Dienstag 22:00 Uhr volles Sortiment, bis Mittwoch 23:59 Uhr eingeschr&auml;nktes Sortiment.
HTML;

    private const OLD_FOOTER = <<<'HTML'
Wir <strong>helfen </strong>gerne <strong>telefonisch </strong>bei <strong>Registrierung / Bestellung&nbsp;</strong>unter&nbsp;<strong>0681 10398152 oder per <a href="https://wa.me/43068110398152">Whatsapp</a>.<br />
<br />
<img alt="" src="https://shop3.test.lieblingsspeis.at/files/kcfinder/configurations/LFW_logo_Bund_LandOOE_EU_ELER_LEADER_DE_farbig_Vektordatei.jpg" style="width: 650px; height: 88px;" /></strong><br />
&nbsp;</strong>
HTML;

    private const NEW_FOOTER = <<<'HTML'
Wir <strong>helfen</strong> gerne <strong>telefonisch</strong> bei <strong>Registrierung / Bestellung</strong> unter <strong>0681 10398152</strong> oder per <a href="https://wa.me/4368110398152" target="_blank" rel="noopener">WhatsApp</a>.<br />
<br />
<img alt="Mit Unterst&uuml;tzung von Bund, Land und Europ&auml;ischer Union: Bundesministerium Landwirtschaft, Regionen und Tourismus, LE 14-20, Land Ober&ouml;sterreich, LEADER, Europ&auml;ischer Landwirtschaftsfonds (ELER)" src="/files/kcfinder/configurations/LFW_logo_Bund_LandOOE_EU_ELER_LEADER_DE_farbig_Vektordatei.jpg" width="650" height="88" style="max-width: 100%; height: auto;" />
HTML;

    private const SOCIAL = [
        'FCS_FACEBOOK_URL' => ['http://www.facebook.com/bioladenrohrbach', 'https://www.facebook.com/bioladenrohrbach'],
        'FCS_INSTAGRAM_URL' => ['http://www.instagram.com/bioladenrohrbach', 'https://www.instagram.com/bioladenrohrbach'],
    ];

    public function up(): void
    {
        $this->replace('FCS_RIGHT_INFO_BOX_HTML', self::OLD_INFO_BOX, self::NEW_INFO_BOX);
        $this->replace('FCS_FOOTER_CMS_TEXT', self::OLD_FOOTER, self::NEW_FOOTER);
        foreach (self::SOCIAL as $name => [$old, $new]) {
            $this->replace($name, $old, $new);
        }
    }

    public function down(): void
    {
        $this->replace('FCS_RIGHT_INFO_BOX_HTML', self::NEW_INFO_BOX, self::OLD_INFO_BOX);
        $this->replace('FCS_FOOTER_CMS_TEXT', self::NEW_FOOTER, self::OLD_FOOTER);
        foreach (self::SOCIAL as $name => [$old, $new]) {
            $this->replace($name, $new, $old);
        }
    }

    /**
     * Vergleich ohne Rücksicht auf Zeilenenden (\r\n vom Editor) und Leerraum am Rand.
     */
    private function replace(string $name, string $from, string $to): void
    {
        $this->execute(
            "UPDATE fcs_configuration SET value = ?
             WHERE name = ? AND TRIM(REPLACE(value, '\\r\\n', '\\n')) = ?",
            [$to, $name, trim($from)],
        );
    }
}
