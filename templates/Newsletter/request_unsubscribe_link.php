<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Abmeldeseite ohne Token: schickt den persönlichen Abmeldelink per E-Mail.
 * Gleiche Antwort für alle Adressen (keine Auskunft nach außen).
 *
 * @var \App\View\AppView $this
 * @var bool $done
 * @var string $error
 * @var string $formEmail
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
use App\Controller\NewsletterController;
use Cake\Core\Configure;

$this->element('addScript', ['script' =>
    Configure::read('app.jsNamespace') . ".Helper.init();"
]);
?>
<?php if (!$done) { ?>
<div class="newsletter-page">
    <h1>Vom Newsletter abmelden</h1>
    <p class="newsletter-page-lead">Gib die E-Mail-Adresse ein, mit der du den Newsletter bekommst. Wir schicken dir einen Link, mit dem du dich abmelden kannst.</p>
    <section class="newsletter-signup newsletter-signup-page">
        <div class="newsletter-signup-inner">
            <?php
            echo $this->Form->create(null, [
                'url' => '/newsletter/abmelden',
                'class' => 'newsletter-signup-form',
                'novalidate' => true,
                'id' => 'newsletter-unsubscribe-form',
            ]);
            ?>
            <div class="newsletter-field newsletter-field-email<?php echo $error !== '' ? ' has-error' : ''; ?>">
                <label for="newsletter-unsubscribe-email">E-Mail-Adresse</label>
                <?php echo $this->Form->email('Newsletter.email', [
                    'id' => 'newsletter-unsubscribe-email',
                    'required' => true,
                    'autocomplete' => 'email',
                    'inputmode' => 'email',
                    // kein Beispiel mit @: der Ausgabefilter der FCS würde es als Adresse verschleiern
                    'placeholder' => 'deine E-Mail-Adresse',
                    'value' => $formEmail,
                    'aria-invalid' => $error !== '' ? 'true' : 'false',
                ]); ?>
                <?php if ($error !== '') { ?>
                    <div class="newsletter-error" role="alert"><?php echo h($error); ?></div>
                <?php } ?>
            </div>
            <div class="newsletter-hp" aria-hidden="true">
                <label for="newsletter-unsubscribe-website">Bitte leer lassen</label>
                <?php echo $this->Form->text('Newsletter.' . NewsletterController::HONEYPOT_FIELD, [
                    'id' => 'newsletter-unsubscribe-website',
                    'tabindex' => '-1',
                    'autocomplete' => 'off',
                    'aria-hidden' => 'true',
                    'value' => '',
                ]); ?>
            </div>
            <?php echo $this->element('Newsletter/altchaWidget'); ?>
            <div class="newsletter-actions">
                <button type="submit" class="btn btn-success">Abmeldelink zuschicken</button>
            </div>
            <?php echo $this->Form->end(); ?>
        </div>
    </section>
    <p class="newsletter-hint">Tipp: In jeder Newsletter-Mail führt der Link „Abmelden“ direkt zur Abmeldung.</p>
</div>
<?php } else { ?>
<div class="newsletter-page newsletter-message">
    <h1>Schau in dein Postfach</h1>
    <p>Falls diese Adresse angemeldet ist, bekommst du gleich eine E-Mail mit deinem Abmeldelink.</p>
    <p>Abgemeldet bist du erst, wenn du den Link öffnest und dort auf „Jetzt abmelden“ klickst. Keine E-Mail bekommen? Schau bitte auch im Spam-Ordner nach.</p>
    <p><a class="btn btn-outline-light" href="/">Zur Startseite</a></p>
</div>
<?php } ?>
