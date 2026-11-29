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
<div id="login-otp-verify-form" class="form">

    <h1><?php echo $title_for_layout; ?></h1>

    <p><?php echo __('Enter_the_code_sent_by_email'); ?></p>

    <?php
        echo $this->Form->create(null, [
            'url' => $this->Url->build(['controller' => 'Customers', 'action' => 'loginOtpVerify']),
            'id' => 'LoginOtpVerifyForm',
            'novalidate' => 'novalidate',
        ]);
        echo $this->Form->control('code', [
            'label' => __('One_time_code'),
            'type' => 'text',
            'maxlength' => 6,
            'autocomplete' => 'one-time-code',
            'inputmode' => 'numeric',
        ]);
    ?>

    <div class="sc"></div>
    <button type="submit" class="btn btn-outline-light"><i class="fas fa-sign-in-alt"></i> <?php echo __('Sign_in'); ?></button>

    <?php echo $this->Form->end(); ?>

    <div class="sc"></div>
    <p><a href="<?php echo $this->Url->build(['controller' => 'Customers', 'action' => 'loginOtp']); ?>"><?php echo __('Request_new_code'); ?></a></p>
    <p><a href="<?php echo $this->Slug->getLogin(); ?>"><?php echo __('Sign_in_with_password'); ?></a></p>

</div>
<div class="sc"></div>
