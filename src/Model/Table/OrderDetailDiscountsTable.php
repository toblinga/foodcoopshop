<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Model\Entity\OrderDetailDiscount;
use App\Services\ProductDiscountService;
use Cake\Core\Configure;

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
 *
 * Rabatt einer Bestellposition aus einer Produkt-Aktion. Der tatsächlich zu zahlende Preis steht wie immer in
 * fcs_order_detail (total_price_tax_incl / _excl). Hier stehen der Prozentsatz und der Preis ohne Rabatt.
 *
 * Wird eine Position nachträglich geändert, wird der Preis ohne Rabatt nachgeführt:
 * - Anzahl geändert / Position auf ein anderes Mitglied aufgeteilt: anteilig wie der Preis der Position
 * - Gewicht geändert: aus dem Grundpreis ohne Rabatt
 * - Verkaufspreis des Produkts geändert (für offene Bestellungen): neuer Preis ist der Preis ohne Rabatt,
 *   der Rabatt der Bestellung bleibt erhalten
 * - Preis der Position von Hand geändert: der Rabatt-Eintrag wird gelöscht, der eingegebene Preis gilt
 *
 * @extends \App\Model\Table\AppTable<\App\Model\Entity\OrderDetailDiscount>
 */
class OrderDetailDiscountsTable extends AppTable
{

    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setPrimaryKey('id_order_detail');
        $this->belongsTo('OrderDetails', [
            'foreignKey' => 'id_order_detail',
        ]);
    }

    public function findByOrderDetailId(int $orderDetailId): ?OrderDetailDiscount
    {
        /** @var OrderDetailDiscount|null $discount */
        $discount = $this->find()->where(['id_order_detail' => $orderDetailId])->first();
        return $discount;
    }

    /**
     * Anzahl der Position geändert: Preis ohne Rabatt anteilig (wie EditProductAmountTrait den Preis rechnet).
     */
    public function changeAmount(OrderDetailDiscount $discount, float|int $oldAmount, float|int $newAmount, float|string $taxRate, ?int $targetOrderDetailId = null): void
    {
        if ($oldAmount == 0) {
            return;
        }
        $grossTotal = (float) $discount->original_total_price_tax_incl / $oldAmount * $newAmount;
        $split = ProductDiscountService::splitGrossTotal($grossTotal, $newAmount, $taxRate);
        $data = [
            'discount_percent' => $discount->discount_percent,
            'original_unit_price_tax_incl' => $discount->original_unit_price_tax_incl,
            'original_price_incl_per_unit' => $discount->original_price_incl_per_unit,
            'original_total_price_tax_incl' => $grossTotal,
            'original_total_price_tax_excl' => $split['net'],
        ];
        if ($targetOrderDetailId !== null && $targetOrderDetailId != $discount->id_order_detail) {
            // Kopie für die abgespaltene Position (Mitglied geändert)
            $data['id_order_detail'] = $targetOrderDetailId;
            $this->deleteAll(['id_order_detail' => $targetOrderDetailId]);
            $entity = $this->newEntity($data);
        } else {
            $entity = $this->patchEntity($discount, $data);
        }
        $this->save($entity);
    }

    /**
     * Gewicht der Position geändert: Preis ohne Rabatt aus dem Grundpreis ohne Rabatt (wie EditProductQuantityTrait).
     */
    public function changeQuantity(OrderDetailDiscount $discount, float|int $unitAmount, float $productQuantity, float|int $productAmount, float|string $taxRate): void
    {
        if ($discount->original_price_incl_per_unit === null || $unitAmount == 0) {
            return;
        }
        $grossTotal = Configure::read('app.pricePerUnitHelper')->getPrice($discount->original_price_incl_per_unit, $unitAmount, $productQuantity);
        $split = ProductDiscountService::splitGrossTotal($grossTotal, $productAmount, $taxRate);
        $this->save($this->patchEntity($discount, [
            'original_total_price_tax_incl' => $grossTotal,
            'original_total_price_tax_excl' => $split['net'],
        ]));
    }

    /**
     * Verkaufspreis des Produkts geändert und die Änderung auf offene Bestellungen übertragen.
     * Der neue Preis ist der Preis ohne Rabatt, zurück kommt der Positionspreis mit dem Rabatt der Bestellung.
     */
    public function changeSellingPrice(OrderDetailDiscount $discount, float $newGrossPricePerPiece, float|int $productAmount, float|string $taxRate): float
    {
        $percent = (float) $discount->discount_percent;
        $originalTotal = $newGrossPricePerPiece * $productAmount;
        $split = ProductDiscountService::splitGrossTotal($originalTotal, $productAmount, $taxRate);
        $this->save($this->patchEntity($discount, [
            'original_unit_price_tax_incl' => $newGrossPricePerPiece,
            'original_total_price_tax_incl' => $originalTotal,
            'original_total_price_tax_excl' => $split['net'],
        ]));
        return ProductDiscountService::applyToGrossPrice($newGrossPricePerPiece, $percent) * $productAmount;
    }

    /**
     * Wie changeSellingPrice(), aber für den Grundpreis (Gewichtsware). Zurück kommt der Grundpreis mit Rabatt.
     */
    public function changeSellingPricePerUnit(OrderDetailDiscount $discount, float $newPriceInclPerUnit, float|int $unitAmount, float $productQuantity, float|int $productAmount, float|string $taxRate): float
    {
        $percent = (float) $discount->discount_percent;
        $originalTotal = Configure::read('app.pricePerUnitHelper')->getPrice($newPriceInclPerUnit, $unitAmount, $productQuantity);
        $split = ProductDiscountService::splitGrossTotal($originalTotal, $productAmount, $taxRate);
        $this->save($this->patchEntity($discount, [
            'original_price_incl_per_unit' => $newPriceInclPerUnit,
            'original_unit_price_tax_incl' => $productAmount > 0 ? round($originalTotal / $productAmount, 2) : $originalTotal,
            'original_total_price_tax_incl' => $originalTotal,
            'original_total_price_tax_excl' => $split['net'],
        ]));
        return ProductDiscountService::applyToPricePerUnit($newPriceInclPerUnit, $percent);
    }

    public function deleteForOrderDetail(int $orderDetailId): int
    {
        return $this->deleteAll(['id_order_detail' => $orderDetailId]);
    }

}
