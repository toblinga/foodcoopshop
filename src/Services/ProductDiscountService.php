<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
namespace App\Services;

use App\Model\Entity\Customer;
use App\Model\Entity\Product;
use Cake\Chronos\ChronosDate;
use Cake\I18n\Date;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\TableRegistry;
use Cake\Routing\Router;

/**
 * Aktion mit Rabatt in Prozent ("Aktion") für Produkte.
 *
 * Regeln:
 * - Die Aktion steht am Produkt (fcs_product.discount_percent, discount_from, discount_to) und gilt für alle Varianten.
 * - Sie gilt, wenn ein Prozentsatz gesetzt ist und der heutige Tag im Zeitraum liegt (von/bis jeweils einschließlich,
 *   jede Grenze optional). Kein Cronjob: Außerhalb des Zeitraums greift sie einfach nicht.
 * - Maßgeblich ist der Bestellzeitpunkt: Katalog, Warenkorb und Bestellung rechnen jeweils mit "jetzt".
 * - Rabatt auf den Bruttopreis je Stück (auf 2 Nachkommastellen gerundet) bzw. auf den Grundpreis (Preis pro Einheit,
 *   auf 4 Nachkommastellen, wie der Grundpreis gespeichert wird). Der Nettopreis wird aus dem rabattierten Bruttopreis
 *   zurückgerechnet, die Steuer je Position rechnet FCS danach wie sonst auch.
 * - Pfand wird nie rabattiert.
 * - Nur für den normalen Verkaufspreis (Gäste und Mitglieder mit Einkaufspreis "Verkaufspreis"); wer zum
 *   Einkaufspreis oder zum Nullpreis einkauft, bekommt keinen zusätzlichen Rabatt.
 */
class ProductDiscountService
{

    public const MIN_PERCENT = 0.01;
    public const MAX_PERCENT = 99.99;

    public static function isActive(
        mixed $percent,
        ?ChronosDate $from,
        ?ChronosDate $to,
        ?ChronosDate $day = null,
        ): bool
    {
        if ($percent === null || $percent === '' || (float) $percent <= 0) {
            return false;
        }
        $day = $day ?? Date::now();
        $dayString = $day->format('Y-m-d');
        if ($from !== null && $from->format('Y-m-d') > $dayString) {
            return false;
        }
        if ($to !== null && $to->format('Y-m-d') < $dayString) {
            return false;
        }
        return true;
    }

    /**
     * Rabatt in Prozent, der jetzt für das Produkt gilt, sonst null (unabhängig vom eingeloggten Mitglied).
     */
    public static function getActivePercent(Product $product, ?ChronosDate $day = null): ?float
    {
        $percent = $product->discount_percent ?? null;
        if (!self::isActive($percent, $product->discount_from ?? null, $product->discount_to ?? null, $day)) {
            return null;
        }
        return (float) $percent;
    }

    /**
     * Rabatt, der jetzt für das aktuelle Mitglied gilt (berücksichtigt den Einkaufspreis des Mitglieds).
     */
    public static function getPercentForCurrentCustomer(Product $product): ?float
    {
        if (!self::isApplicableForCurrentIdentity()) {
            return null;
        }
        return self::getActivePercent($product);
    }

    public static function isApplicableForCurrentIdentity(): bool
    {
        $request = Router::getRequest();
        if ($request === null) {
            return true;
        }
        $identity = $request->getAttribute('identity');
        if ($identity === null) {
            return true;
        }
        $shoppingPrice = $identity->shopping_price ?? Customer::SELLING_PRICE;
        return $shoppingPrice == Customer::SELLING_PRICE;
    }

    public static function applyToGrossPrice(float|string $grossPrice, float $percent): float
    {
        return round((float) $grossPrice * (100 - $percent) / 100, 2);
    }

    public static function applyToPricePerUnit(float|string|null $priceInclPerUnit, float $percent): float
    {
        return round((float) $priceInclPerUnit * (100 - $percent) / 100, 4);
    }

    /**
     * Nettopreis je Stück nach Rabatt: Brutto berechnen, Rabatt auf Brutto, wieder auf Netto zurückrechnen.
     * So stimmt der angezeigte Bruttopreis exakt mit dem verrechneten überein.
     */
    public static function getDiscountedNetPrice(float|string|null $netPrice, float|string $taxRate, float $percent): float
    {
        $productsTable = TableRegistry::getTableLocator()->get('Products');
        $grossPrice = $productsTable->getGrossPrice($netPrice, $taxRate);
        return $productsTable->getNetPrice(self::applyToGrossPrice($grossPrice, $percent), $taxRate);
    }

    /**
     * Netto und Steuer eines Positionspreises wie in ChangeSellingPriceService::changeOrderDetailPriceDepositTax().
     *
     * @return array{net: float, tax_unit: float, tax_total: float}
     */
    public static function splitGrossTotal(float $grossTotal, float|int $amount, float|string $taxRate): array
    {
        $productsTable = TableRegistry::getTableLocator()->get('Products');
        if ($amount == 0) {
            return ['net' => $grossTotal, 'tax_unit' => 0.0, 'tax_total' => 0.0];
        }
        $unitPriceExcl = $productsTable->getNetPrice($grossTotal / $amount, $taxRate);
        $unitTaxAmount = $productsTable->getUnitTax($grossTotal, $unitPriceExcl, $amount);
        $totalTaxAmount = $unitTaxAmount * $amount;
        return [
            'net' => $grossTotal - $totalTaxAmount,
            'tax_unit' => $unitTaxAmount,
            'tax_total' => $totalTaxAmount,
        ];
    }

    /**
     * @template T of array|\Cake\Datasource\EntityInterface
     * @param SelectQuery<T> $query
     * @return SelectQuery<T>
     */
    public static function addActiveDiscountCondition(SelectQuery $query, string $alias = 'Products'): SelectQuery
    {
        $today = Date::now()->format('Y-m-d');
        $query->where([
            $alias . '.discount_percent >' => 0,
            'OR' => [
                $alias . '.discount_from IS' => null,
                $alias . '.discount_from <=' => $today,
            ],
        ]);
        $query->where([
            'OR' => [
                $alias . '.discount_to IS' => null,
                $alias . '.discount_to >=' => $today,
            ],
        ]);
        return $query;
    }

    /**
     * Status für Anzeige und API: active (gilt jetzt), planned (beginnt später), expired (abgelaufen), none.
     */
    public static function getStatus(Product|\stdClass $product, ?ChronosDate $day = null): string
    {
        $percent = $product->discount_percent ?? null;
        if ($percent === null || (float) $percent <= 0) {
            return 'none';
        }
        $from = self::toDate($product->discount_from ?? null);
        $to = self::toDate($product->discount_to ?? null);
        if (self::isActive($percent, $from, $to, $day)) {
            return 'active';
        }
        $dayString = ($day ?? Date::now())->format('Y-m-d');
        if ($from !== null && $from->format('Y-m-d') > $dayString) {
            return 'planned';
        }
        return 'expired';
    }

    /**
     * Datum aus Entity (Date) oder aus der Admin-Produktliste (dort teils als Text).
     */
    public static function toDate(mixed $value): ?Date
    {
        if ($value instanceof Date) {
            return $value;
        }
        if ($value instanceof ChronosDate) {
            return new Date($value->format('Y-m-d'));
        }
        if ($value instanceof \DateTimeInterface) {
            return new Date($value->format('Y-m-d'));
        }
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value)) {
            return new Date(substr($value, 0, 10));
        }
        return null;
    }

    public static function formatPercentLabel(float|string $percent): string
    {
        $numberHelper = \Cake\Core\Configure::read('app.numberHelper');
        $percent = (float) $percent;
        $decimals = abs($percent - round($percent)) < 0.00001 ? 0 : (abs($percent * 10 - round($percent * 10)) < 0.0001 ? 1 : 2);
        return '−' . $numberHelper->formatAsDecimal($percent, $decimals) . ' %';
    }

}
