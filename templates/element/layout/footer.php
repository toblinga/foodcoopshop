<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 2.5.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @author        Mario Rothauer <office@foodcoopshop.com>
 * @copyright     Copyright (c) Mario Rothauer, https://www.rothauer-it.com
 * @link          https://www.foodcoopshop.com
 */
use Cake\Core\Configure;
use App\Services\OrderCustomerService;

    echo $this->element('localizedJavascript');
    echo $this->element('renderJs', ['configs' => ['frontend']]);

    // Schneeeffekt: nur laden, wenn der Admin-Schalter aktiv ist und heute im Zeitraum liegt (leer = keine Begrenzung)
    if (Configure::read('appDb.FCS_SNOW_EFFECT_ENABLED')) {
        $snowToday = date('Y-m-d');
        $snowFrom = (string) Configure::read('appDb.FCS_SNOW_EFFECT_FROM');
        $snowTo = (string) Configure::read('appDb.FCS_SNOW_EFFECT_TO');
        if (($snowFrom === '' || $snowFrom <= $snowToday) && ($snowTo === '' || $snowTo >= $snowToday)) {
            echo $this->Html->script('snow-effect.js');
        }
    }


    if (OrderCustomerService::isOrderForDifferentCustomerMode()) {
        $this->element('addScript', ['script' =>
            Configure::read('app.jsNamespace').".Helper.initShowLoaderOnContentChange();"
        ]);
    }

    if ($isMobile) {
        echo '<div class="is-mobile-detector"></div>';
        echo $this->Html->script(['/node_modules/slidebars/dist/slidebars.min']);

        // add script BEFORE all scripts that are loaded in views (block)
        echo $this->MyHtml->scriptBlock(
            $this->Html->wrapJavascriptBlock($mobileInitFunction),
            ['inline' => true]
        );
    }

    if ($isSafari) {
        echo $this->MyHtml->scriptBlock(
            $this->Html->wrapJavascriptBlock(Configure::read('app.jsNamespace') . ".Helper.applySafariFixForMenu();"),
            ['inline' => true]
        );
    }

    $scripts = $this->fetch('script');
    if ($scripts != '') {
        echo $this->Html->wrapJavascriptBlock($scripts);
    }

?>
<div id="cookies-eu-banner">
    <p><b><?php echo __('This_page_uses_cookies'); ?></b></p>
    <p><?php echo __('Cookies_explaination_text'); ?></p>
    <div class="cookies-eu-buttons">
        <button id="cookies-eu-accept"><?php echo __('Accept_cookies'); ?></button>
        <button id="cookies-eu-reject"><?php echo __('Only_necessary_cookies'); ?></button>
    </div>
</div>

</body>
</html>