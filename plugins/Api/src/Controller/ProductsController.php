<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under The MIT License
 * For full copyright and license information, please see the LICENSE.txt
 * Redistributions of files must retain the above copyright notice.
 *
 * @link          https://www.foodcoopshop.com
 */

namespace Api\Controller;

use App\Services\ProductDiscountService;
use App\Model\Entity\Product;
use App\Services\ProductOnlinePeriodService;
use App\Services\EarlyOrderDeadlineService;
use App\Services\ProductQuantityService;
use App\Services\ResponsiveImageService;
use Cake\Core\Configure;
use App\Model\Table\CustomerPermissionsTable as P;
use Cake\Http\Response;
use Api\Controller\Traits\ProductCreateTrait;

/**
 * /api/v1/products – products incl. attributes (variants).
 *
 * Changes go through the same ProductsTable methods as the admin (same validation, same side effects)
 * and are written to the action log. `?dry_run=1` returns the changes without saving.
 * `if_unmodified_since` (ISO date) in the body prevents overwriting a product changed in the meantime.
 */
class ProductsController extends ApiAppController
{
    use ProductCreateTrait;

    private ?EarlyOrderDeadlineService $earlyOrderDeadlineService = null;

    private const PRODUCT_FIELDS = ['name', 'description_short', 'description', 'unity', 'gross_price', 'deposit',
        'active', 'quantity', 'always_available', 'tax_rate', 'price_per_unit', 'if_unmodified_since',
        'online_from', 'online_to', 'online_next_order_day', 'category_ids', 'manufacturer_id'];
    // the tax rate belongs to the product, a variant always has the rate of its product
    private const ATTRIBUTE_FIELDS = ['gross_price', 'deposit', 'quantity', 'always_available', 'price_per_unit'];

    public function index(): Response
    {
        if ($r = $this->requirePermission(P::API_PRODUCTS_READ)) {
            return $r;
        }
        $query = $this->baseQuery();
        $q = $this->getRequest()->getQueryParams();
        if (isset($q['manufacturer_id'])) {
            $query->where(['Products.id_manufacturer' => (int) $q['manufacturer_id']]);
        }
        if (isset($q['active'])) {
            $query->where(['Products.active' => (int) $q['active']]);
        } else {
            $query->where(['Products.active IN' => [APP_OFF, APP_ON]]); // without deleted
        }
        if (!empty($q['discount_active'])) {
            // nur Produkte mit einer Aktion, die heute gilt
            ProductDiscountService::addActiveDiscountCondition($query);
        }
        if (!empty($q['modified_since'])) {
            $since = $this->parseDateTime($q['modified_since']);
            if ($since === null) {
                return $this->error(422, 'modified_since needs a date');
            }
            $query->where(['Products.modified >=' => $since]);
        }
        $products = array_map(fn($p) => $this->toArray($p), $query->all()->toList());
        return $this->json(['count' => count($products), 'products' => $products]);
    }

    public function view(int $id): Response
    {
        if ($r = $this->requirePermission(P::API_PRODUCTS_READ)) {
            return $r;
        }
        $product = $this->baseQuery()->where(['Products.id_product' => $id])->first();
        return $product ? $this->json($this->toArray($product)) : $this->error(404, 'product not found');
    }

    public function edit(int $id): Response
    {
        if ($r = $this->requirePermission(P::API_PRODUCTS_WRITE)) {
            return $r;
        }
        $product = $this->baseQuery()->where(['Products.id_product' => $id])->first();
        if ($product === null) {
            return $this->error(404, 'product not found');
        }
        $data = $this->body();
        if ($unknown = array_diff(array_keys($data), self::PRODUCT_FIELDS)) {
            return $this->error(422, 'unknown fields', ['fields' => array_values($unknown)]);
        }
        if (!empty($data['if_unmodified_since'])) {
            $unmodifiedSince = $this->parseDateTime($data['if_unmodified_since']);
            if ($unmodifiedSince === null) {
                return $this->error(422, 'if_unmodified_since needs a date');
            }
        }
        if (!empty($unmodifiedSince) && $product->modified > $unmodifiedSince) {
            return $this->error(409, 'product was modified in the meantime', ['modified' => $product->modified->toIso8601String()]);
        }
        unset($data['if_unmodified_since']);
        $data = $this->prepareOnlinePeriod($product, $data);
        if ($data instanceof Response) {
            return $data;
        }
        return $this->apply($product, (string) $id, $data, $this->toArray($product));
    }

    /**
     * GET /products/{id}/next-order-day: next pickup day of the product, its order deadline and the "online until"
     * that PATCH with {"online_next_order_day": true} would set.
     */
    public function nextOrderDay(int $id): Response
    {
        if ($r = $this->requirePermission(P::API_PRODUCTS_READ)) {
            return $r;
        }
        $product = $this->baseQuery()->where(['Products.id_product' => $id])->first();
        if ($product === null) {
            return $this->error(404, 'product not found');
        }
        try {
            $deadline = (new ProductOnlinePeriodService())->getNextOrderDeadline($product);
        } catch (\InvalidArgumentException $e) {
            return $this->error(422, strip_tags($e->getMessage()));
        }
        return $this->json([
            'id' => $product->id_product,
            'pickup_day' => $deadline['pickup_day'],
            'last_order_day' => $deadline['last_order_day'],
            'online_to' => $deadline['online_to']->toIso8601String(),
        ]);
    }

    /**
     * Online period: "online_from" / "online_to" (ISO 8601 or "2026-12-11 18:00", null removes) or
     * "online_next_order_day": true (online until the order deadline of the next pickup day of the product).
     * Setting a period puts the product online (active = 1) like in the admin area.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>|Response
     */
    private function prepareOnlinePeriod(Product $product, array $data): array|Response
    {
        $touchesFrom = array_key_exists('online_from', $data);
        $touchesTo = array_key_exists('online_to', $data);
        $nextOrderDay = array_key_exists('online_next_order_day', $data);
        if (!$touchesFrom && !$touchesTo && !$nextOrderDay) {
            return $data;
        }
        try {
            if ($nextOrderDay) {
                if ($data['online_next_order_day'] !== true) {
                    return $this->error(422, 'online_next_order_day needs to be true');
                }
                if ($touchesFrom || $touchesTo) {
                    return $this->error(422, 'online_next_order_day cannot be combined with online_from or online_to');
                }
                $from = null;
                $to = (new ProductOnlinePeriodService())->getNextOrderDeadline($product)['online_to'];
                unset($data['online_next_order_day']);
            } else {
                $from = $touchesFrom
                    ? ProductOnlinePeriodService::parse($data['online_from'], false)
                    : ProductOnlinePeriodService::toDateTime($product->online_from);
                $to = $touchesTo
                    ? ProductOnlinePeriodService::parse($data['online_to'], true)
                    : ProductOnlinePeriodService::toDateTime($product->online_to);
            }
            if ($from !== null || $to !== null) {
                ProductOnlinePeriodService::validatePeriod($from, $to);
            }
        } catch (\InvalidArgumentException $e) {
            return $this->error(422, strip_tags($e->getMessage()));
        }
        $data['online_from'] = $from?->toIso8601String();
        $data['online_to'] = $to?->toIso8601String();
        if ($from !== null || $to !== null) {
            if (array_key_exists('active', $data) && (int) $data['active'] !== APP_ON) {
                return $this->error(422, 'a product with an online period needs to be active (active = 1)');
            }
            if ((int) $product->active !== APP_ON) {
                $data['active'] = APP_ON;
            }
        }
        return $data;
    }

    public function editAttribute(int $id, int $attributeId): Response
    {
        if ($r = $this->requirePermission(P::API_PRODUCTS_WRITE)) {
            return $r;
        }
        $product = $this->baseQuery()->where(['Products.id_product' => $id])->first();
        $current = $product ? $this->toArray($product) : null;
        $attribute = $current ? current(array_filter($current['attributes'], fn($a) => $a['attribute_id'] === $attributeId)) : false;
        if (!$attribute) {
            return $this->error(404, 'product attribute not found');
        }
        $data = $this->body();
        if ($unknown = array_diff(array_keys($data), self::ATTRIBUTE_FIELDS)) {
            return $this->error(422, 'unknown fields', ['fields' => array_values($unknown)]);
        }
        return $this->apply($product, $id . '-' . $attributeId, $data, $attribute);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $current
     */
    private function apply(Product $product, string $compositeId, array $data, array $current): Response
    {
        $changes = [];
        foreach ($data as $field => $value) {
            if ($field === 'price_per_unit') {
                // given and compared as price per kg / per l, whatever unit the variant is stored in
                $new = $this->requestedBasePrice($value);
                if ($new instanceof Response) {
                    return $new;
                }
                $old = $this->basePrice($current['price_per_unit'] ?? null);
                if ($old === null || abs($old - $new) > 0.00001) {
                    $changes[$field] = ['old' => $old, 'new' => $new];
                }
                continue;
            }
            if ($field === 'category_ids') {
                $new = $this->validCategoryIds($value);
                if ($new instanceof Response) {
                    return $new;
                }
                if ($new !== ($current['category_ids'] ?? [])) {
                    $changes[$field] = ['old' => $current['category_ids'] ?? [], 'new' => $new];
                }
                continue;
            }
            if ($field === 'manufacturer_id') {
                if (!is_numeric($value) || $this->manufacturerName((int) $value) === null) {
                    return $this->error(422, 'unknown manufacturer', ['manufacturer_id' => $value]);
                }
                $old = $current['manufacturer']['id'] ?? null;
                if ((int) $old !== (int) $value) {
                    $changes[$field] = ['old' => $old, 'new' => (int) $value];
                }
                continue;
            }
            if ($field === 'tax_rate' && (!is_numeric($value) || $this->taxIdForRate((float) $value) === null)) {
                return $this->error(422, 'unknown tax rate', ['tax_rate' => $value]);
            }
            if ($field === 'quantity') {
                // Goods that are counted by weight/volume (price per unit + "use weight as amount") have a decimal
                // stock in the unit of the product (kg, g, l, ml); everything else is counted in pieces.
                if (!is_numeric($value)) {
                    return $this->error(422, 'quantity needs to be a number');
                }
                if (($current['quantity_unit'] ?? null) === null && (float) $value != (int) round((float) $value)) {
                    return $this->error(422, 'quantity needs to be a whole number: this product is counted in pieces', ['quantity' => $value]);
                }
            }
            $old = $current[$field] ?? null;
            if ($old != $value) {
                $changes[$field] = ['old' => $old, 'new' => $value];
            }
        }
        if ($this->getRequest()->getQuery('dry_run')) {
            return $this->json(['dry_run' => true, 'id' => $compositeId, 'changes' => $changes]);
        }
        if (!$changes) {
            return $this->json(['id' => $compositeId, 'changes' => []]);
        }
        $productsTable = $this->getTableLocator()->get('Products');
        try {
            $countedInUnits = ($current['quantity_unit'] ?? null) !== null;
            $productsTable->getConnection()->transactional(function () use ($productsTable, $compositeId, $changes, $product, $countedInUnits) {
                $new = fn($f) => $changes[$f]['new'];
                if (isset($changes['manufacturer_id'])) {
                    $entity = $productsTable->get($product->id_product);
                    $productsTable->saveOrFail($productsTable->patchEntity($entity, ['id_manufacturer' => (int) $new('manufacturer_id')], ['validate' => false]));
                }
                if (isset($changes['category_ids'])) {
                    $this->saveCategories($product->id_product, $new('category_ids'));
                }
                if (array_intersect_key($changes, array_flip(['name', 'description_short', 'description', 'unity']))) {
                    $productsTable->changeName([[$compositeId => [
                        'name' => $changes['name']['new'] ?? $product->name,
                        'description_short' => $changes['description_short']['new'] ?? (string) $product->description_short,
                        'description' => $changes['description']['new'] ?? (string) $product->description,
                        'unity' => $changes['unity']['new'] ?? (string) $product->unity,
                    ]]]);
                }
                // order matters: the tax rate first (FCS keeps the gross price when the rate changes), then the
                // price per unit (recalculates the gross price of the variant), then an explicit gross price
                if (isset($changes['tax_rate'])) {
                    $this->changeTaxRate($product, (float) $new('tax_rate'));
                }
                if (isset($changes['price_per_unit'])) {
                    $this->changePricePerUnit($productsTable, $product, $compositeId, (float) $new('price_per_unit'));
                }
                if (isset($changes['gross_price'])) {
                    $productsTable->changePrice([[$compositeId => ['gross_price' => (float) $new('gross_price')]]]);
                }
                if (isset($changes['deposit'])) {
                    $productsTable->changeDeposit([[$compositeId => (float) $new('deposit')]]);
                }
                if (isset($changes['active'])) {
                    $productsTable->changeStatus([[$compositeId => (int) $new('active')]]);
                }
                if (array_key_exists('online_from', $changes) || array_key_exists('online_to', $changes)) {
                    $entity = $productsTable->get($product->id_product);
                    $productsTable->saveOrFail($productsTable->patchEntity($entity, [
                        'online_from' => array_key_exists('online_from', $changes) ? ProductOnlinePeriodService::toDateTime($changes['online_from']['new']) : $entity->online_from,
                        'online_to' => array_key_exists('online_to', $changes) ? ProductOnlinePeriodService::toDateTime($changes['online_to']['new']) : $entity->online_to,
                    ], ['validate' => false]));
                }
                if (isset($changes['quantity']) || isset($changes['always_available'])) {
                    $quantity = (float) ($changes['quantity']['new'] ?? 0);
                    $stock = ['quantity' => $countedInUnits ? $quantity : (int) round($quantity)];
                    if (isset($changes['always_available'])) {
                        $stock['always_available'] = (int) $new('always_available');
                    }
                    if (!isset($changes['quantity'])) {
                        unset($stock['quantity']);
                    }
                    $productsTable->changeQuantity([[$compositeId => $stock]]);
                }
            });
        } catch (\Exception $e) {
            return $this->error(422, $e->getMessage());
        }
        $fresh = $this->baseQuery()->where(['Products.id_product' => $product->id_product])->first();
        $freshArray = $this->toArray($fresh);
        $this->getTableLocator()->get('ActionLogs')->customSave(
            'product_changed_via_api',
            $this->customer->id_customer,
            $product->id_product,
            'products',
            $this->logText($freshArray, $compositeId, $changes),
        );
        return $this->json(['id' => $compositeId, 'changes' => $changes, 'product' => $freshArray]);
    }

    /**
     * @param mixed $value {"price_incl_per_unit": <price per kg or per l>}
     */
    private function requestedBasePrice(mixed $value): float|Response
    {
        $price = is_array($value) ? ($value['price_incl_per_unit'] ?? null) : null;
        if (!is_numeric($price) || (float) $price <= 0) {
            return $this->error(422, 'price_per_unit needs price_incl_per_unit (price per kg or per l, greater than 0)');
        }
        return round((float) $price, 4);
    }

    /**
     * Stored price per unit as price per kg / per l (the unit of a variant can be g, kg, ml or l).
     *
     * @param array<string, mixed>|null $unit
     */
    private function basePrice(?array $unit): ?float
    {
        if (!$unit || empty($unit['enabled']) || empty($unit['price_incl_per_unit'])) {
            return null;
        }
        $perAmount = (float) $unit['price_incl_per_unit'] / max(1, (int) ($unit['amount'] ?? 1));
        return match ($unit['name'] ?? '') {
            'kg', 'l' => round($perAmount, 4),
            'g', 'ml' => round($perAmount * 1000, 4),
            default => null,
        };
    }

    private function taxIdForRate(float $rate): ?int
    {
        // 0 % has no row in fcs_tax (id_tax 0), allowed when the shop allows it (same as TaxesTable::getForDropdown)
        if ($rate == 0) {
            return Configure::read('app.isZeroTaxEnabled') ? 0 : null;
        }
        $tax = $this->getTableLocator()->get('Taxes')->find()
            ->where(['Taxes.deleted' => APP_OFF, 'Taxes.rate' => $rate])->first();
        return $tax ? (int) $tax->id_tax : null;
    }

    /**
     * Same as the admin (EditTaxTrait): the net prices are recalculated so that the gross prices stay the same.
     */
    private function changeTaxRate(Product $product, float $newRate): void
    {
        $productsTable = $this->getTableLocator()->get('Products');
        $oldRate = (float) ($product->tax->rate ?? 0);
        $taxId = $this->taxIdForRate($newRate);
        $productsTable->save($productsTable->patchEntity($product, ['id_tax' => $taxId]));
        if (!empty($product->product_attributes)) {
            $attributesTable = $this->getTableLocator()->get('ProductAttributes');
            foreach ($product->product_attributes as $attribute) {
                $attributesTable->updateAll(
                    ['price' => $productsTable->getNetPriceForNewTaxRate($attribute->price, $oldRate, $newRate)],
                    ['id_product_attribute' => $attribute->id_product_attribute],
                );
            }
        } else {
            $productsTable->save($productsTable->patchEntity($product, [
                'price' => $productsTable->getNetPriceForNewTaxRate($product->price, $oldRate, $newRate),
            ]));
        }
    }

    /**
     * Sets the price per kg / per l of a variant (or a product without variants).
     *
     * FoodCoopShop saves the price per unit with the unit of the variant. With g or ml the price can only be
     * saved in coarse steps (0.0001 EUR per g = 0.10 EUR per kg), so a price like 90.23 EUR/kg is not representable.
     * Therefore g is converted to kg and ml to l (the approximate weight per piece is converted too); the price of
     * the variant is then price per unit * approximate quantity, rounded to cents.
     */
    private function changePricePerUnit(\App\Model\Table\ProductsTable $productsTable, Product $product, string $compositeId, float $basePrice): void
    {
        $ids = $productsTable->getProductIdAndAttributeId($compositeId);
        $unit = $this->getTableLocator()->get('Units')->find()->where(
            $ids['attributeId'] > 0
                ? ['Units.id_product_attribute' => $ids['attributeId']]
                : ['Units.id_product' => $ids['productId'], 'Units.id_product_attribute' => 0]
        )->first();
        if (!$unit || !$unit->price_per_unit_enabled || !in_array($unit->name, ['kg', 'g', 'l', 'ml'], true)) {
            throw new \Exception('price per unit is not enabled for ' . $compositeId);
        }
        $toBase = in_array($unit->name, ['g', 'ml'], true);
        $quantity = (float) $unit->quantity_in_units / ($toBase ? 1000 : 1);
        $productsTable->changePrice([[$compositeId => [
            'gross_price' => round($basePrice * $quantity, 2),
            'unit_product_price_per_unit_enabled' => 1,
            'unit_product_price_incl_per_unit' => $basePrice,
            'unit_product_name' => $toBase ? ($unit->name === 'g' ? 'kg' : 'l') : $unit->name,
            'unit_product_amount' => 1,
            'unit_product_quantity_in_units' => $quantity,
            'use_weight_as_amount' => (int) $unit->use_weight_as_amount,
        ]]]);
    }

    private function baseQuery(): \Cake\ORM\Query\SelectQuery
    {
        return $this->getTableLocator()->get('Products')->find()
            ->contain([
                'Manufacturers', 'Taxes', 'StockAvailables', 'DepositProducts', 'UnitProducts', 'Images', 'CategoryProducts',
                'ProductAttributes' => [
                    'StockAvailables', 'DepositProductAttributes', 'UnitProductAttributes',
                    'ProductAttributeCombinations.Attributes',
                ],
            ])
            ->orderBy(['Products.name' => 'ASC']);
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * Readable action log entry: who (token), which product (name, variant, manufacturer, id) and what changed,
     * e.g. "API (ls-zentrale): <b>Honig : 500 g</b> (Imkerei Muster, ID 694): Status: online → offline".
     *
     * @param array<string, mixed> $product result of toArray()
     * @param array<string, array{old: mixed, new: mixed}> $changes
     */
    private function logText(array $product, string $compositeId, array $changes): string
    {
        $name = (string) $product['name'];
        foreach ($product['attributes'] ?? [] as $attribute) {
            if ($attribute['id'] === $compositeId && $attribute['name'] !== '') {
                $name .= ' : ' . $attribute['name'];
            }
        }
        $parts = [];
        foreach ($changes as $field => $change) {
            $parts[] = $this->logFieldLabel($field) . ': ' . $this->logValue($field, $change['old']) . ' → ' . $this->logValue($field, $change['new']);
        }
        $manufacturer = (string) ($product['manufacturer']['name'] ?? '');
        return 'API (' . h((string) ($this->customer->get('api_token_name') ?? '-')) . '): <b>' . h($name) . '</b> ('
            . ($manufacturer !== '' ? h($manufacturer) . ', ' : '') . 'ID ' . $compositeId . '): ' . join(', ', $parts);
    }

    private function logFieldLabel(string $field): string
    {
        return match ($field) {
            'name' => __('API_log_field_name'),
            'description_short' => __('API_log_field_description_short'),
            'description' => __('API_log_field_description'),
            'unity' => __('API_log_field_unity'),
            'gross_price' => __('API_log_field_gross_price'),
            'deposit' => __('API_log_field_deposit'),
            'active' => __('API_log_field_active'),
            'quantity' => __('API_log_field_quantity'),
            'always_available' => __('API_log_field_always_available'),
            'tax_rate' => __('API_log_field_tax_rate'),
            'price_per_unit' => __('API_log_field_price_per_unit'),
            'online_from' => __('API_log_field_online_from'),
            'category_ids' => __('API_log_field_category_ids'),
            'manufacturer_id' => __('API_log_field_manufacturer_id'),
            'online_to' => __('API_log_field_online_to'),
            default => $field,
        };
    }

    private function logValue(string $field, mixed $value): string
    {
        if ($value === null || $value === '' || $value === []) {
            return '–';
        }
        $numberHelper = Configure::read('app.numberHelper');
        return match ($field) {
            'active' => (int) $value === 1 ? __('online') : __('offline'),
            'always_available' => $value ? __('yes') : __('no'),
            'gross_price', 'deposit', 'price_per_unit' => $numberHelper->formatAsCurrency((float) $value),
            'tax_rate' => rtrim(rtrim(number_format((float) $value, 2, ',', ''), '0'), ',') . ' %',
            'description_short', 'description' => $this->shorten((string) $value),
            'online_from', 'online_to' => ProductOnlinePeriodService::format(ProductOnlinePeriodService::toDateTime($value)),
            'category_ids' => h(join(', ', $this->categoryNames((array) $value)) ?: '–'),
            'manufacturer_id' => h((string) ($this->manufacturerName((int) $value) ?? $value)),
            default => h(is_scalar($value) ? (string) $value : (string) json_encode($value)),
        };
    }

    private function shorten(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', strip_tags($text)));
        return h(mb_strlen($text) > 60 ? mb_substr($text, 0, 60) . '…' : $text);
    }

    /**
     * früherer Bestellschluss: mode of the manufacturer, whether the own order deadline of the product is over
     * (while the regular order round still runs), whether it can be ordered now and from when again
     *
     * @return array{mode: string, deadline_over: bool, orderable: bool, orderable_again_from: string|null}
     */
    private function earlyOrderDeadline(Product $p): array
    {
        if (empty($p->manufacturer) || Configure::read('appDb.FCS_CUSTOMER_CAN_SELECT_PICKUP_DAY')) {
            return ['mode' => (string) ($p->manufacturer->early_order_deadline_mode ?? EarlyOrderDeadlineService::MODE_NEXT_PICKUP_DAY),
                'deadline_over' => false, 'orderable' => true, 'orderable_again_from' => null];
        }
        $this->earlyOrderDeadlineService ??= new EarlyOrderDeadlineService();
        return $this->earlyOrderDeadlineService->getState($p);
    }

    private function toArray(Product $p): array
    {
        $productsTable = $this->getTableLocator()->get('Products');
        $taxRate = (float) ($p->tax->rate ?? 0);
        $gross = fn($net) => $net === null ? null : round($productsTable->getGrossPrice($net, $taxRate), 2);
        $unit = fn($u) => $u ? [
            'enabled' => (bool) $u->price_per_unit_enabled,
            'price_incl_per_unit' => $u->price_incl_per_unit !== null ? (float) $u->price_incl_per_unit : null,
            'name' => $u->name,
            'amount' => (int) $u->amount,
            'quantity_in_units' => $u->quantity_in_units !== null ? (float) $u->quantity_in_units : null,
        ] : null;
        // stock: decimal in the unit of the product when counted by weight/volume, otherwise whole pieces
        $quantityService = new ProductQuantityService();
        $stock = function ($stockAvailable, $unitEntity) use ($quantityService, $p): array {
            $quantity = (float) ($stockAvailable->quantity ?? 0);
            $inUnits = !empty($p->manufacturer) && $quantityService->isAmountBasedOnQuantityInUnits($p, $unitEntity);
            return [$inUnits ? $quantity : (int) round($quantity), $inUnits ? (string) $unitEntity->name : null];
        };
        // Aktion: Prozentsatz und Zeitraum stehen am Produkt, Preise mit Rabatt nur wenn die Aktion heute gilt
        $discountPercent = ProductDiscountService::getActivePercent($p);
        $discountedGross = fn($net) => $discountPercent === null || $net === null ? null
            : ProductDiscountService::applyToGrossPrice(round($productsTable->getGrossPrice($net, $taxRate), 2), $discountPercent);
        $discountedPerUnit = fn($u) => $discountPercent === null || !$u || !$u->price_per_unit_enabled || $u->price_incl_per_unit === null ? null
            : ProductDiscountService::applyToPricePerUnit($u->price_incl_per_unit, $discountPercent);
        $attributes = [];
        foreach ($p->product_attributes ?? [] as $a) {
            [$attributeQuantity, $attributeQuantityUnit] = $stock($a->stock_available ?? null, $a->unit_product_attribute ?? null);
            $attributes[] = [
                'id' => $p->id_product . '-' . $a->id_product_attribute,
                'attribute_id' => $a->id_product_attribute,
                'name' => $a->product_attribute_combination->attribute->name ?? '',
                'attribute_name_id' => isset($a->product_attribute_combination->id_attribute) ? (int) $a->product_attribute_combination->id_attribute : null,
                'net_price' => (float) $a->price,
                'gross_price' => $gross((float) $a->price),
                'deposit' => (float) ($a->deposit_product_attribute->deposit ?? 0),
                'quantity' => $attributeQuantity,
                'quantity_unit' => $attributeQuantityUnit,
                'always_available' => (bool) ($a->stock_available->always_available ?? false),
                'price_per_unit' => $unit($a->unit_product_attribute ?? null),
                'discounted_gross_price' => $discountedGross((float) $a->price),
                'discounted_price_incl_per_unit' => $discountedPerUnit($a->unit_product_attribute ?? null),
            ];
        }
        [$productQuantity, $productQuantityUnit] = $stock($p->stock_available ?? null, $p->unit_product ?? null);
        return [
            'id' => $p->id_product,
            'manufacturer' => ['id' => $p->id_manufacturer, 'name' => $p->manufacturer->name ?? ''],
            'name' => $p->name,
            'description_short' => (string) $p->description_short,
            'description' => (string) $p->description,
            'unity' => (string) $p->unity,
            'category_ids' => $this->categoryIdsOf($p),
            'tax_rate' => $taxRate,
            'net_price' => (float) $p->price,
            'gross_price' => $gross((float) $p->price),
            'deposit' => (float) ($p->deposit_product->deposit ?? 0),
            'active' => (int) $p->active,
            'quantity' => $productQuantity,
            'quantity_unit' => $productQuantityUnit,
            'always_available' => (bool) ($p->stock_available->always_available ?? false),
            'price_per_unit' => $unit($p->unit_product ?? null),
            'discount' => [
                'percent' => $p->discount_percent !== null ? (float) $p->discount_percent : null,
                'from' => $p->discount_from?->format('Y-m-d'),
                'to' => $p->discount_to?->format('Y-m-d'),
                'status' => ProductDiscountService::getStatus($p),
                'active' => $discountPercent !== null,
            ],
            'discounted_gross_price' => $discountedGross((float) $p->price),
            'discounted_price_incl_per_unit' => $discountedPerUnit($p->unit_product ?? null),
            'online_from' => ProductOnlinePeriodService::toDateTime($p->online_from ?? null)?->toIso8601String(),
            'online_to' => ProductOnlinePeriodService::toDateTime($p->online_to ?? null)?->toIso8601String(),
            'online_status' => ProductOnlinePeriodService::getStatus($p),
            'modified' => $p->modified?->toIso8601String(),
            'image' => $this->imageToArray($p),
            'early_order_deadline' => $this->earlyOrderDeadline($p),
            'delivery_rhythm' => $this->deliveryRhythmOf($p),
            'attributes' => $attributes,
        ];
    }

    /**
     * Produktbild: bisherige Groessen (home 150, large 358, thickbox 800) und die hochaufloesenden Stufen
     * mit srcset. Absolute URLs, null ohne Bild.
     *
     * @return array<string, mixed>|null
     */
    private function imageToArray(Product $p): ?array
    {
        if (empty($p->image) || empty($p->image->id_image)) {
            return null;
        }
        $imageId = (int) $p->image->id_image;
        $htmlHelper = Configure::read('app.htmlHelper');
        $baseUrl = rtrim((string) Configure::read('App.fullBaseUrl'), '/');
        $absolute = fn (string $url): string => $baseUrl . $url;

        $thickbox = $htmlHelper->getProductImageSrc($imageId, 'thickbox');
        if (!$htmlHelper->largeImageExists($thickbox)) {
            return null;
        }
        $result = [
            'id' => $imageId,
            'home' => $absolute($htmlHelper->getProductImageSrc($imageId, 'home')),
            'large' => $absolute($htmlHelper->getProductImageSrc($imageId, 'large')),
            'thickbox' => $absolute($thickbox),
            'srcset' => null,
            'webp_srcset' => null,
            'variants' => [],
        ];
        $data = $htmlHelper->getResponsiveImageData(ResponsiveImageService::TYPE_PRODUCT, $imageId);
        if (!empty($data)) {
            $prefixAll = fn (string $srcset): string => join(', ', array_map(fn ($entry) => $baseUrl . $entry, explode(', ', $srcset)));
            $result['srcset'] = $prefixAll($data['srcset']);
            $result['webp_srcset'] = $data['webpSrcset'] !== '' ? $prefixAll($data['webpSrcset']) : null;
            $result['variants'] = array_map(fn ($variant) => [
                'width' => $variant['width'],
                'src' => $absolute($variant['src']),
                'webp' => $variant['webp'] !== null ? $absolute($variant['webp']) : null,
            ], $data['variants']);
        }
        return $result;
    }
}
