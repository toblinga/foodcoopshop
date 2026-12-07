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
use Cake\Core\Configure;

$this->element('addScript', ['script' => Configure::read('app.jsNamespace') . '.Admin.init();']);
echo $this->element('Newsletter/adminTabs', ['active' => 'rueckmeldungen']);
$fmt = fn($d) => $d ? $d->format('d.m.Y H:i') : '';
?>
<div id="newsletterSesEvents">
    <div class="filter-container">
        <?php echo $this->Form->create(null, ['type' => 'get', 'url' => '/admin/newsletter-ses-events']); ?>
            <h1><?php echo $title_for_layout; ?></h1>
            <?php
            echo $this->Form->control('q', ['label' => '', 'placeholder' => __('Adresse'), 'value' => $q, 'type' => 'search']);
            echo $this->Form->control('type', ['label' => '', 'empty' => __('Alle Arten'), 'options' => $typeFilters, 'value' => $type]);
            echo $this->Form->control('mail_type', ['label' => '', 'empty' => __('Alle Mailtypen'), 'options' => $mailTypeFilters, 'value' => $mailType]);
            echo $this->Form->button(__('Suchen'), ['class' => 'btn btn-outline-light']);
            ?>
        <?php echo $this->Form->end(); ?>
    </div>
    <p style="color:#6b6b6b;margin:4px 0 10px;">
        <?php
        echo __('Ses_feedback_retention_hint_{0}', [$retentionDays]);
        if ($identity->isSuperadmin()) {
            echo ' ' . $this->Html->link(__('Mail_log_change_setting'), $this->Slug->getConfigurationEdit('FCS_SES_FEEDBACK_RETENTION_DAYS'));
        }
        ?>
    </p>

<?php
$this->Paginator->setPaginated($events);
echo '<table class="list nl-responsive">';
echo '<tr class="sort">';
echo '<th>' . __('Datum') . '</th>';
echo '<th>' . __('Art') . '</th>';
echo '<th class="stretch">' . __('Adresse') . '</th>';
echo '<th>' . __('Mailtyp') . '</th>';
echo '</tr>';
$i = 0;
foreach ($events as $e) {
    $i++;
    // mail_type ist bei Meldungen ohne SES-Tag null: nie als Array-Schluessel verwenden (PHP 8.5)
    $mailType = (string)$e->mail_type;
    $mailTypeLabel = $mailType === '' ? __('nicht markiert') : ($mailTypeLabels[$mailType] ?? $mailType);
    $type = (string)$e->type;
    echo '<tr class="data">';
    echo '<td>' . h($fmt($e->created)) . '</td>';
    echo '<td>' . h($typeLabels[$type] ?? $type) . '</td>';
    echo '<td>' . h($e->email) . '</td>';
    echo '<td>' . h($mailTypeLabel) . '</td>';
    echo '</tr>';
}
if ($i === 0) {
    echo '<tr><td colspan="4">' . __('Keine Rückmeldungen gefunden.') . '</td></tr>';
}
echo '<tr><td colspan="4"><b>' . $i . '</b> ' . __('von') . ' ' . $this->Paginator->counter('{{count}}') . ' ' . __('Einträgen');
if ($this->Paginator->hasPage(2)) {
    echo ' <ul class="nl-pages">' . $this->Paginator->prev('‹ ' . __('zurück')) . $this->Paginator->numbers() . $this->Paginator->next(__('weiter') . ' ›') . '</ul>';
}
echo '</td></tr>';
echo '</table>';
?>
</div>
