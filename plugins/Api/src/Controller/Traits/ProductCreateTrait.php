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

namespace Api\Controller\Traits;

use App\Model\Entity\Product;
use App\Services\SanitizeService;
use Cake\Core\Configure;
use Cake\Http\Response;

/**
 * Creating products and variants through the API (POST /products, POST /products/{id}/attributes) and the
 * category / manufacturer helpers of PATCH /products/{id}. Used by Api\Controller\ProductsController.
 *
 * Creating reuses the admin logic: ProductsTable::add() (product with stock, "all products" category,
 * purchase price), ProductAttributesTable::add() (variant), then changePrice / changeDeposit / changeQuantity
 * like the admin list. A template (`template_id`) gives the master data: manufacturer, categories, tax rate,
 * unit text, price per unit settings, deposit and delivery rhythm (order deadline). Never copied: stock, images,
 * descriptions, barcode, discount, online period. New products are always offline.
 */
trait ProductCreateTrait
{
    private const CREATE_FIELDS = ['template_id', 'manufacturer_id', 'name', 'category_ids', 'tax_rate', 'gross_price',
        'deposit', 'unity', 'price_per_unit', 'description_short', 'description', 'quantity', 'always_available'];
    private const CREATE_ATTRIBUTE_FIELDS = ['attribute_name', 'attribute_name_id', 'template_id', 'gross_price',
        'deposit', 'price_per_unit', 'quantity', 'always_available'];
    private const PRICE_PER_UNIT_FIELDS = ['price_incl_per_unit', 'name', 'amount', 'quantity_in_units', 'use_weight_as_amount'];
    private const DELIVERY_RHYTHM_FIELDS = ['delivery_rhythm_type', 'delivery_rhythm_count', 'delivery_rhythm_first_delivery_day',
        'delivery_rhythm_order_possible_until', 'delivery_rhythm_send_order_list_weekday', 'delivery_rhythm_send_order_list_day'];

    /**
     * POST /products: creates an offline product, optionally from a template.
     */
    public function add(): Response
    {
        if ($r = $this->requirePermission(\App\Model\Table\CustomerPermissionsTable::API_PRODUCTS_WRITE)) {
            return $r;
        }
        $data = $this->body();
        if ($unknown = array_diff(array_keys($data), self::CREATE_FIELDS)) {
            return $this->error(422, 'unknown fields', ['fields' => array_values($unknown)]);
        }
        $data = $this->sanitizeCreateData($data);

        $template = null;
        if (isset($data['template_id']) && $data['template_id'] !== '') {
            $template = $this->resolveTemplate($data['template_id']);
            if ($template instanceof Response) {
                return $template;
            }
        }
        $templateProduct = $template['product'] ?? null;

        // manufacturer
        $manufacturerId = $data['manufacturer_id'] ?? $templateProduct?->id_manufacturer;
        if ($manufacturerId === null) {
            return $this->error(422, 'manufacturer_id or template_id is required');
        }
        $manufacturer = is_numeric($manufacturerId)
            ? $this->getTableLocator()->get('Manufacturers')->find()->where(['Manufacturers.id_manufacturer' => (int) $manufacturerId])->first()
            : null;
        if ($manufacturer === null) {
            return $this->error(422, 'unknown manufacturer', ['manufacturer_id' => $manufacturerId]);
        }

        // name (same validation as the admin)
        $name = $data['name'] ?? null;
        if (!is_string($name)) {
            return $this->error(422, 'name is required');
        }
        $productsTable = $this->getTableLocator()->get('Products');
        $nameCheck = $productsTable->newEntity(['name' => $name], ['validate' => 'name']);
        if ($nameCheck->hasErrors()) {
            return $this->error(422, 'validation failed', ['errors' => $nameCheck->getErrors()]);
        }

        // categories
        if (array_key_exists('category_ids', $data)) {
            $categoryIds = $this->validCategoryIds($data['category_ids']);
            if ($categoryIds instanceof Response) {
                return $categoryIds;
            }
        } else {
            $categoryIds = $templateProduct ? $this->categoryIdsOf($templateProduct) : [];
        }

        // tax rate: explicit, from the template or the default of the manufacturer (like the admin)
        if (array_key_exists('tax_rate', $data)) {
            $taxId = is_numeric($data['tax_rate']) ? $this->taxIdForRate((float) $data['tax_rate']) : null;
            if ($taxId === null) {
                return $this->error(422, 'unknown tax rate', ['tax_rate' => $data['tax_rate']]);
            }
        } elseif ($templateProduct) {
            $taxId = (int) $templateProduct->id_tax;
        } else {
            $taxId = $this->getTableLocator()->get('Manufacturers')->getOptionDefaultTaxId($manufacturer->default_tax_id);
        }
        $taxRate = $this->taxRateForId($taxId);

        $unity = array_key_exists('unity', $data) ? (string) $data['unity'] : ($templateProduct ? (string) $templateProduct->unity : '');

        $pricing = $this->resolvePricing($data, $template);
        if ($pricing instanceof Response) {
            return $pricing;
        }
        // a new product is never a stock product, so its stock is counted in pieces
        $stock = $this->resolveStock($data, false);
        if ($stock instanceof Response) {
            return $stock;
        }

        $deliveryRhythm = [];
        if ($templateProduct) {
            foreach (self::DELIVERY_RHYTHM_FIELDS as $field) {
                $deliveryRhythm[$field] = $templateProduct->{$field};
            }
        }

        $preview = [
            'name' => $name,
            'manufacturer' => ['id' => (int) $manufacturer->id_manufacturer, 'name' => (string) $manufacturer->name],
            'category_ids' => $categoryIds,
            'tax_rate' => $taxRate,
            'gross_price' => $pricing['gross_price'],
            'net_price' => round($productsTable->getNetPrice($pricing['gross_price'], $taxRate), 6),
            'deposit' => $pricing['deposit'],
            'unity' => $unity,
            'description_short' => (string) ($data['description_short'] ?? ''),
            'description' => (string) ($data['description'] ?? ''),
            'active' => APP_OFF,
            'price_per_unit' => $pricing['price_per_unit'] ? ['enabled' => true] + $pricing['price_per_unit'] : null,
            'quantity' => $stock['quantity'] ?? 0,
            'always_available' => (bool) ($stock['always_available'] ?? false),
            'delivery_rhythm' => $templateProduct ? $this->deliveryRhythmOf($templateProduct) : null,
            'template' => $template ? ['id' => $template['id'], 'name' => $template['name']] : null,
        ];
        if ($this->getRequest()->getQuery('dry_run')) {
            return $this->json(['dry_run' => true, 'product' => $preview]);
        }

        try {
            $newId = $productsTable->getConnection()->transactional(function () use ($productsTable, $manufacturer, $name, $data, $unity, $taxId, $deliveryRhythm, $categoryIds, $pricing, $stock) {
                $entity = $productsTable->add($manufacturer, $name, (string) ($data['description_short'] ?? ''), (string) ($data['description'] ?? ''), $unity, 0, 0, '');
                if ($entity->hasErrors()) {
                    throw new \InvalidArgumentException(join(' ', $productsTable->getAllValidationErrors($entity)));
                }
                $newId = (int) $entity->id_product;
                $productsTable->saveOrFail($productsTable->patchEntity(
                    $productsTable->get($newId),
                    ['id_tax' => $taxId, 'active' => APP_OFF] + $deliveryRhythm,
                    ['validate' => false],
                ));
                $this->saveCategories($newId, $categoryIds);
                $this->savePricing((string) $newId, $pricing, $stock);
                return $newId;
            });
        } catch (\Exception $e) {
            return $this->error(422, strip_tags($e->getMessage()));
        }

        $fresh = $this->toArray($this->baseQuery()->where(['Products.id_product' => $newId])->firstOrFail());
        $this->getTableLocator()->get('ActionLogs')->customSave(
            'product_added_via_api',
            $this->customer->id_customer,
            $newId,
            'products',
            $this->createLogText($fresh, (string) $newId, $template, $preview),
        );
        return $this->json(['id' => $newId, 'product' => $fresh], 201);
    }

    /**
     * POST /products/{id}/attributes: adds a variant to an existing product.
     */
    public function addAttribute(int $id): Response
    {
        if ($r = $this->requirePermission(\App\Model\Table\CustomerPermissionsTable::API_PRODUCTS_WRITE)) {
            return $r;
        }
        $product = $this->baseQuery()->where(['Products.id_product' => $id])->first();
        if ($product === null) {
            return $this->error(404, 'product not found');
        }
        $data = $this->body();
        if ($unknown = array_diff(array_keys($data), self::CREATE_ATTRIBUTE_FIELDS)) {
            return $this->error(422, 'unknown fields', ['fields' => array_values($unknown)]);
        }
        $data = $this->sanitizeCreateData($data);

        // the variant name ("500 g"): an existing attribute by id or by name; a new name is created
        $attributesTable = $this->getTableLocator()->get('Attributes');
        $hasId = isset($data['attribute_name_id']) && $data['attribute_name_id'] !== '';
        $hasName = isset($data['attribute_name']) && $data['attribute_name'] !== '';
        if ($hasId === $hasName) {
            return $this->error(422, 'either attribute_name or attribute_name_id is required');
        }
        $attribute = null;
        $attributeName = null;
        if ($hasId) {
            $attribute = is_numeric($data['attribute_name_id'])
                ? $attributesTable->find()->where(['Attributes.id_attribute' => (int) $data['attribute_name_id']])->first()
                : null;
            if ($attribute === null) {
                return $this->error(422, 'unknown attribute_name_id', ['attribute_name_id' => $data['attribute_name_id']]);
            }
        } else {
            $attributeName = (string) $data['attribute_name'];
            $attribute = $attributesTable->find()->where(['Attributes.name' => $attributeName])->first();
            if ($attribute === null) {
                $check = $attributesTable->newEntity(['name' => $attributeName, 'active' => APP_ON]);
                if ($check->hasErrors()) {
                    return $this->error(422, 'validation failed', ['errors' => $check->getErrors()]);
                }
            }
        }
        if ($attribute !== null) {
            foreach ($product->product_attributes ?? [] as $existing) {
                if ((int) ($existing->product_attribute_combination->id_attribute ?? 0) === (int) $attribute->id_attribute) {
                    return $this->error(422, 'the product already has this variant', [
                        'attribute_id' => (int) $existing->id_product_attribute,
                        'attribute_name' => (string) $attribute->name,
                    ]);
                }
            }
        }

        $template = null;
        if (isset($data['template_id']) && $data['template_id'] !== '') {
            $template = $this->resolveTemplate($data['template_id']);
            if ($template instanceof Response) {
                return $template;
            }
        }
        $pricing = $this->resolvePricing($data, $template);
        if ($pricing instanceof Response) {
            return $pricing;
        }
        // same rule as ProductQuantityService::isAmountBasedOnQuantityInUnits()
        $countedInUnits = $product->is_stock_product && !empty($product->manufacturer->stock_management_enabled)
            && $pricing['price_per_unit'] !== null && $pricing['price_per_unit']['use_weight_as_amount'];
        $stock = $this->resolveStock($data, $countedInUnits);
        if ($stock instanceof Response) {
            return $stock;
        }

        $productsTable = $this->getTableLocator()->get('Products');
        $taxRate = (float) ($product->tax->rate ?? 0);
        $preview = [
            'product_id' => (int) $product->id_product,
            'product_name' => (string) $product->name,
            'name' => $attribute ? (string) $attribute->name : $attributeName,
            'attribute_name_id' => $attribute ? (int) $attribute->id_attribute : null,
            'attribute_name_created' => $attribute === null,
            'tax_rate' => $taxRate,
            'gross_price' => $pricing['gross_price'],
            'net_price' => round($productsTable->getNetPrice($pricing['gross_price'], $taxRate), 6),
            'deposit' => $pricing['deposit'],
            'price_per_unit' => $pricing['price_per_unit'] ? ['enabled' => true] + $pricing['price_per_unit'] : null,
            'quantity' => $stock['quantity'] ?? 0,
            'always_available' => (bool) ($stock['always_available'] ?? false),
            'first_variant' => empty($product->product_attributes),
            'template' => $template ? ['id' => $template['id'], 'name' => $template['name']] : null,
        ];
        if ($this->getRequest()->getQuery('dry_run')) {
            return $this->json(['dry_run' => true, 'attribute' => $preview]);
        }

        try {
            $productAttributeId = $productsTable->getConnection()->transactional(function () use ($attributesTable, $attribute, $attributeName, $id, $pricing, $stock) {
                if ($attribute === null) {
                    $attribute = $attributesTable->saveOrFail($attributesTable->newEntity(['name' => $attributeName, 'active' => APP_ON]));
                    $this->getTableLocator()->get('ActionLogs')->customSave(
                        'attribute_added',
                        $this->customer->id_customer,
                        $attribute->id_attribute,
                        'attributes',
                        __('The_attribute_{0}_has_been_{1}.', ['<b>' . h((string) $attribute->name) . '</b>', __('created')])
                            . ' (API ' . h((string) ($this->customer->get('api_token_name') ?? '-')) . ')',
                    );
                }
                $productAttributesTable = $this->getTableLocator()->get('ProductAttributes');
                $productAttributesTable->add($id, (int) $attribute->id_attribute);
                $new = $productAttributesTable->find()
                    ->innerJoinWith('ProductAttributeCombinations', fn($q) => $q->where(['ProductAttributeCombinations.id_attribute' => (int) $attribute->id_attribute]))
                    ->where(['ProductAttributes.id_product' => $id])
                    ->orderBy(['ProductAttributes.id_product_attribute' => 'DESC'])
                    ->firstOrFail();
                $productAttributeId = (int) $new->id_product_attribute;
                $this->savePricing($id . '-' . $productAttributeId, $pricing, $stock);
                return $productAttributeId;
            });
        } catch (\Exception $e) {
            return $this->error(422, strip_tags($e->getMessage()));
        }

        $fresh = $this->toArray($this->baseQuery()->where(['Products.id_product' => $id])->firstOrFail());
        $compositeId = $id . '-' . $productAttributeId;
        $this->getTableLocator()->get('ActionLogs')->customSave(
            'product_attribute_added_via_api',
            $this->customer->id_customer,
            $id,
            'products',
            $this->createLogText($fresh, $compositeId, $template, $preview),
        );
        $created = current(array_filter($fresh['attributes'], fn($a) => $a['attribute_id'] === $productAttributeId)) ?: null;
        return $this->json([
            'id' => $compositeId,
            'product_id' => $id,
            'attribute_id' => $productAttributeId,
            'attribute' => $created,
            'product' => $fresh,
        ], 201);
    }

    /**
     * Text fields: trimmed; names without HTML (an "&" stays an "&", like PATCH and the admin), descriptions
     * purified like the admin forms.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function sanitizeCreateData(array $data): array
    {
        $sanitize = new SanitizeService();
        $data = $sanitize->trimRecursive($data);
        foreach (['name', 'unity', 'attribute_name'] as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $data[$field] = trim(strip_tags($data[$field]));
            }
        }
        $descriptions = array_intersect_key($data, array_flip(['description', 'description_short']));
        $descriptions = array_filter($descriptions, 'is_string');
        if ($descriptions) {
            $data = $sanitize->stripTagsAndPurifyRecursive($descriptions, array_keys($descriptions)) + $data;
        }
        return $data;
    }

    /**
     * Template: a product id (123) or a variant ("123-45"). Deposit and price per unit come from the variant; for a
     * product with variants and without a given variant from its default variant (otherwise the first one).
     *
     * @return array{id: string, name: string, product: Product, deposit: float, unit: \Cake\Datasource\EntityInterface|null}|Response
     */
    private function resolveTemplate(mixed $templateId): array|Response
    {
        if (is_int($templateId) || (is_string($templateId) && preg_match('/^\d+$/', $templateId))) {
            $productId = (int) $templateId;
            $attributeId = 0;
        } elseif (is_string($templateId) && preg_match('/^(\d+)-(\d+)$/', $templateId, $m)) {
            $productId = (int) $m[1];
            $attributeId = (int) $m[2];
        } else {
            return $this->error(422, 'template_id needs a product id (123) or a variant id (123-45)', ['template_id' => $templateId]);
        }
        $product = $this->baseQuery()->where(['Products.id_product' => $productId, 'Products.active IN' => [APP_OFF, APP_ON]])->first();
        if ($product === null) {
            return $this->error(422, 'template not found', ['template_id' => $templateId]);
        }
        $variant = null;
        if ($attributeId > 0) {
            foreach ($product->product_attributes ?? [] as $a) {
                if ((int) $a->id_product_attribute === $attributeId) {
                    $variant = $a;
                }
            }
            if ($variant === null) {
                return $this->error(422, 'template not found', ['template_id' => $templateId]);
            }
        } elseif (!empty($product->product_attributes)) {
            foreach ($product->product_attributes as $a) {
                if ($variant === null || (int) $a->default_on === APP_ON) {
                    $variant = $a;
                }
                if ((int) $a->default_on === APP_ON) {
                    break;
                }
            }
        }
        if ($variant !== null) {
            $variantName = (string) ($variant->product_attribute_combination->attribute->name ?? '');
            return [
                'id' => $product->id_product . '-' . $variant->id_product_attribute,
                'name' => $product->name . ($variantName !== '' ? ' : ' . $variantName : ''),
                'product' => $product,
                'deposit' => (float) ($variant->deposit_product_attribute->deposit ?? 0),
                'unit' => $variant->unit_product_attribute ?? null,
            ];
        }
        return [
            'id' => (string) $product->id_product,
            'name' => (string) $product->name,
            'product' => $product,
            'deposit' => (float) ($product->deposit_product->deposit ?? 0),
            'unit' => $product->unit_product ?? null,
        ];
    }

    /**
     * Gross price, deposit and price per unit of a new product / variant.
     *
     * price_per_unit: {"price_incl_per_unit": 24.9, "name": "kg"|"g"|"l", "amount": 1, "quantity_in_units": 0.5,
     * "use_weight_as_amount": false} or null (no price per unit). Without the field the settings of the template are
     * used, but never its price: the price per unit is then calculated from gross_price. Without gross_price the
     * gross price is price_incl_per_unit / amount * quantity_in_units.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $template
     * @return array{gross_price: float, deposit: float, price_per_unit: array<string, mixed>|null}|Response
     */
    private function resolvePricing(array $data, ?array $template): array|Response
    {
        $gross = null;
        if (array_key_exists('gross_price', $data)) {
            if (!is_numeric($data['gross_price']) || (float) $data['gross_price'] < 0) {
                return $this->error(422, 'gross_price needs to be a number (0 or more)', ['gross_price' => $data['gross_price']]);
            }
            $gross = round((float) $data['gross_price'], 2);
        }

        if (array_key_exists('deposit', $data)) {
            if (!is_numeric($data['deposit']) || (float) $data['deposit'] < 0) {
                return $this->error(422, 'deposit needs to be a number (0 or more)', ['deposit' => $data['deposit']]);
            }
            $deposit = round((float) $data['deposit'], 2);
        } else {
            $deposit = (float) ($template['deposit'] ?? 0);
        }

        $templateUnit = $template['unit'] ?? null;
        $fromTemplate = $templateUnit && $templateUnit->price_per_unit_enabled ? [
            'name' => (string) $templateUnit->name,
            'amount' => (int) $templateUnit->amount,
            'quantity_in_units' => (float) $templateUnit->quantity_in_units,
            'use_weight_as_amount' => (bool) $templateUnit->use_weight_as_amount,
        ] : null;
        $ppu = null;
        if (array_key_exists('price_per_unit', $data)) {
            $in = $data['price_per_unit'];
            if ($in !== null && $in !== false) {
                if (!is_array($in)) {
                    return $this->error(422, 'price_per_unit needs to be an object or null');
                }
                if ($unknown = array_diff(array_keys($in), self::PRICE_PER_UNIT_FIELDS)) {
                    return $this->error(422, 'unknown fields', ['fields' => array_map(fn($f) => 'price_per_unit.' . $f, array_values($unknown))]);
                }
                $ppu = $in + ($fromTemplate ?? []) + ['name' => 'kg', 'amount' => 1, 'use_weight_as_amount' => false];
            }
        } elseif ($fromTemplate) {
            $ppu = $fromTemplate;
        }

        if ($ppu !== null) {
            if (!in_array($ppu['name'], ['kg', 'g', 'l'], true)) {
                return $this->error(422, 'price_per_unit.name needs to be kg, g or l');
            }
            if (!is_numeric($ppu['amount']) || (int) $ppu['amount'] < 1 || (float) $ppu['amount'] != (int) $ppu['amount']) {
                return $this->error(422, 'price_per_unit.amount needs to be a whole number greater than 0');
            }
            if (!isset($ppu['quantity_in_units']) || !is_numeric($ppu['quantity_in_units']) || (float) $ppu['quantity_in_units'] <= 0) {
                return $this->error(422, 'price_per_unit.quantity_in_units (approximate weight per piece) needs to be greater than 0');
            }
            $amount = (int) $ppu['amount'];
            $quantityInUnits = round((float) $ppu['quantity_in_units'], 3);
            $price = $ppu['price_incl_per_unit'] ?? null;
            if ($price === null) {
                if ($gross === null) {
                    return $this->error(422, 'gross_price or price_per_unit.price_incl_per_unit is required');
                }
                $price = round($gross / $quantityInUnits * $amount, 2);
            }
            if (!is_numeric($price) || (float) $price <= 0) {
                return $this->error(422, 'price_per_unit.price_incl_per_unit needs to be greater than 0');
            }
            $price = round((float) $price, 2);
            $gross ??= round($price / $amount * $quantityInUnits, 2);
            $ppu = [
                'price_incl_per_unit' => $price,
                'name' => $ppu['name'],
                'amount' => $amount,
                'quantity_in_units' => $quantityInUnits,
                'use_weight_as_amount' => (bool) $ppu['use_weight_as_amount'],
            ];
        }
        if ($gross === null) {
            return $this->error(422, 'gross_price is required');
        }
        return ['gross_price' => $gross, 'deposit' => $deposit, 'price_per_unit' => $ppu];
    }

    /**
     * Stock: decimal in the unit (kg, g, l) only for stock products counted by weight, otherwise whole pieces.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>|Response
     */
    private function resolveStock(array $data, bool $countedInUnits): array|Response
    {
        $stock = [];
        if (array_key_exists('quantity', $data)) {
            if (!is_numeric($data['quantity'])) {
                return $this->error(422, 'quantity needs to be a number');
            }
            if (!$countedInUnits && (float) $data['quantity'] != (int) round((float) $data['quantity'])) {
                return $this->error(422, 'quantity needs to be a whole number: this product is counted in pieces', ['quantity' => $data['quantity']]);
            }
            $stock['quantity'] = $countedInUnits ? (float) $data['quantity'] : (int) round((float) $data['quantity']);
        }
        if (array_key_exists('always_available', $data)) {
            $stock['always_available'] = $data['always_available'] ? 1 : 0;
        }
        return $stock;
    }

    /**
     * @param array{gross_price: float, deposit: float, price_per_unit: array<string, mixed>|null} $pricing
     * @param array<string, mixed> $stock
     */
    private function savePricing(string $compositeId, array $pricing, array $stock): void
    {
        $productsTable = $this->getTableLocator()->get('Products');
        $price = ['gross_price' => $pricing['gross_price']];
        if ($pricing['price_per_unit'] !== null) {
            $ppu = $pricing['price_per_unit'];
            $price += [
                'unit_product_price_per_unit_enabled' => 1,
                'unit_product_price_incl_per_unit' => $ppu['price_incl_per_unit'],
                'unit_product_name' => $ppu['name'],
                'unit_product_amount' => $ppu['amount'],
                'unit_product_quantity_in_units' => $ppu['quantity_in_units'],
                'use_weight_as_amount' => (int) $ppu['use_weight_as_amount'],
            ];
        }
        $productsTable->changePrice([[$compositeId => $price]]);
        if ($pricing['deposit'] > 0) {
            $productsTable->changeDeposit([[$compositeId => $pricing['deposit']]]);
        }
        if ($stock) {
            $productsTable->changeQuantity([[$compositeId => $stock]]);
        }
    }

    /**
     * @param array<string, mixed> $product result of toArray()
     * @param array<string, mixed>|null $template
     * @param array<string, mixed> $preview
     */
    private function createLogText(array $product, string $compositeId, ?array $template, array $preview): string
    {
        $values = [
            'gross_price' => $preview['gross_price'],
            'deposit' => $preview['deposit'],
            'tax_rate' => $preview['tax_rate'],
        ];
        if ($preview['price_per_unit'] !== null) {
            $values['price_per_unit'] = $preview['price_per_unit']['price_incl_per_unit'];
        }
        if (array_key_exists('category_ids', $preview)) {
            $values['category_ids'] = $preview['category_ids'];
        }
        $parts = [];
        foreach ($values as $field => $value) {
            $parts[] = $this->logFieldLabel($field) . ': ' . $this->logValue($field, $value);
        }
        $name = (string) $product['name'];
        foreach ($product['attributes'] ?? [] as $attribute) {
            if ($attribute['id'] === $compositeId && $attribute['name'] !== '') {
                $name .= ' : ' . $attribute['name'];
            }
        }
        $manufacturer = (string) ($product['manufacturer']['name'] ?? '');
        return 'API (' . h((string) ($this->customer->get('api_token_name') ?? '-')) . '): <b>' . h($name) . '</b> ('
            . ($manufacturer !== '' ? h($manufacturer) . ', ' : '') . 'ID ' . $compositeId . '): '
            . (str_contains($compositeId, '-') ? __('API_log_variant_created') : __('API_log_product_created_offline'))
            . ($template ? ', ' . __('API_log_template') . ': ' . h($template['name']) . ' (ID ' . $template['id'] . ')' : '')
            . '. ' . join(', ', $parts);
    }

    /**
     * Categories of a product without the internal "all products" category, sorted.
     *
     * @return list<int>
     */
    private function categoryIdsOf(Product $p): array
    {
        $allProducts = (int) Configure::read('app.categoryAllProducts');
        $ids = [];
        foreach ($p->category_products ?? [] as $cp) {
            if ((int) $cp->id_category !== $allProducts) {
                $ids[] = (int) $cp->id_category;
            }
        }
        $ids = array_values(array_unique($ids));
        sort($ids);
        return $ids;
    }

    /**
     * Validates a list of category ids (must exist). "All products" is accepted and ignored, it is always set.
     *
     * @return list<int>|Response
     */
    private function validCategoryIds(mixed $value): array|Response
    {
        if (!is_array($value) || !array_is_list($value)) {
            return $this->error(422, 'category_ids needs to be a list of category ids');
        }
        $ids = [];
        foreach ($value as $id) {
            if (!is_int($id) && !(is_string($id) && preg_match('/^\d+$/', $id))) {
                return $this->error(422, 'category_ids needs to be a list of category ids', ['category_ids' => $value]);
            }
            $ids[] = (int) $id;
        }
        $allProducts = (int) Configure::read('app.categoryAllProducts');
        $ids = array_values(array_unique(array_filter($ids, fn($id) => $id !== $allProducts)));
        sort($ids);
        if ($ids) {
            $categoriesTable = $this->getTableLocator()->get('Categories');
            $found = $categoriesTable->find()
                ->select(['id_category'])
                ->where(['Categories.id_category IN' => $ids, $categoriesTable->getExcludeCondition()])
                ->all()->extract('id_category')->toList();
            $missing = array_values(array_diff($ids, array_map('intval', $found)));
            if ($missing) {
                return $this->error(422, 'unknown categories', ['category_ids' => $missing]);
            }
        }
        return $ids;
    }

    /**
     * Same as the admin (EditCategoriesTrait): the product gets exactly these categories plus "all products".
     *
     * @param list<int> $categoryIds
     */
    private function saveCategories(int $productId, array $categoryIds): void
    {
        $categoryProductsTable = $this->getTableLocator()->get('CategoryProducts');
        $categoryProductsTable->deleteAll(['id_product' => $productId]);
        $ids = array_unique(array_merge($categoryIds, [(int) Configure::read('app.categoryAllProducts')]));
        $categoryProductsTable->saveManyOrFail($categoryProductsTable->newEntities(
            array_map(fn($id) => ['id_product' => $productId, 'id_category' => $id], array_values($ids))
        ));
    }

    /**
     * @param array<int|string> $ids
     * @return list<string>
     */
    private function categoryNames(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        return $this->getTableLocator()->get('Categories')->find()
            ->select(['name'])
            ->where(['Categories.id_category IN' => array_map('intval', $ids)])
            ->orderBy(['Categories.name' => 'ASC'])
            ->all()->extract('name')->toList();
    }

    private function manufacturerName(int $id): ?string
    {
        $manufacturer = $this->getTableLocator()->get('Manufacturers')->find()
            ->select(['name'])->where(['Manufacturers.id_manufacturer' => $id])->first();
        return $manufacturer ? (string) $manufacturer->name : null;
    }

    private function taxRateForId(int $taxId): float
    {
        if ($taxId === 0) {
            return 0.0;
        }
        $tax = $this->getTableLocator()->get('Taxes')->find()->where(['Taxes.id_tax' => $taxId])->first();
        return $tax ? (float) $tax->rate : 0.0;
    }

    /**
     * Delivery rhythm (order deadline) as stored at the product, read only.
     *
     * @return array<string, mixed>
     */
    private function deliveryRhythmOf(Product $p): array
    {
        $date = fn($d) => $d ? $d->format('Y-m-d') : null;
        return [
            'type' => (string) $p->delivery_rhythm_type,
            'count' => (int) $p->delivery_rhythm_count,
            'first_delivery_day' => $date($p->delivery_rhythm_first_delivery_day),
            'order_possible_until' => $date($p->delivery_rhythm_order_possible_until),
            'send_order_list_weekday' => $p->delivery_rhythm_send_order_list_weekday !== null ? (int) $p->delivery_rhythm_send_order_list_weekday : null,
            'send_order_list_day' => $date($p->delivery_rhythm_send_order_list_day),
        ];
    }
}
