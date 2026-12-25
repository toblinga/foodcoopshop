<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Newsletter > Anmeldeschutz.
 *
 * @var \App\View\AppView $this
 * @var array<string, mixed> $settings
 * @var list<array<string, mixed>> $blockRules
 * @var list<array<string, mixed>> $allowRules
 * @var int $countryRows
 * @var \Cake\I18n\DateTime|null $countryDataUpdatedAt
 * @var string $countryDataSource
 * @var bool $countryDataStale
 * @var string $checkIp
 * @var array<string, mixed>|null $checkResult
 * @var array<int, string> $difficultyOptions
 * @var array<string, string> $listLabels
 * @var array<string, mixed> $formData
 * @var array<string, string> $formErrors
 * @var string $title_for_layout
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
use Admin\Controller\NewsletterSignupProtectionController;
use App\Services\Newsletter\NewsletterIpFilter;
use Cake\Core\Configure;
use Cake\I18n\DateTime;

$this->element('addScript', ['script' => Configure::read('app.jsNamespace') . '.Admin.init();']);
echo $this->element('Newsletter/adminTabs', ['active' => 'anmeldeschutz']);
$url = NewsletterSignupProtectionController::URL;
$labels = NewsletterSignupProtectionController::LABELS;
$fmt = function ($d): string {
    if ($d === null || $d === '') {
        return '';
    }
    $d = $d instanceof DateTime ? $d : new DateTime((string)$d);
    return $d->format('d.m.Y H:i');
};
$checkbox = function (string $field, string $id, bool $checked): string {
    $html = $this->Form->checkbox($field, ['id' => $id, 'checked' => $checked, 'hiddenField' => '0']);
    return is_array($html) ? implode('', $html) : $html;
};
$yesNo = fn(bool $v): string => $v ? '<span class="nl-badge active">ja</span>' : '<span class="nl-badge unsubscribed">nein</span>';

$renderRules = function (array $rules, string $emptyText) use ($fmt, $url): string {
    $html = '<table class="list no-clone-last-row nl-responsive nl-ip-rules">';
    $html .= '<tr class="sort"><th>Bereich</th><th class="stretch">Notiz</th><th>Angelegt</th><th></th></tr>';
    if ($rules === []) {
        $html .= '<tr><td colspan="4">' . h($emptyText) . '</td></tr>';
    }
    foreach ($rules as $rule) {
        $html .= '<tr class="data">';
        $html .= '<td class="nl-cidr"><code>' . h((string)$rule['cidr']) . '</code> <small>IPv' . (int)$rule['ip_version'] . '</small></td>';
        $html .= '<td>' . h((string)$rule['note']) . '</td>';
        $by = trim((string)$rule['created_by_name']);
        $html .= '<td>' . $fmt($rule['created']) . ($by !== '' ? '<br /><small>von ' . h($by) . '</small>' : '') . '</td>';
        $html .= '<td class="nl-actions">'
            . $this->Html->link('<i class="fas fa-pencil-alt ok"></i> Bearbeiten', $url . '/edit-rule/' . (int)$rule['id'], ['class' => 'btn btn-outline-light', 'escape' => false])
            . ' ' . $this->Form->postLink('<i class="fas fa-trash-alt not-ok"></i> Löschen', $url . '/delete-rule/' . (int)$rule['id'], [
                'class' => 'btn btn-outline-light', 'escape' => false,
                'confirm' => 'Bereich ' . $rule['cidr'] . ' löschen?',
            ])
            . '</td>';
        $html .= '</tr>';
    }
    $html .= '</table>';
    return $html;
};
?>
<style>
    .nl-protection section { margin: 0 0 22px; max-width: 980px; }
    .nl-protection h2 { font-size: 18px; margin: 18px 0 8px; }
    .nl-protection .nl-box { border: 1px solid rgba(127, 127, 127, .35); border-radius: 6px; padding: 10px 14px; margin: 0 0 10px; background: rgba(127, 127, 127, .06); }
    .nl-protection .nl-box.warn { border-color: #d9a43a; background: rgba(240, 195, 109, .15); }
    .nl-protection .nl-box.err { border-color: #c9574d; background: rgba(230, 120, 110, .15); }
    .nl-protection .nl-help { opacity: .75; }
    .nl-protection .nl-grid { display: grid; grid-template-columns: minmax(220px, 360px) minmax(120px, 260px); gap: 8px 14px; align-items: center; }
    .nl-protection .nl-grid label { font-weight: normal; margin: 0; }
    .nl-protection .nl-grid input[type=number], .nl-protection .nl-grid input[type=text], .nl-protection .nl-grid select { width: 100%; }
    .nl-protection .nl-grid .nl-help { grid-column: 1 / -1; font-size: 12px; margin-top: -4px; }
    .nl-protection .nl-inline-form { display: flex; flex-wrap: wrap; gap: 8px; align-items: flex-end; }
    .nl-protection .nl-inline-form .input { margin: 0; }
    .nl-protection .nl-inline-form label { display: block; font-weight: normal; margin: 0 0 2px; }
    .nl-protection .nl-inline-form input[type=text] { min-width: 230px; }
    .nl-protection .nl-field-error { color: #b3261e; font-size: 12px; }
    .nl-protection .nl-cidr code { white-space: nowrap; }
    .nl-protection .nl-form-actions { margin-top: 10px; }
    @media (max-width: 767px) {
        .nl-protection .nl-grid { grid-template-columns: 1fr; }
        .nl-protection .nl-inline-form { display: block; }
        .nl-protection .nl-inline-form > * { margin-bottom: 8px; }
        .nl-protection .nl-inline-form input[type=text], .nl-protection .nl-inline-form select { width: 100%; min-width: 0; }
        .nl-protection table.list.nl-ip-rules tr.data td.nl-actions { display: block; }
    }
</style>
<div id="newsletterSignupProtection" class="nl-protection">
    <div class="filter-container">
        <h1><?php echo h($title_for_layout); ?></h1>
    </div>

    <p class="nl-hint">Schützt die öffentliche Newsletter-Anmeldung (Startseite und /newsletter) gegen Bots, die fremde Adressen eintragen.
        Abgewiesene Anmeldungen werden still verworfen: Die Besucher:innen sehen dieselbe Danke-Seite, es geht keine Mail hinaus.
        Anmeldungen über das Kundenkonto sind nicht betroffen.</p>

    <section>
        <h2>Status</h2>
        <div class="nl-box">
            Länderfilter (nur erlaubte Länder): <?php echo $yesNo((bool)$settings['countryFilterEnabled']); ?>
            &nbsp; Erlaubte Länder: <b><?php echo h((string)$settings['allowedCountries']); ?></b><br />
            ALTCHA-Prüfung aktiv: <?php echo $yesNo((bool)$settings['captchaEnabled']); ?>
            &nbsp; IP-Sperrliste: <b><?php echo count($blockRules); ?></b> Bereiche, Ausnahmeliste: <b><?php echo count($allowRules); ?></b> Bereiche
        </div>
        <?php
        $countryBoxClass = $countryRows === 0 ? 'err' : ($countryDataStale ? 'warn' : '');
        ?>
        <div class="nl-box <?php echo $countryBoxClass; ?>" id="nl-country-data">
            <b>Stand der Länderdaten:</b>
            <?php if ($countryRows === 0) { ?>
                keine Länderdaten geladen.
                <?php if ($settings['countryFilterEnabled']) { ?>
                    Der Länderfilter greift deshalb derzeit nicht, geprüft wird nur die IP-Sperrliste.
                <?php } ?>
            <?php } else { ?>
                <?php echo number_format($countryRows, 0, ',', '.'); ?> Bereiche, geladen am <?php echo $fmt($countryDataUpdatedAt); ?>
                <?php if ($countryDataSource !== '') { ?><br /><small>Quelle: <?php echo h($countryDataSource); ?></small><?php } ?>
                <?php if ($countryDataStale) { ?><br />Die Länderdaten sind älter als <?php echo NewsletterSignupProtectionController::COUNTRY_DATA_STALE_DAYS; ?> Tage. Läuft der Cronjob „NewsletterCountryRanges“?<?php } ?>
            <?php } ?>
            <div class="nl-form-actions">
                <?php echo $this->Form->postLink('<i class="fas fa-sync ok"></i> Länderdaten jetzt aktualisieren', $url . '/update-country-ranges', [
                    'class' => 'btn btn-outline-light', 'escape' => false,
                    'confirm' => 'Die aktuelle Delegationsdatei des RIPE NCC (ca. 15 MB) herunterladen und die Länderdaten ersetzen? Das dauert bis zu einer Minute.',
                ]); ?>
                <br /><small>Automatisch monatlich über den Cronjob „NewsletterCountryRanges“, auf dem Server auch mit <code>bin/cake newsletter update_country_ranges</code>.
                    Datenquelle: RIPE NCC, Land der Registrierung des Adressbereichs (nicht der genaue Standort).</small>
            </div>
        </div>
    </section>

    <section>
        <h2>Einstellungen</h2>
        <?php echo $this->Form->create(null, ['url' => $url . '/save-settings', 'id' => 'nl-protection-settings']); ?>
        <div class="nl-grid">
            <label for="settings-country-filter">Nur Anmeldungen aus erlaubten Ländern</label>
            <div><?php echo $checkbox('Settings.countryFilterEnabled', 'settings-country-filter', (bool)$settings['countryFilterEnabled']); ?></div>

            <label for="settings-countries">Erlaubte Länder (Ländercodes)</label>
            <div><?php echo $this->Form->text('Settings.allowedCountries', ['id' => 'settings-countries', 'value' => (string)$settings['allowedCountries'], 'maxlength' => 200]); ?></div>
            <div class="nl-help">Zweistellige Codes, durch Komma getrennt, Standard: AT, DE, CH. Adressen, die in keinem Länderbereich liegen, gelten als „außerhalb“.</div>

            <label for="settings-captcha">ALTCHA-Prüfung (Rechenaufgabe im Browser, unsichtbar)</label>
            <div><?php echo $checkbox('Settings.captchaEnabled', 'settings-captcha', (bool)$settings['captchaEnabled']); ?></div>

            <label for="settings-captcha-difficulty"><?php echo h($labels['captchaMaxNumber']); ?></label>
            <div><?php
                $options = $difficultyOptions;
                if (!isset($options[(int)$settings['captchaMaxNumber']])) {
                    $options[(int)$settings['captchaMaxNumber']] = number_format((int)$settings['captchaMaxNumber'], 0, ',', '.');
                }
                echo $this->Form->select('Settings.captchaMaxNumber', $options, ['id' => 'settings-captcha-difficulty', 'value' => (int)$settings['captchaMaxNumber']]);
            ?></div>
            <div class="nl-help">Je stärker, desto länger rechnet der Browser beim Absenden (mittel: meist unter einer Sekunde).</div>

            <?php foreach (['maxConfirmationMailsPerIpPerHour', 'maxConfirmationMailsPerDay', 'minSeconds', 'maxSeconds'] as $key) { ?>
                <label for="settings-<?php echo h($key); ?>"><?php echo h($labels[$key]); ?></label>
                <div><?php echo $this->Form->number('Settings.' . $key, ['id' => 'settings-' . $key, 'value' => (int)$settings[$key], 'min' => 0]); ?></div>
            <?php } ?>
            <div class="nl-help">Standard: 1 Mail je IP und Stunde, 20 Mails in 24 Stunden, 3 bis 7200 Sekunden. 0 bei den Mails bedeutet: keine Bestätigungsmails über die Website.</div>
        </div>
        <div class="nl-form-actions">
            <?php echo $this->Form->button('<i class="fas fa-check"></i> Einstellungen speichern', ['class' => 'btn btn-success', 'escapeTitle' => false]); ?>
        </div>
        <?php echo $this->Form->end(); ?>
    </section>

    <section>
        <h2>IP-Adresse prüfen</h2>
        <?php echo $this->Form->create(null, ['type' => 'get', 'url' => $url, 'class' => 'nl-inline-form', 'id' => 'nl-check-ip']); ?>
            <div>
                <label for="check-ip">IP-Adresse</label>
                <?php echo $this->Form->text('checkIp', ['id' => 'check-ip', 'value' => $checkIp, 'placeholder' => 'z. B. 2a01:e5c0:97b3::2']); ?>
            </div>
            <?php echo $this->Form->button('Prüfen', ['class' => 'btn btn-outline-light']); ?>
        <?php echo $this->Form->end(); ?>
        <?php if ($checkResult !== null) { ?>
            <div class="nl-box" id="nl-check-result" style="margin-top:8px;">
                <code><?php echo h((string)$checkResult['ip']); ?></code>:
                <b><?php echo h((string)$checkResult['verdict']); ?></b>
                <?php if ($checkResult['valid']) { ?>
                    &nbsp; Land laut Länderdaten: <b><?php echo h((string)($checkResult['country'] ?? 'unbekannt')); ?></b>
                    <?php if ($checkResult['rule'] !== null) { ?>&nbsp; Regel: <code><?php echo h((string)$checkResult['rule']); ?></code><?php } ?>
                <?php } ?>
            </div>
        <?php } ?>
    </section>

    <section id="nl-ip-rules">
        <h2>Bereich hinzufügen</h2>
        <?php echo $this->Form->create(null, ['url' => $url . '/add-rule', 'class' => 'nl-inline-form', 'id' => 'nl-add-rule']); ?>
            <div>
                <label for="rule-list">Liste</label>
                <?php echo $this->Form->select('Rule.list', $listLabels, ['id' => 'rule-list', 'value' => (string)($formData['list'] ?? NewsletterIpFilter::LIST_BLOCK)]); ?>
            </div>
            <div>
                <label for="rule-cidr">Bereich (CIDR) oder einzelne Adresse</label>
                <?php echo $this->Form->text('Rule.cidr', ['id' => 'rule-cidr', 'value' => (string)($formData['cidr'] ?? ''), 'placeholder' => 'z. B. 45.14.165.0/24', 'maxlength' => 49, 'required' => true]); ?>
                <?php if (isset($formErrors['cidr'])) { ?><div class="nl-field-error"><?php echo h($formErrors['cidr']); ?></div><?php } ?>
            </div>
            <div>
                <label for="rule-note">Notiz</label>
                <?php echo $this->Form->text('Rule.note', ['id' => 'rule-note', 'value' => (string)($formData['note'] ?? ''), 'maxlength' => 255, 'placeholder' => 'z. B. Bot-Welle 23.12.2026']); ?>
                <?php if (isset($formErrors['note'])) { ?><div class="nl-field-error"><?php echo h($formErrors['note']); ?></div><?php } ?>
            </div>
            <?php echo $this->Form->hidden('redirect', ['value' => $url]); ?>
            <?php echo $this->Form->button('<i class="fas fa-plus"></i> Hinzufügen', ['class' => 'btn btn-success', 'escapeTitle' => false]); ?>
        <?php echo $this->Form->end(); ?>
        <p class="nl-hint" style="margin-top:6px;">Einzelne Adresse = /32 (IPv4) bzw. /128 (IPv6). Die Ausnahmeliste geht vor: Adressen darin dürfen sich immer anmelden,
            auch aus anderen Ländern oder aus einem gesperrten Bereich.</p>

        <h2>Sperrliste</h2>
        <?php echo $renderRules($blockRules, 'Keine gesperrten Bereiche.'); ?>

        <h2>Ausnahmeliste (immer erlaubt)</h2>
        <?php echo $renderRules($allowRules, 'Keine Ausnahmen.'); ?>
    </section>
</div>
