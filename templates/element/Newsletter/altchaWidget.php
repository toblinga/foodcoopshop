<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * ALTCHA-Widget (Proof-of-Work) für die öffentlichen Newsletter-Formulare. Muss innerhalb des Formulars stehen.
 * Unsichtbar bis zum Absenden: Erst beim Klick auf den Button rechnet der Browser kurz (Anzeige "Wird überprüft"
 * schwebend beim Button), danach wird das Formular abgeschickt. Kein Drittanbieter, keine Cookies; das Script liegt
 * unter webroot/js/vendor/altcha. Prüfung: NewsletterCaptchaService.
 *
 * @var \App\View\AppView $this
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
use App\Services\Newsletter\NewsletterCaptchaService;

if (!NewsletterCaptchaService::isEnabled()) {
    return;
}
// das Widget legt das versteckte Feld erst im Browser an
$this->Form->unlockField('Newsletter.' . NewsletterCaptchaService::FIELD);
$challenge = (string)json_encode(NewsletterCaptchaService::createChallenge());
$configuration = (string)json_encode(['hideLogo' => true, 'hideFooter' => true, 'floatingPlacement' => 'top']);
?>
<altcha-widget class="newsletter-altcha" name="Newsletter[<?php echo NewsletterCaptchaService::FIELD; ?>]"
    challenge="<?php echo h($challenge); ?>" auto="onsubmit" display="floating" language="de"
    configuration="<?php echo h($configuration); ?>"></altcha-widget>
<noscript><p class="newsletter-hint">Für das Absenden dieses Formulars wird JavaScript benötigt (Schutz vor automatisierten Anmeldungen).</p></noscript>
<?php
echo $this->Html->script('vendor/altcha/altcha.min', ['type' => 'module', 'block' => false, 'once' => true]);
echo $this->Html->script('newsletter-altcha', ['type' => 'module', 'block' => false, 'once' => true]);
