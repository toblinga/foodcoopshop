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

use App\Model\Entity\Product;
use Cake\Chronos\ChronosDate;
use Cake\I18n\Date;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\TableRegistry;

/**
 * Kennzeichen "Beliebt" für Produkte.
 *
 * Ein Produkt gilt als beliebt, wenn
 * (a) der Admin es manuell markiert hat (fcs_product.popular_manual) und der heutige Tag im optionalen Zeitraum
 *     popular_from / popular_to liegt (jeweils einschließlich, leer = offen; Muster wie die Aktion), oder
 * (b) die Auswertung "Gerade beliebt" es liefert: die ANALYSIS_LIMIT Produkte mit den meisten verschiedenen
 *     Kund:innen aus fcs_product_popularity (Cronjob ProductRecommendations).
 *
 * Manuelle Auswahl hat Vorrang: In Listen (z. B. Startseiten-Block "Beliebt") stehen die manuell markierten Produkte
 * vor denen aus der Auswertung. Außerhalb des Zeitraums greift die manuelle Markierung nicht; das Produkt kann dann
 * aber weiter über die Auswertung beliebt sein.
 */
class PopularProductService
{

    public const ANALYSIS_LIMIT = 12;

    public static function isManualActive(
        mixed $manual,
        ?ChronosDate $from,
        ?ChronosDate $to,
        ?ChronosDate $day = null,
        ): bool
    {
        if (empty($manual)) {
            return false;
        }
        $dayString = ($day ?? Date::now())->format('Y-m-d');
        if ($from !== null && $from->format('Y-m-d') > $dayString) {
            return false;
        }
        if ($to !== null && $to->format('Y-m-d') < $dayString) {
            return false;
        }
        return true;
    }

    public static function isManualActiveForProduct(Product|\stdClass $product, ?ChronosDate $day = null): bool
    {
        return self::isManualActive(
            $product->popular_manual ?? false,
            ProductDiscountService::toDate($product->popular_from ?? null),
            ProductDiscountService::toDate($product->popular_to ?? null),
            $day,
        );
    }

    /**
     * Status der manuellen Markierung für den Admin: active (gilt jetzt), planned (beginnt später), expired (abgelaufen), none.
     */
    public static function getManualStatus(Product|\stdClass $product, ?ChronosDate $day = null): string
    {
        if (empty($product->popular_manual)) {
            return 'none';
        }
        if (self::isManualActiveForProduct($product, $day)) {
            return 'active';
        }
        $from = ProductDiscountService::toDate($product->popular_from ?? null);
        $dayString = ($day ?? Date::now())->format('Y-m-d');
        if ($from !== null && $from->format('Y-m-d') > $dayString) {
            return 'planned';
        }
        return 'expired';
    }

    /**
     * @template T of array|\Cake\Datasource\EntityInterface
     * @param SelectQuery<T> $query
     * @return SelectQuery<T>
     */
    public static function addActiveManualCondition(SelectQuery $query, string $alias = 'Products', ?ChronosDate $day = null): SelectQuery
    {
        $dayString = ($day ?? Date::now())->format('Y-m-d');
        $query->where([
            $alias . '.popular_manual' => true,
            'OR' => [
                $alias . '.popular_from IS' => null,
                $alias . '.popular_from <=' => $dayString,
            ],
        ]);
        $query->where([
            'OR' => [
                $alias . '.popular_to IS' => null,
                $alias . '.popular_to >=' => $dayString,
            ],
        ]);
        return $query;
    }

    /**
     * Manuell markierte Produkte, deren Zeitraum heute gilt (zuletzt geänderte zuerst).
     *
     * @return list<int>
     */
    public function getManualProductIds(?ChronosDate $day = null): array
    {
        $query = TableRegistry::getTableLocator()->get('Products')->find()
            ->select(['Products.id_product'])
            ->orderBy(['Products.modified' => 'DESC', 'Products.id_product' => 'ASC'])
            ->disableHydration();
        self::addActiveManualCondition($query, 'Products', $day);
        return array_map(fn($row) => (int) $row['id_product'], $query->all()->toList());
    }

    /**
     * Produkte aus der Auswertung "Gerade beliebt" (meiste verschiedene Kund:innen zuerst).
     *
     * @return list<int>
     */
    public function getAnalysisProductIds(int $limit = self::ANALYSIS_LIMIT): array
    {
        $rows = TableRegistry::getTableLocator()->get('ProductPopularity')->find()
            ->select(['ProductPopularity.id_product'])
            ->orderBy(['ProductPopularity.customer_count' => 'DESC', 'ProductPopularity.id_product' => 'ASC'])
            ->limit($limit)
            ->disableHydration()
            ->all();
        return array_map(fn($row) => (int) $row['id_product'], $rows->toList());
    }

    /**
     * Alle beliebten Produkte, manuell markierte zuerst (Vorrang), danach die aus der Auswertung, ohne Doppelte.
     *
     * @return list<int>
     */
    public function getPopularProductIds(?ChronosDate $day = null): array
    {
        return array_values(array_unique(array_merge(
            $this->getManualProductIds($day),
            $this->getAnalysisProductIds(),
        )));
    }

    /**
     * @param list<int>|null $analysisProductIds vorab geladen, damit Listen nur eine Abfrage brauchen
     */
    public function isPopular(Product|\stdClass $product, ?array $analysisProductIds = null, ?ChronosDate $day = null): bool
    {
        if (self::isManualActiveForProduct($product, $day)) {
            return true;
        }
        $analysisProductIds ??= $this->getAnalysisProductIds();
        return in_array((int) $product->id_product, $analysisProductIds, true);
    }

}
