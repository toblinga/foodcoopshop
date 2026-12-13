<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Produktempfehlung "Das könnte dir auch schmecken" auf der Produktdetailseite (bis zu 4) und im Warenkorb (bis zu 8).
 * Die Begründung bestimmt nur Auswahl und Reihenfolge, sie wird nicht angezeigt.
 *
 * Drei Begründungen in dieser Reihenfolge, jedes Produkt höchstens einmal:
 * 1. "Oft zusammen gekauft": Paare aus fcs_product_copurchase (vorberechnet, Zeitraum FCS_PRODUCT_RECOMMENDATION_COPURCHASE_MONTHS),
 *    für das aktuelle Produkt und die Produkte im Warenkorb
 * 2. "Oft bei dir": eigene Historie des Kontos (gesamte Historie, mindestens OWN_MIN_ORDERS Bestellungen)
 * 3. "Gerade beliebt": fcs_product_popularity (vorberechnet, Zeitraum FCS_PRODUCT_RECOMMENDATION_POPULAR_WEEKS)
 *
 * Ausgeschlossen werden das aktuelle Produkt und Produkte im Warenkorb. Ob ein Produkt online und bestellbar ist, entscheidet
 * dieselbe Katalog-Abfrage wie auf der Produktseite selbst (CatalogService). Der Block erscheint nur, wenn der Schalter
 * FCS_PRODUCT_RECOMMENDATION_ENABLED an ist und mindestens FCS_PRODUCT_RECOMMENDATION_MIN_SUGGESTIONS Vorschläge übrig sind.
 *
 * Vorberechnung (Cronjob ProductRecommendations, nachts): rebuild(). Konten mit exclude_from_recommendations = 1 fließen nicht
 * in die Auswertung ein. Gelöschte Konten (Zeile in fcs_customer entfernt) fließen ebenfalls nicht ein. Stornierte
 * Bestellpositionen gibt es nicht mehr (Stornieren löscht die Zeile in fcs_order_detail, siehe OrderDetailsTable::deleteOrderDetail),
 * sie werden daher nicht gesondert ausgeschlossen. Mindestens FCS_PRODUCT_RECOMMENDATION_MIN_CUSTOMERS verschiedene Kund:innen je
 * Paar bzw. Produkt sind nötig.
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */

namespace App\Services\ProductRecommendation;

use App\Services\CatalogService;
use App\Services\MailTransportService;
use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;

class ProductRecommendationService
{

    public const SETTING_ENABLED = 'FCS_PRODUCT_RECOMMENDATION_ENABLED';
    public const SETTING_COPURCHASE_MONTHS = 'FCS_PRODUCT_RECOMMENDATION_COPURCHASE_MONTHS';
    public const SETTING_POPULAR_WEEKS = 'FCS_PRODUCT_RECOMMENDATION_POPULAR_WEEKS';
    public const SETTING_MIN_CUSTOMERS = 'FCS_PRODUCT_RECOMMENDATION_MIN_CUSTOMERS';
    public const SETTING_MIN_SUGGESTIONS = 'FCS_PRODUCT_RECOMMENDATION_MIN_SUGGESTIONS';

    public const REASON_COPURCHASE = 'copurchase';
    public const REASON_OWN = 'own';
    public const REASON_POPULAR = 'popular';

    public const MAX_SUGGESTIONS = 4;
    public const MAX_CART_SUGGESTIONS = 8;
    public const OWN_MIN_ORDERS = 2;

    private const CANDIDATE_LIMIT = 20;
    private const MAX_VALIDATIONS = 12;
    private const MAX_CART_VALIDATIONS = 20;

    public static function isEnabled(): bool
    {
        return (bool)(int)MailTransportService::readSetting(self::SETTING_ENABLED);
    }

    public static function getCopurchaseMonths(): int
    {
        return self::readIntSetting(self::SETTING_COPURCHASE_MONTHS, 6, 1, 24);
    }

    public static function getPopularWeeks(): int
    {
        return self::readIntSetting(self::SETTING_POPULAR_WEEKS, 3, 1, 52);
    }

    public static function getMinCustomers(): int
    {
        return self::readIntSetting(self::SETTING_MIN_CUSTOMERS, 3, 1, 1000);
    }

    public static function getMinSuggestions(): int
    {
        return self::readIntSetting(self::SETTING_MIN_SUGGESTIONS, 2, 1, self::MAX_SUGGESTIONS);
    }

    private static function readIntSetting(string $name, int $default, int $min, int $max): int
    {
        $value = MailTransportService::readSetting($name);
        if ($value === null || $value === '' || !is_numeric($value)) {
            return $default;
        }
        return min($max, max($min, (int)$value));
    }

    /**
     * Cronjob: schreibt beide Vorberechnungstabellen komplett neu (in einer Transaktion).
     *
     * @return array{copurchase: int, popularity: int} Anzahl der geschriebenen Zeilen
     */
    public function rebuild(?DateTime $now = null): array
    {
        $now ??= DateTime::now();
        $minCustomers = self::getMinCustomers();
        $pairs = $this->fetchCopurchasePairs($now->subMonths(self::getCopurchaseMonths()), $minCustomers);
        $popularity = $this->fetchPopularity($now->subWeeks(self::getPopularWeeks()), $minCustomers);

        $copurchaseTable = TableRegistry::getTableLocator()->get('ProductCopurchase');
        $popularityTable = TableRegistry::getTableLocator()->get('ProductPopularity');
        $connection = $copurchaseTable->getConnection();

        $connection->transactional(function () use ($connection, $copurchaseTable, $popularityTable, $pairs, $popularity) {
            $connection->execute('DELETE FROM ' . $copurchaseTable->getTable());
            $connection->execute('DELETE FROM ' . $popularityTable->getTable());
            foreach ($pairs as $pair) {
                $connection->insert($copurchaseTable->getTable(), [
                    'id_product' => $pair['id_product'],
                    'id_related_product' => $pair['id_related_product'],
                    'customer_count' => $pair['customer_count'],
                ]);
            }
            foreach ($popularity as $row) {
                $connection->insert($popularityTable->getTable(), [
                    'id_product' => $row['id_product'],
                    'customer_count' => $row['customer_count'],
                ]);
            }
        });

        return [
            'copurchase' => count($pairs),
            'popularity' => count($popularity),
        ];
    }

    /**
     * @return list<array{id_product: int, id_related_product: int, customer_count: int}>
     */
    private function fetchCopurchasePairs(DateTime $since, int $minCustomers): array
    {
        $orderDetails = TableRegistry::getTableLocator()->get('OrderDetails')->getTable();
        $customers = TableRegistry::getTableLocator()->get('Customers')->getTable();
        $sql = "SELECT a.product_id AS id_product, b.product_id AS id_related_product,
                    COUNT(DISTINCT a.id_customer) AS customer_count
                FROM {$orderDetails} a
                INNER JOIN {$orderDetails} b
                    ON b.id_customer = a.id_customer AND b.pickup_day = a.pickup_day AND b.product_id <> a.product_id
                INNER JOIN {$customers} c ON c.id_customer = a.id_customer
                WHERE c.exclude_from_recommendations = 0
                    AND a.created >= :since AND b.created >= :since
                GROUP BY a.product_id, b.product_id
                HAVING COUNT(DISTINCT a.id_customer) >= :minCustomers";
        return $this->execute($sql, $since, $minCustomers);
    }

    /**
     * @return list<array{id_product: int, customer_count: int}>
     */
    private function fetchPopularity(DateTime $since, int $minCustomers): array
    {
        $orderDetails = TableRegistry::getTableLocator()->get('OrderDetails')->getTable();
        $customers = TableRegistry::getTableLocator()->get('Customers')->getTable();
        $sql = "SELECT od.product_id AS id_product, COUNT(DISTINCT od.id_customer) AS customer_count
                FROM {$orderDetails} od
                INNER JOIN {$customers} c ON c.id_customer = od.id_customer
                WHERE c.exclude_from_recommendations = 0 AND od.created >= :since
                GROUP BY od.product_id
                HAVING COUNT(DISTINCT od.id_customer) >= :minCustomers";
        return $this->execute($sql, $since, $minCustomers);
    }

    /**
     * @return list<array<string, int>>
     */
    private function execute(string $sql, DateTime $since, int $minCustomers): array
    {
        $connection = TableRegistry::getTableLocator()->get('OrderDetails')->getConnection();
        $rows = $connection->execute($sql, [
            'since' => $since->i18nFormat('yyyy-MM-dd HH:mm:ss'),
            'minCustomers' => $minCustomers,
        ])->fetchAll('assoc');
        return array_map(fn(array $row): array => array_map('intval', $row), $rows);
    }

    /**
     * Vorschläge für die Produktseite.
     *
     * @param list<int> $cartProductIds Produkt-IDs im aktuellen Warenkorb (leer für Gäste)
     * @return list<array{reason: string, product: object, count: int}> leer, wenn weniger als MinSuggestions übrig bleiben
     */
    public function getSuggestions(int $productId, ?int $customerId, array $cartProductIds): array
    {
        $cartProductIds = array_map('intval', $cartProductIds);
        $excluded = array_values(array_unique(array_merge([$productId], $cartProductIds)));
        return $this->collectSuggestions($excluded, $customerId, self::MAX_SUGGESTIONS, self::MAX_VALIDATIONS);
    }

    /**
     * Vorschläge für den Warenkorb: auf Basis der Produkte im Warenkorb (gleiche Auswahl-Logik wie auf der Produktseite),
     * bis zu MAX_CART_SUGGESTIONS. Ohne Produkte im Warenkorb gibt es keine Vorschläge.
     *
     * @param list<int> $cartProductIds
     * @return list<array{reason: string, product: object, count: int}> leer, wenn weniger als MinSuggestions übrig bleiben
     */
    public function getCartSuggestions(?int $customerId, array $cartProductIds): array
    {
        $cartProductIds = array_values(array_unique(array_map('intval', $cartProductIds)));
        if ($cartProductIds === []) {
            return [];
        }
        return $this->collectSuggestions($cartProductIds, $customerId, self::MAX_CART_SUGGESTIONS, self::MAX_CART_VALIDATIONS);
    }

    /**
     * @param list<int> $excluded Produkte, die nicht vorgeschlagen werden; sie sind zugleich die Basis für "zusammen gekauft"
     * @return list<array{reason: string, product: object, count: int}>
     */
    private function collectSuggestions(array $excluded, ?int $customerId, int $maxSuggestions, int $maxValidations): array
    {
        $groups = [
            [self::REASON_COPURCHASE, $this->getCopurchaseCandidates($excluded)],
            [self::REASON_OWN, $customerId !== null ? $this->getOwnCandidates($customerId, $excluded) : []],
            [self::REASON_POPULAR, $this->getPopularCandidates($excluded)],
        ];

        $catalogService = new CatalogService();
        $categoryId = Configure::read('app.categoryAllProducts');
        $suggestions = [];
        $checked = [];
        $validations = 0;
        foreach ($groups as [$reason, $candidates]) {
            foreach ($candidates as $candidate) {
                if (count($suggestions) >= $maxSuggestions || $validations >= $maxValidations) {
                    break 2;
                }
                if (isset($checked[$candidate['id_product']])) {
                    continue;
                }
                $checked[$candidate['id_product']] = true;
                $validations++;
                // gleiche Abfrage wie auf der Produktseite: nur online, bestellbar und nicht in einer Lieferpause
                $products = $catalogService->getProducts($categoryId, false, '', $candidate['id_product']);
                if (!is_array($products) || $products === []) {
                    continue;
                }
                $suggestions[] = [
                    'reason' => $reason,
                    // Preise, Abholtag usw. wie im Katalog, damit die Karte Preis und In-den-Warenkorb zeigen kann
                    'product' => $catalogService->prepareProducts([$products[0]])[0],
                    'count' => $candidate['count'],
                ];
            }
        }

        if (count($suggestions) < self::getMinSuggestions()) {
            return [];
        }
        return $suggestions;
    }

    /**
     * @param list<int> $excluded
     * @return list<array{id_product: int, count: int}>
     */
    private function getCopurchaseCandidates(array $excluded): array
    {
        $sources = $excluded;
        $table = TableRegistry::getTableLocator()->get('ProductCopurchase');
        $query = $table->find();
        $rows = $query
            ->select([
                'id_product' => 'ProductCopurchase.id_related_product',
                'count' => $query->func()->max('ProductCopurchase.customer_count'),
            ])
            ->where([
                'ProductCopurchase.id_product IN' => $sources,
                'ProductCopurchase.id_related_product NOT IN' => $excluded,
            ])
            ->groupBy(['ProductCopurchase.id_related_product'])
            ->orderBy(['count' => 'DESC', 'id_product' => 'ASC'])
            ->limit(self::CANDIDATE_LIMIT)
            ->disableHydration()
            ->all();
        return $this->toCandidates($rows);
    }

    /**
     * @param list<int> $excluded
     * @return list<array{id_product: int, count: int}>
     */
    private function getOwnCandidates(int $customerId, array $excluded): array
    {
        $table = TableRegistry::getTableLocator()->get('OrderDetails');
        $query = $table->find();
        $rows = $query
            ->select([
                'id_product' => 'OrderDetails.product_id',
                'count' => $query->func()->count('DISTINCT OrderDetails.pickup_day'),
            ])
            ->where([
                'OrderDetails.id_customer' => $customerId,
                'OrderDetails.product_id NOT IN' => $excluded,
            ])
            ->groupBy(['OrderDetails.product_id'])
            ->having(fn($exp, $q) => $exp->gte($q->func()->count('DISTINCT OrderDetails.pickup_day'), self::OWN_MIN_ORDERS))
            ->orderBy(['count' => 'DESC', 'id_product' => 'ASC'])
            ->limit(self::CANDIDATE_LIMIT)
            ->disableHydration()
            ->all();
        return $this->toCandidates($rows);
    }

    /**
     * @param list<int> $excluded
     * @return list<array{id_product: int, count: int}>
     */
    private function getPopularCandidates(array $excluded): array
    {
        $table = TableRegistry::getTableLocator()->get('ProductPopularity');
        $rows = $table->find()
            ->select([
                'id_product' => 'ProductPopularity.id_product',
                'count' => 'ProductPopularity.customer_count',
            ])
            ->where(['ProductPopularity.id_product NOT IN' => $excluded])
            ->orderBy(['count' => 'DESC', 'id_product' => 'ASC'])
            ->limit(self::CANDIDATE_LIMIT)
            ->disableHydration()
            ->all();
        return $this->toCandidates($rows);
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     * @return list<array{id_product: int, count: int}>
     */
    private function toCandidates(iterable $rows): array
    {
        $candidates = [];
        foreach ($rows as $row) {
            $candidates[] = ['id_product' => (int)$row['id_product'], 'count' => (int)$row['count']];
        }
        return $candidates;
    }

}
