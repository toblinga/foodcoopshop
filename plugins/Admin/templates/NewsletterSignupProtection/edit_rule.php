<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @var \App\View\AppView $this
 * @var array<string, mixed> $rule
 * @var array<string, string> $errors
 * @var array<string, string> $listLabels
 * @var string $title_for_layout
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
use Admin\Controller\NewsletterSignupProtectionController;
use Cake\Core\Configure;

$this->element('addScript', ['script' => Configure::read('app.jsNamespace') . '.Admin.init();']);
echo $this->element('Newsletter/adminTabs', ['active' => 'anmeldeschutz']);
$url = NewsletterSignupProtectionController::URL;
?>
<style>
    .nl-rule-edit { max-width: 560px; }
    .nl-rule-edit label { display: block; font-weight: normal; margin: 10px 0 2px; }
    .nl-rule-edit input[type=text], .nl-rule-edit select { width: 100%; }
    .nl-rule-edit .nl-field-error { color: #b3261e; font-size: 12px; }
    .nl-rule-edit .nl-form-actions { margin-top: 14px; }
</style>
<div id="newsletterSignupProtectionEdit" class="nl-rule-edit">
    <div class="filter-container">
        <h1><?php echo h($title_for_layout); ?></h1>
    </div>
    <?php echo $this->Form->create(null, ['url' => $url . '/edit-rule/' . (int)$rule['id']]); ?>
        <label for="rule-list">Liste</label>
        <?php echo $this->Form->select('Rule.list', $listLabels, ['id' => 'rule-list', 'value' => (string)$rule['list']]); ?>
        <?php if (isset($errors['list'])) { ?><div class="nl-field-error"><?php echo h($errors['list']); ?></div><?php } ?>
        <label for="rule-cidr">Bereich (CIDR) oder einzelne Adresse</label>
        <?php echo $this->Form->text('Rule.cidr', ['id' => 'rule-cidr', 'value' => (string)$rule['cidr'], 'maxlength' => 49, 'required' => true]); ?>
        <?php if (isset($errors['cidr'])) { ?><div class="nl-field-error"><?php echo h($errors['cidr']); ?></div><?php } ?>
        <label for="rule-note">Notiz</label>
        <?php echo $this->Form->text('Rule.note', ['id' => 'rule-note', 'value' => (string)$rule['note'], 'maxlength' => 255]); ?>
        <?php if (isset($errors['note'])) { ?><div class="nl-field-error"><?php echo h($errors['note']); ?></div><?php } ?>
        <div class="nl-form-actions">
            <?php echo $this->Form->button('<i class="fas fa-check"></i> Speichern', ['class' => 'btn btn-success', 'escapeTitle' => false]); ?>
            <?php echo $this->Html->link('Abbrechen', $url, ['class' => 'btn btn-outline-light']); ?>
        </div>
    <?php echo $this->Form->end(); ?>
</div>
