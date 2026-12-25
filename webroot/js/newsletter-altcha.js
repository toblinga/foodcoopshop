/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Deutsche Texte (Du-Form) für das ALTCHA-Widget der Newsletter-Formulare (siehe Element Newsletter/altchaWidget).
 * Wird als Modul nach webroot/js/vendor/altcha/altcha.min.js geladen.
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
if (globalThis.$altcha && globalThis.$altcha.i18n) {
    globalThis.$altcha.i18n.set('de', {
        ariaLinkLabel: 'Altcha (offizielle Website, öffnet in neuem Tab)',
        enterCode: 'Code eingeben',
        enterCodeAria: 'Gib den Code aus dem Bild ein. Drücke die Leertaste, um den Code anzuhören.',
        error: 'Die automatische Prüfung hat nicht geklappt. Bitte lade die Seite neu und versuche es noch einmal.',
        expired: 'Die Prüfung ist abgelaufen. Bitte lade die Seite neu.',
        footer: '',
        getAudioChallenge: 'Code als Audio abspielen',
        label: 'Schutz vor automatisierten Anmeldungen',
        loading: 'Lädt …',
        reload: 'Neuen Code anzeigen',
        verify: 'Prüfen',
        verificationRequired: 'Einen Moment bitte, die automatische Prüfung läuft noch.',
        verified: 'Geprüft',
        verifying: 'Wird geprüft …',
        waitAlert: 'Prüfung läuft … bitte kurz warten.',
        cancel: 'Abbrechen',
        close: 'Prüfung schließen',
        audioError: 'Das Audio konnte nicht abgespielt werden. Lass dir einen neuen Code anzeigen und versuche es noch einmal.',
        codeImageAlt: 'Bild mit dem einzugebenden Code',
        enterCodeFromImage: 'Gib bitte den Code aus dem Bild unten ein.'
    });
}
