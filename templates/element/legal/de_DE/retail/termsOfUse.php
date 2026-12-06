<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 3.2.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @author        Mario Rothauer <office@foodcoopshop.com>
 * @copyright     Copyright (c) Mario Rothauer, https://www.rothauer-it.com
 * @link          https://www.foodcoopshop.com
 */
use Cake\Core\Configure;

?>
<h1>Nutzungsbedingungen</h1>

<h2>Betreiber der Plattform</h2>

<p><?php echo $this->Html->getPlatformOwnerForLegalTexts(); ?></p>

<h2>1. Geltung</h2>

<p>1.1. Für alle gegenwärtigen und zukünftigen Leistungen, die der Betreiber im Rahmen seiner Internet-Dienstleistung unter der Domain lieblingsspeis.at für seine Nutzer erbringt (im Folgenden gemeinsam kurz: die Leistung), gelten ausschließlich die nachfolgenden Bedingungen.</p>

<p>1.2. Geschäftsbedingungen des Nutzers kommen nicht zur Anwendung.</p>

<h2>2. Leistungen und Entgelte</h2>

<p>2.1. Der Vertrag über die Waren und Dienstleistungen kommt ausschließlich zwischen dem Nutzer und dem Betreiber der Plattform zustande.</p>

<p>2.2. Mit der Bestellung über die Plattform reserviert der Nutzer die bestellten Waren verbindlich und verpflichtet sich, diese zum angegebenen Abholtermin im Geschäft abzuholen. Der Kaufvertrag kommt bei der Abholung im Geschäft zustande. Nicht abgeholte Waren können dem Nutzer in Rechnung gestellt werden, sofern es sich um verderbliche oder eigens bestellte Ware handelt.</p>

<p>2.3. Das Angebot des Betreibers ist aufgrund des teilweise schwankenden Angebotes (saisonal bedingt/unbeständige Mengen aufgrund Lieferanten-Kleinbetriebe) unverbindlich. Sollten einzelne Artikel nicht lieferbar sein, kommt der Vertrag nur über die lieferbaren Artikel zustande. Der Betreiber wird den Nutzer ehestmöglich über nicht lieferbare Artikel informieren, im Falle nicht gelieferter Waren behält sich der Betreiber aufgrund der kurzen Zeitspanne zwischen Lieferung und Ausgabe der Ware vor, den Nutzer erst bei Abholung über die nicht lieferbaren Artikel zu informieren. Im Falle von Nicht- oder nur teilweiser Verfügbarkeit von Waren einer Bestellung behält sich der Betreiber vor, die Bestellung abzulehnen und nicht zu leisten.</p>

<p>2.4. Im Falle einer Bestellung alkoholhaltiger Artikel steht der Nutzer dafür ein, dass er zum Zeitpunkt der Bestellung das 18. Lebensjahr bereits vollendet hat.</p>

<p>2.5. Die auf der Website angegebenen Preise verstehen sich inklusive der gesetzlichen Umsatzsteuer. Da die Waren im Geschäft abgeholt werden, fallen keine Versandkosten an. Allfällige weitere Kosten (etwa Pfand) sind gesondert ausgewiesen.</p>

<p>2.6. Die Bezahlung erfolgt bei der Abholung im Geschäft bar oder mit gängigen Zahlungskarten (z. B. Bankomat- oder Kreditkarte). Bei größeren Beträgen ist nach Absprache mit dem Betreiber auch der Kauf auf Rechnung möglich.</p>

<p>2.7. Vor Abgabe der Vertragserklärung werden die Gesamtkosten dargestellt.</p>

<h2>3. Schadenersatz und Gewährleistung</h2>

<p>3.1. Für Schäden infolge schuldhafter Vertragsverletzung haftet der Betreiber bei eigenem Verschulden oder dem eines Erfüllungsgehilfen nur für Vorsatz oder grobe Fahrlässigkeit. Dies gilt nicht für Schäden an der Person.</p>

<h2>4. Rücktrittsrecht und Streitbeilegung</h2>

<p>4.1. Der Kaufvertrag wird nicht im Fernabsatz, sondern bei der Abholung im Geschäft geschlossen. Ein Rücktrittsrecht nach dem Fern- und Auswärtsgeschäfte-Gesetz (FAGG) besteht daher nicht.</p>

<p>4.2. Zur außergerichtlichen Streitbeilegung durch eine unparteiische Schlichtungsstelle kann sich der Nutzer an den Internet Ombudsmann (<a href="https://www.ombudsmann.at" target="_blank">www.ombudsmann.at</a>) wenden.</p>

<p>4.3. Die E-Mail-Adresse des Betreibers ergibt sich aus dessen Impressum.</p>

<h2>5. Schlussbestimmungen</h2>

<p>5.1. Erfüllungsort für alle Leistungen aus diesem Vertrag ist <?php echo $this->Html->getAddressFromAddressConfiguration(); ?>.</p>

<p>5.2. Für Rechtsstreitigkeiten aus diesem Vertrag gilt ausschließlich österreichisches Recht. Die Anwendung des UN-Kaufrechts, der Verweisungsnormen des IPRG und der VO (EG) Nr. 593/2008 des Europäischen Parlaments und des Rates vom 17. Juni 2008 über das auf vertragliche Schuldverhältnisse anzuwendende Recht (Rom I-Verordnung) ist ausgeschlossen.</p>

<?php if ($this->Html->paymentIsCashless()) { ?>
<h2>6. Guthabenkonto</h2>

<p>6.1. Sämtliche Leistungen werden entweder von einem Guthabenkonto abgebucht oder bar verrechnet. Das Guthabenkonto wird vom Betreiber verwaltet, der Nutzer kann jederzeit auf das Guthabenkonto Beträge einbezahlen.
<?php if (Configure::read('appDb.FCS_MINIMAL_CREDIT_BALANCE') < 0) { ?>
    Auch bei einem negativen Kontostand sind weitere Bestellungen möglich.
<?php } ?>

<p>6.2. Der Nutzer hat jederzeit das Recht, die Auszahlung des Guthabenkontos zu verlangen, der Betreiber wird die Auszahlung innerhalb eines Monats auf das vom Nutzer bekanntgegebene Konto mittels Überweisung durchführen.</p>
<?php } ?>
