<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 1.0.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @author        Mario Rothauer <office@foodcoopshop.com>
 * @copyright     Copyright (c) Mario Rothauer, https://www.rothauer-it.com
 * @link          https://www.foodcoopshop.com
 */
use Cake\Core\Configure;

$this->element('addScript', ['script' =>
    Configure::read('app.jsNamespace').".Helper.init();".
    Configure::read('app.jsNamespace').".ModalImage.init('.c1 a.open-with-modal');"
]);
?>

<h1><?php echo __('Manufacturers'); ?>
<?php
if (Configure::read('appDb.FCS_SHOW_PRODUCTS_FOR_GUESTS') || $identity !== null) {
    echo '<span>'.$manufacturers->count() . ' ' . __('found') . '</span>';
}
?>
</h1>

<?php

echo '<div class="manufacturers-wrapper">';

    foreach ($manufacturers as $manufacturer) {
        echo $this->element('manufacturerCard', [
            'manufacturer' => $manufacturer,
        ]);
    }

echo '</div>';

?>
