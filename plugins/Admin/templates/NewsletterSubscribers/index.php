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
use App\Model\Table\NewsletterSuppressionsTable;
use Cake\Core\Configure;

$this->element('addScript', ['script' => Configure::read('app.jsNamespace') . '.Admin.init();']);
echo $this->element('Newsletter/adminTabs', ['active' => 'subscribers']);
$fmt = fn($d) => $d ? $d->format('d.m.Y H:i') : '';
$query = array_filter(['q' => $q, 'status' => $status, 'source' => $source]);
?>
<div id="newsletterSubscribers">
    <div class="filter-container">
        <?php echo $this->Form->create(null, ['type' => 'get', 'url' => '/admin/newsletter-subscribers']); ?>
            <h1><?php echo $title_for_layout; ?></h1>
            <?php
            echo $this->Form->control('q', ['label' => '', 'placeholder' => 'Name oder E-Mail', 'value' => $q, 'type' => 'search']);
            echo $this->Form->control('status', ['label' => '', 'empty' => 'Alle Status', 'options' => $statusLabels, 'value' => $status]);
            echo $this->Form->control('source', ['label' => '', 'empty' => 'Alle Quellen', 'options' => $sourceLabels, 'value' => $source]);
            echo $this->Form->button('Suchen', ['class' => 'btn btn-outline-light']);
            ?>
            <div class="right">
                <?php
                $parts = [];
                foreach ($statusLabels as $k => $label) {
                    $parts[] = '<span class="nl-badge ' . $k . '">' . h($label) . ': ' . (int)($counts[$k] ?? 0) . '</span>';
                }
                echo implode(' ', $parts);
                echo ' ' . $this->Html->link('<i class="fas fa-file-csv ok"></i> CSV-Export', '/admin/newsletter-subscribers/export' . ($query ? '?' . http_build_query($query) : ''), [
                    'class' => 'btn btn-outline-light', 'escape' => false, 'title' => 'Aktuelle Auswahl als CSV herunterladen',
                ]);
                ?>
            </div>
        <?php echo $this->Form->end(); ?>
    </div>

<?php
$this->Paginator->setPaginated($subscribers);
echo '<table class="list nl-responsive">';
echo '<tr class="sort">';
echo '<th class="stretch">' . $this->Paginator->sort('NewsletterSubscribers.email', 'E-Mail') . '</th>';
echo '<th>' . $this->Paginator->sort('NewsletterSubscribers.first_name', 'Name') . '</th>';
echo '<th>' . $this->Paginator->sort('NewsletterSubscribers.status', 'Status') . '</th>';
echo '<th>' . $this->Paginator->sort('NewsletterSubscribers.source', 'Quelle') . '</th>';
echo '<th>' . $this->Paginator->sort('NewsletterSubscribers.consent_at', 'Einwilligung') . '</th>';
echo '<th>Bestätigt / abgemeldet</th>';
echo '<th>Gesperrt (SES)</th>';
echo '<th></th>';
echo '</tr>';
$i = 0;
foreach ($subscribers as $s) {
    $i++;
    echo '<tr class="data' . ($s->status === 'active' ? '' : ' deactivated') . '">';
    echo '<td>' . h($s->email) . ($s->id_customer ? ' <i class="fas fa-user ok" title="mit Kundenkonto verknüpft"></i>' : '') . '</td>';
    echo '<td>' . h(trim($s->first_name . ' ' . $s->last_name)) . '</td>';
    echo '<td><span class="nl-badge ' . h($s->status) . '">' . h($statusLabels[$s->status] ?? $s->status) . '</span></td>';
    echo '<td>' . h($sourceLabels[$s->source] ?? $s->source) . '</td>';
    $ip = (string)$s->consent_ip;
    echo '<td title="' . h((string)$s->consent_text) . '">' . $fmt($s->consent_at) . ($ip !== '' ? '<br /><small>' . h($ip) . '</small>' : '');
    if ($ip !== '' && isset($blockedIps[$ip])) {
        echo '<br /><span class="nl-badge bounced" title="IP-Sperre im Anmeldeschutz">IP gesperrt: ' . h($blockedIps[$ip]) . '</span>';
    }
    echo '</td>';
    echo '<td>' . ($s->unsubscribed_at ? 'abgemeldet ' . $fmt($s->unsubscribed_at) : $fmt($s->confirmed_at)) . '</td>';
    $suppression = $suppressions[mb_strtolower((string)$s->email)] ?? null;
    echo '<td>';
    if ($suppression) {
        echo '<span class="nl-badge bounced">' . h(NewsletterSuppressionsTable::reasonLabel((string)$suppression->reason)) . '</span>';
        echo '<br /><small>seit ' . $fmt($suppression->created) . '</small>';
    }
    echo '</td>';
    echo '<td class="nl-actions">';
    if ($suppression) {
        echo $this->Form->postLink('<i class="fas fa-envelope-open ok"></i> Entsperren', '/admin/newsletter-subscribers/unsuppress/' . $s->id, [
            'class' => 'btn btn-outline-light', 'escape' => false,
            'confirm' => h($s->email) . ' wieder für den Newsletter freigeben? Die Adresse bekommt danach wieder Newsletter, sofern sie aktiv ist. Wenn sie erneut Bounces oder Beschwerden verursacht, wird sie wieder gesperrt.',
        ]);
    }
    if ($ip !== '' && !isset($blockedIps[$ip]) && ($suggestedRanges[$ip] ?? '') !== '') {
        echo '<button type="button" class="btn btn-outline-light nl-block-ip" data-ip="' . h($ip) . '" data-range="' . h($suggestedRanges[$ip]) . '"'
            . ' title="Anmeldungen aus diesem Adressbereich künftig still verwerfen">'
            . '<i class="fas fa-ban not-ok"></i> IP-Adressbereich sperren</button>';
    }
    if (in_array($s->status, ['active', 'pending'], true)) {
        echo $this->Form->postLink('<i class="fas fa-user-slash not-ok"></i> Abmelden', '/admin/newsletter-subscribers/unsubscribe/' . $s->id, [
            'class' => 'btn btn-outline-light', 'escape' => false,
            'confirm' => h($s->email) . ' vom Newsletter abmelden?',
        ]);
    }
    echo '</td>';
    echo '</tr>';
}
echo '<tr><td colspan="8"><b>' . $i . '</b> von ' . $this->Paginator->counter('{{count}}') . ' Einträgen';
if ($this->Paginator->hasPage(2)) {
    echo ' <ul class="nl-pages">' . $this->Paginator->prev('‹ zurück') . $this->Paginator->numbers() . $this->Paginator->next('weiter ›') . '</ul>';
}
echo '</td></tr>';
echo '</table>';
?>
<dialog id="nl-block-ip-dialog" class="nl-dialog" aria-labelledby="nl-block-ip-title">
    <?php echo $this->Form->create(null, ['url' => '/admin/newsletter-signup-protection/add-rule', 'id' => 'nl-block-ip-form']); ?>
        <h2 id="nl-block-ip-title">IP-Adressbereich sperren</h2>
        <p class="nl-dialog-text">Anmeldungen über die Website aus diesem Bereich werden künftig still verworfen (keine Bestätigungsmail).
            IP-Adresse der Anmeldung: <code class="nl-dialog-ip"></code></p>
        <?php echo $this->Form->hidden('Rule.list', ['value' => 'block']); ?>
        <?php echo $this->Form->hidden('redirect', ['value' => $this->getRequest()->getRequestTarget()]); ?>
        <label for="nl-block-ip-cidr">Bereich (vorgeschlagen: IPv4 /24, IPv6 /48, änderbar)</label>
        <?php echo $this->Form->text('Rule.cidr', ['id' => 'nl-block-ip-cidr', 'maxlength' => 49, 'required' => true]); ?>
        <label for="nl-block-ip-note">Notiz</label>
        <?php echo $this->Form->text('Rule.note', ['id' => 'nl-block-ip-note', 'maxlength' => 255, 'value' => 'Bot-Anmeldungen ' . date('d.m.Y')]); ?>
        <div class="nl-dialog-actions">
            <?php echo $this->Form->button('<i class="fas fa-ban"></i> Sperren', ['class' => 'btn btn-success', 'escapeTitle' => false]); ?>
            <button type="button" class="btn btn-outline-light nl-dialog-cancel">Abbrechen</button>
        </div>
        <p class="nl-dialog-text"><small>Alle Sperren und Ausnahmen: <a href="/admin/newsletter-signup-protection">Anmeldeschutz</a></small></p>
    <?php echo $this->Form->end(); ?>
</dialog>
<style>
    #newsletterSubscribers td.nl-actions { white-space: normal; min-width: 150px; }
    #newsletterSubscribers td.nl-actions .btn { margin: 2px 0; white-space: nowrap; }
    .nl-dialog { border: 1px solid #ccc; border-radius: 8px; padding: 16px 18px; max-width: 480px; width: calc(100% - 24px); box-sizing: border-box; }
    .nl-dialog::backdrop { background: rgba(0, 0, 0, .35); }
    .nl-dialog h2 { font-size: 18px; margin: 0 0 8px; }
    .nl-dialog label { display: block; font-weight: normal; margin: 10px 0 2px; }
    .nl-dialog input[type=text] { width: 100%; box-sizing: border-box; }
    .nl-dialog .nl-dialog-text { margin: 0 0 6px; word-break: break-word; }
    .nl-dialog .nl-dialog-actions { margin-top: 14px; display: flex; gap: 8px; flex-wrap: wrap; }
</style>
<script>
(function () {
    var dialog = document.getElementById('nl-block-ip-dialog');
    if (!dialog || typeof dialog.showModal !== 'function') {
        return;
    }
    document.querySelectorAll('.nl-block-ip').forEach(function (button) {
        button.addEventListener('click', function () {
            dialog.querySelector('.nl-dialog-ip').textContent = button.getAttribute('data-ip');
            dialog.querySelector('#nl-block-ip-cidr').value = button.getAttribute('data-range');
            dialog.showModal();
            dialog.querySelector('#nl-block-ip-cidr').focus();
        });
    });
    dialog.querySelector('.nl-dialog-cancel').addEventListener('click', function () {
        dialog.close();
    });
})();
</script>
</div>
