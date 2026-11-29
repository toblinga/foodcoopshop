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

$this->element('addScript', ['script' =>
    Configure::read('app.jsNamespace').".Helper.init();"
]);
?>
<div id="login-otp-form" class="form">

    <h1><?php echo $title_for_layout; ?></h1>

    <p><?php echo __('Please_enter_your_email_address_and_click_on_send_button.'); ?></p>

    <?php
        echo $this->Form->create(null, [
            'url' => $this->Url->build(['controller' => 'Customers', 'action' => 'loginOtp']),
            'id' => 'LoginOtpForm',
            'novalidate' => 'novalidate',
        ]);
        echo $this->Form->control('email', ['label' => __('Email')]);
    ?>

    <div class="sc"></div>
    <button type="submit" class="btn btn-outline-light"><i class="fas fa-envelope"></i> <?php echo __('Send_one_time_code'); ?></button>

    <?php echo $this->Form->end(); ?>

    <div class="sc"></div>
    <p><a href="<?php echo $this->Slug->getLogin(); ?>"><?php echo __('Sign_in_with_password'); ?></a></p>

</div>
<div class="sc"></div>
