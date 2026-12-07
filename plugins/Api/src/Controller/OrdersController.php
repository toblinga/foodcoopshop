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

use App\Mailer\AppMailer;
use App\Model\Entity\OrderDetail;
use App\Model\Table\CustomerPermissionsTable as P;
use App\Services\CartService;
use Cake\Core\Configure;
use Cake\Http\Response;
use Cake\I18n\Date;
use Cake\Routing\Router;

/**
 * GET /api/v1/orders – ordered products (order details), read only.
 *
 * One row per ordered product (or variant) and customer, with pickup day and state. Meant for stock keeping
 * (what is ordered but not picked up yet) and for questions like "who ordered product X".
 * Contains member names, therefore its own permission (api.orders.read). Prices, tax and deposit are per row
 * (enough for delivery notes per customer).
 *
 * To not hand out the whole history by accident, at least one filter is required:
 * pickup_day_from, pickup_day_to, product_id, customer_id or modified_since.
 */
class OrdersController extends ApiAppController
{
    private const MAX_ROWS = 10000;
    private const MAX_ITEMS = 50;
    private const MAX_DAYS_AHEAD = 120;

    public function initialize(): void
    {
        parent::initialize();
        $this->loadComponent('Flash'); // CartService reports into the flash messages
    }

    /**
     * POST /api/v1/orders – instant order for a member ("Sofort-Bestellung"), directly for a chosen pickup day.
     *
     * Body: {"customer_id": 12, "pickup_day": "2026-11-27", "items": [{"product_id": 346, "attribute_id": 0,
     * "amount": 2, "quantity_in_units": 0.8}]}. `?dry_run=1` only checks and returns the prices (nothing is saved).
     *
     * It uses the very same cart code as the admin instant order (availability, prices, deposit, tax, stock,
     * confirmation e-mail, action log "instant order added"), only the pickup day is chosen by the caller instead of
     * being "today" - so no second step "change pickup day" is needed afterwards.
     */
    public function add(): Response
    {
        if ($r = $this->requirePermission(P::API_ORDERS_WRITE)) {
            return $r;
        }
        if (Configure::read('appDb.FCS_CUSTOMER_CAN_SELECT_PICKUP_DAY')) {
            return $this->error(409, 'not supported while customers select the pickup day themselves');
        }
        $body = $this->body();
        $dryRun = !empty($this->getRequest()->getQuery('dry_run'));

        $pickupDay = $this->parseDay((string) ($body['pickup_day'] ?? ''));
        if ($pickupDay === null) {
            return $this->error(422, 'pickup_day needs a date (YYYY-MM-DD)');
        }
        $today = new Date();
        if ($pickupDay->format('Y-m-d') < $today->format('Y-m-d')) {
            return $this->error(422, 'pickup_day must not be in the past');
        }
        if ($pickupDay->format('Y-m-d') > $today->modify('+' . self::MAX_DAYS_AHEAD . ' days')->format('Y-m-d')) {
            return $this->error(422, 'pickup_day is too far in the future');
        }

        $items = [];
        $rawItems = $body['items'] ?? null;
        if (!is_array($rawItems) || count($rawItems) < 1 || count($rawItems) > self::MAX_ITEMS) {
            return $this->error(422, 'items needs 1 to ' . self::MAX_ITEMS . ' entries');
        }
        foreach (array_values($rawItems) as $i => $raw) {
            $amount = is_array($raw) ? ($raw['amount'] ?? null) : null;
            $productId = is_array($raw) ? (int) ($raw['product_id'] ?? 0) : 0;
            if ($productId < 1 || !is_numeric($amount) || (int) $amount != $amount || (int) $amount < 1
                || (int) $amount > Configure::read('app.maxProductAmountForCart')) {
                return $this->error(422, 'items[' . $i . ']: product_id and a whole amount >= 1 are required');
            }
            $qiu = $raw['quantity_in_units'] ?? null;
            if ($qiu !== null && (!is_numeric($qiu) || (float) $qiu <= 0)) {
                return $this->error(422, 'items[' . $i . ']: quantity_in_units must be a positive number');
            }
            $items[] = [
                'product_id' => $productId,
                'attribute_id' => (int) ($raw['attribute_id'] ?? 0),
                'amount' => (int) $amount,
                'quantity_in_units' => $qiu === null ? -1.0 : (float) $qiu,
            ];
        }

        /** @var \App\Model\Entity\Customer|null $orderCustomer */
        $orderCustomer = $this->getTableLocator()->get('Customers')->find('all',
            conditions: ['Customers.id_customer' => (int) ($body['customer_id'] ?? 0), 'Customers.active' => 1],
            contain: ['AddressCustomers'],
        )->first();
        if ($orderCustomer === null || !empty($orderCustomer->is_api_user)) {
            return $this->error(404, 'customer not found or not active');
        }

        $request = $this->getRequest();
        $session = $request->getSession();
        $session->write('OriginalIdentity', $this->customer);
        $session->write('OrderIdentity', $orderCustomer);
        Configure::write('app.apiInstantOrderPickupDay', $pickupDay->format('Y-m-d'));
        $identity = $orderCustomer; // the Customer entity is the app's identity object
        // the admin ticks the two checkboxes of the checkout form on behalf of the member - so does the API
        $orderRequest = $request->withAttribute('identity', $identity)->withParsedBody([
            'cancellation_terms_accepted' => 1,
            'general_terms_and_conditions_accepted' => 1,
        ]);
        $this->setRequest($orderRequest);
        Router::setRequest($orderRequest);
        $identity->setCart($identity->getCart()); // like the app does for every logged in customer

        $cartService = new CartService($this);
        $cartFilled = false;
        try {
            $cartService->doEmptyCart();
            $cartFilled = true;
            $errors = [];
            $cartProductsTable = $this->getTableLocator()->get('CartProducts');
            foreach ($items as $i => $item) {
                $result = $cartProductsTable->add($item['product_id'], $item['attribute_id'], $item['amount'], $item['quantity_in_units']);
                if (is_array($result)) {
                    $errors[] = ['item' => $i, 'product_id' => $item['product_id'], 'message' => $this->plain((string) $result['msg'])];
                }
            }
            if ($errors) {
                return $this->error(422, 'order not possible', ['items' => $errors]);
            }
            $identity->setCart($identity->getCart());
            $cart = $identity->getCart();
            $cartProductIds = array_map(fn($p) => (int) $p['cartProductId'], $cart['CartProducts']);
            $summary = $this->summary($cart, $orderCustomer, $pickupDay);

            // optional guard: the caller confirmed this total (e.g. after a preview) - refuse if prices changed meanwhile
            if (!$dryRun && isset($body['expected_total']) && is_numeric($body['expected_total'])
                && abs((float) $body['expected_total'] - $summary['total']) > 0.005) {
                return $this->error(409, 'the total changed since the preview', [
                    'expected_total' => (float) $body['expected_total'], 'total' => $summary['total'],
                ]);
            }

            if ($dryRun) {
                return $this->json(['dry_run' => true] + $summary);
            }

            $finished = $cartService->finish();
            $vars = $this->viewBuilder()->getVars();
            if (!empty($vars['cartErrors']) || !empty($vars['formErrors'])) {
                $messages = [];
                array_walk_recursive($vars['cartErrors'], function ($m) use (&$messages) {
                    $messages[] = $this->plain((string) $m);
                });
                return $this->error(422, 'order not possible', ['items' => array_map(fn($m) => ['message' => $m], $messages)]);
            }
            $cartFilled = false; // the cart is saved as an order now

            $orderDetails = $this->getTableLocator()->get('OrderDetails')->find()
                ->contain(['OrderDetailUnits'])
                ->where(['OrderDetails.id_cart_product IN' => $cartProductIds])
                ->orderBy(['OrderDetails.id_order_detail' => 'ASC'])->all();
            $rows = [];
            foreach ($orderDetails as $od) {
                $unit = $od->order_detail_unit ?? null;
                $rows[] = [
                    'id' => (int) $od->id_order_detail,
                    'product_id' => (int) $od->product_id,
                    'attribute_id' => $od->product_attribute_id ? (int) $od->product_attribute_id : null,
                    // exactly as stored (and shown in the shop's order list): name incl. unity, amount, gross price
                    'product_name' => (string) $od->product_name,
                    'amount' => (int) $od->product_amount,
                    'quantity_in_units' => $unit && $unit->product_quantity_in_units !== null ? (float) $unit->product_quantity_in_units : null,
                    'unit' => $unit ? (string) $unit->unit_name : null,
                    'pickup_day' => $od->pickup_day?->format('Y-m-d'),
                    'total_price_tax_incl' => (float) $od->total_price_tax_incl,
                    'deposit' => (float) $od->deposit,
                ];
            }
            return $this->json(['dry_run' => false, 'cart_id' => (int) $finished['Cart']->id_cart, 'order_details' => $rows] + $summary, 201);
        } finally {
            if ($cartFilled) {
                try {
                    $cartService->doEmptyCart();
                } catch (\Throwable) {
                    // best effort, the cart is only a scratch cart of the API
                }
            }
            Configure::delete('app.apiInstantOrderPickupDay');
            $session->delete('OrderIdentity');
            $session->delete('OriginalIdentity');
            $this->setRequest($request);
            Router::setRequest($request);
        }
    }

    /**
     * @param array<string, mixed> $cart
     * @return array<string, mixed>
     */
    private function summary(array $cart, mixed $customer, Date $pickupDay): array
    {
        $items = [];
        foreach ($cart['CartProducts'] as $p) {
            $items[] = [
                'product_name' => (string) ($p['productName'] ?? ''),
                'unity' => (string) ($p['unity'] ?? ''),
                'amount' => (int) $p['amount'],
                'quantity_in_units' => isset($p['quantityInUnits']) ? (float) $p['quantityInUnits'] : null,
                'unit' => isset($p['unitName']) ? (string) $p['unitName'] : null,
                'price' => round((float) $p['price'], 2),
                'deposit' => round((float) $p['deposit'], 2),
                'discount_percent' => isset($p['discountPercent']) ? (float) $p['discountPercent'] : null,
                'original_price' => isset($p['originalPrice']) ? round((float) $p['originalPrice'], 2) : null,
            ];
        }
        $sum = round((float) $cart['CartProductSum'], 2);
        $deposit = round((float) $cart['CartDepositSum'], 2);
        return [
            'customer' => ['id' => (int) $customer->id_customer, 'name' => trim((string) $customer->name)],
            'pickup_day' => $pickupDay->format('Y-m-d'),
            'items' => $items,
            'total_price_tax_incl' => $sum,
            'total_deposit' => $deposit,
            'total' => round($sum + $deposit, 2),
        ];
    }

    private function plain(string $html): string
    {
        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * PATCH /api/v1/orders – move the open order of a member from one pickup day to another.
     *
     * Body: {"customer_id": 12, "from_pickup_day": "2026-11-20", "pickup_day": "2026-11-27", "send_email": true,
     * "reason": "...", "order_detail_ids": [..]}. All not yet billed order details of that member on the old day are
     * moved (the optional ids pin exactly the previewed rows: if the rows changed meanwhile the call is refused with 409).
     * `?dry_run=1` only returns what would be moved. Same effects as "change pickup day" in the admin order list:
     * validation, e-mail to the member (default on), action log "order_detail_pickup_day_changed".
     */
    public function move(): Response
    {
        if ($r = $this->requirePermission(P::API_ORDERS_WRITE)) {
            return $r;
        }
        $body = $this->body();
        $dryRun = !empty($this->getRequest()->getQuery('dry_run'));
        $from = $this->parseDay((string) ($body['from_pickup_day'] ?? ''));
        $to = $this->parseDay((string) ($body['pickup_day'] ?? ''));
        $customerId = (int) ($body['customer_id'] ?? 0);
        if ($customerId < 1 || $from === null || $to === null) {
            return $this->error(422, 'customer_id, from_pickup_day and pickup_day (YYYY-MM-DD) are required');
        }
        $today = new Date();
        if ($to->format('Y-m-d') < $today->format('Y-m-d')) {
            return $this->error(422, 'pickup_day must not be in the past');
        }
        if ($to->format('Y-m-d') > $today->modify('+' . self::MAX_DAYS_AHEAD . ' days')->format('Y-m-d')) {
            return $this->error(422, 'pickup_day is too far in the future');
        }
        if ($to->format('Y-m-d') === $from->format('Y-m-d')) {
            return $this->error(422, 'pickup_day is the same as from_pickup_day');
        }

        $orderDetailsTable = $this->getTableLocator()->get('OrderDetails');
        $rows = $orderDetailsTable->find('all',
            conditions: [
                'OrderDetails.id_customer' => $customerId,
                'OrderDetails.pickup_day' => $from->format('Y-m-d'),
                'OrderDetails.order_state IN' => [OrderDetail::STATE_OPEN, OrderDetail::STATE_ORDER_LIST_SENT_TO_MANUFACTURER],
            ],
            contain: ['Customers', 'Products.Manufacturers', 'OrderDetailUnits'],
        )->orderBy(['OrderDetails.id_order_detail' => 'ASC'])->all()->toList();
        if (!$rows) {
            return $this->error(404, 'no open order of this customer on that pickup day');
        }
        if (isset($body['order_detail_ids']) && is_array($body['order_detail_ids'])) {
            $given = array_map('intval', $body['order_detail_ids']);
            $found = array_map(fn($od) => (int) $od->id_order_detail, $rows);
            sort($given);
            sort($found);
            if ($given !== $found) {
                return $this->error(409, 'the order changed since the preview', ['order_detail_ids' => $found]);
            }
        }

        $first = $orderDetailsTable->patchEntity($rows[0], ['pickup_day' => $to->format('Y-m-d')], ['validate' => 'pickupDay']);
        if ($first->hasErrors()) {
            return $this->error(422, 'pickup day not valid', ['items' => array_map(
                fn($m) => ['message' => $m], $orderDetailsTable->getAllValidationErrors($first))]);
        }

        $customer = $rows[0]->customer;
        $send = !array_key_exists('send_email', $body) || !empty($body['send_email']);
        $summary = [
            'customer' => ['id' => (int) $customer->id_customer, 'name' => trim((string) $customer->name)],
            'from_pickup_day' => $from->format('Y-m-d'),
            'pickup_day' => $to->format('Y-m-d'),
            'send_email' => $send,
            'order_details' => array_map(fn($od) => $this->orderDetailRow($od, $from->format('Y-m-d')), $rows),
        ];
        $summary['total_price_tax_incl'] = round(array_sum(array_column($summary['order_details'], 'total_price_tax_incl')), 2);
        $summary['total_deposit'] = round(array_sum(array_column($summary['order_details'], 'deposit')), 2);
        $summary['total'] = round($summary['total_price_tax_incl'] + $summary['total_deposit'], 2);
        if ($dryRun) {
            return $this->json(['dry_run' => true] + $summary);
        }

        $timeHelper = Configure::read('app.timeHelper');
        $oldDay = $timeHelper->getDateFormattedWithWeekday(strtotime($from->format('Y-m-d')));
        $newDay = $timeHelper->getDateFormattedWithWeekday(strtotime($to->format('Y-m-d')));
        // Grund ist reiner Text: alle Tags und Attribute raus, danach escapen,
        // weil der ActionLog-Text und die E-Mail als HTML ausgegeben werden
        $reason = htmlspecialchars(strip_tags(trim((string) ($body['reason'] ?? ''))), ENT_QUOTES, 'UTF-8');
        $ids = [];
        foreach ($rows as $od) {
            $entity = $orderDetailsTable->patchEntity($od, ['pickup_day' => $to->format('Y-m-d')]);
            $orderDetailsTable->save($entity);
            $ids[] = (int) $od->id_order_detail;
        }
        $summary['order_details'] = array_map(fn($od) => $this->orderDetailRow($od, $to->format('Y-m-d')), $rows);

        if ($send) {
            $email = new AppMailer();
            $email->viewBuilder()->setTemplate('Admin.order_detail_pickup_day_changed');
            $email->setTo($customer->email)
                ->setSubject(__('The_pickup_day_of_your_order_was_changed_to') . ': ' . $newDay)
                ->setViewVars([
                    'orderDetails' => $rows,
                    'customer' => $customer,
                    'newsletterCustomer' => $customer,
                    'identity' => $this->customer,
                    'oldPickupDay' => $oldDay,
                    'newPickupDay' => $newDay,
                    'editPickupDayReason' => $reason,
                ]);
            $email->addToQueue();
        }

        $message = __('The_pickup_day_of_{0,plural,=1{1_product} other{#_products}}_was_changed_successfully_to_{1}.', [
            count($ids), '<b>' . $newDay . '</b>',
        ]);
        if ($reason !== '') {
            $message .= ' ' . __('Reason') . ': <b>"' . $reason . '"</b>';
        }
        $this->getTableLocator()->get('ActionLogs')->customSave(
            'order_detail_pickup_day_changed', (int) $this->customer->id_customer, 0, 'order_details',
            $message . ' Ids: ' . join(', ', $ids));

        return $this->json(['dry_run' => false, 'moved' => count($ids)] + $summary);
    }

    /**
     * @return array<string, mixed>
     */
    private function orderDetailRow(\App\Model\Entity\OrderDetail $od, string $day): array
    {
        $unit = $od->order_detail_unit ?? null;
        return [
            'id' => (int) $od->id_order_detail,
            'product_id' => (int) $od->product_id,
            'attribute_id' => $od->product_attribute_id ? (int) $od->product_attribute_id : null,
            'product_name' => (string) $od->product_name,
            'amount' => (int) $od->product_amount,
            'quantity_in_units' => $unit && $unit->product_quantity_in_units !== null ? (float) $unit->product_quantity_in_units : null,
            'unit' => $unit ? (string) $unit->unit_name : null,
            'pickup_day' => $day,
            'state' => (int) $od->order_state,
            'total_price_tax_incl' => (float) $od->total_price_tax_incl,
            'deposit' => (float) $od->deposit,
        ];
    }

    /**
     * PUT /api/v1/pickup-day-comment – comment of a member for one pickup day (the same field as the comment in the
     * admin order list, shown in the order list and the order PDF). Body: {"customer_id": 12, "pickup_day":
     * "2026-11-27", "comment": "Bitte Tasche mitbringen"}. An empty comment clears it. Only for a day on which the
     * member has an order, and only if the order comment is switched on in the settings. `?dry_run=1` shows the
     * change without saving. Action log "order_comment_changed" (with the token name as the acting user).
     */
    public function comment(): Response
    {
        if ($r = $this->requirePermission(P::API_ORDERS_WRITE)) {
            return $r;
        }
        if (!Configure::read('appDb.FCS_ORDER_COMMENT_ENABLED')) {
            return $this->error(409, 'order comments are switched off in the settings');
        }
        $body = $this->body();
        $dryRun = !empty($this->getRequest()->getQuery('dry_run'));
        $customerId = (int) ($body['customer_id'] ?? 0);
        $day = $this->parseDay((string) ($body['pickup_day'] ?? ''));
        if ($customerId < 1 || $day === null) {
            return $this->error(422, 'customer_id and pickup_day (YYYY-MM-DD) are required');
        }
        if (!isset($body['comment']) || !is_string($body['comment'])) {
            return $this->error(422, 'comment must be a text (empty text clears the comment)');
        }
        // same cleaning as the admin form: no HTML except bold
        $comment = htmlspecialchars_decode(strip_tags(trim($body['comment']), '<strong><b>'));
        if (mb_strlen($comment) > 500) {
            return $this->error(422, 'comment has at most 500 characters');
        }
        $dayString = $day->format('Y-m-d');
        if ($dayString < (new Date())->format('Y-m-d')) {
            return $this->error(422, 'pickup_day must not be in the past');
        }

        /** @var \App\Model\Entity\Customer|null $customer */
        $customer = $this->getTableLocator()->get('Customers')->find('all',
            conditions: ['Customers.id_customer' => $customerId, 'Customers.active' => 1],
        )->first();
        if ($customer === null || !empty($customer->is_api_user)) {
            return $this->error(404, 'customer not found or not active');
        }
        $hasOrder = $this->getTableLocator()->get('OrderDetails')->find()
            ->where(['OrderDetails.id_customer' => $customerId, 'OrderDetails.pickup_day' => $dayString])
            ->count() > 0;
        if (!$hasOrder) {
            return $this->error(404, 'no order of this customer on that pickup day');
        }

        $pickupDaysTable = $this->getTableLocator()->get('PickupDays');
        $existing = $pickupDaysTable->find('all', conditions: ['customer_id' => $customerId, 'pickup_day' => $dayString])->first();
        $summary = [
            'customer' => ['id' => $customerId, 'name' => trim((string) $customer->name)],
            'pickup_day' => $dayString,
            'comment' => $comment,
            'previous_comment' => (string) ($existing?->comment ?? ''),
        ];
        if ($dryRun) {
            return $this->json(['dry_run' => true] + $summary);
        }

        $result = $pickupDaysTable->insertOrUpdate(
            ['customer_id' => $customerId, 'pickup_day' => $dayString],
            ['comment' => $comment],
        );
        if ($result === false) {
            return $this->error(422, 'comment not saved', ['items' => [['message' => 'comment could not be saved']]]);
        }

        $this->getTableLocator()->get('ActionLogs')->customSave(
            'order_comment_changed', (int) $this->customer->id_customer, $customerId, 'customers',
            __('The_pickup_day_comment_of_{0}_was_changed:', [$customer->name]) . ' <div class="changed">'
            . htmlspecialchars($comment) . ' </div> ' . $dayString,
        );
        return $this->json(['dry_run' => false, 'saved' => true] + $summary);
    }

    public function index(): Response
    {
        if ($r = $this->requirePermission(P::API_ORDERS_READ)) {
            return $r;
        }
        $q = $this->getRequest()->getQueryParams();
        if (!array_intersect(['pickup_day_from', 'pickup_day_to', 'product_id', 'customer_id', 'modified_since'], array_keys($q))) {
            return $this->error(422, 'at least one filter is required', [
                'filters' => ['pickup_day_from', 'pickup_day_to', 'product_id', 'customer_id', 'modified_since'],
            ]);
        }

        $query = $this->getTableLocator()->get('OrderDetails')->find()
            ->contain(['Customers', 'OrderDetailUnits', 'OrderDetailDiscounts'])
            ->orderBy(['OrderDetails.pickup_day' => 'ASC', 'OrderDetails.id_order_detail' => 'ASC'])
            ->limit(self::MAX_ROWS);

        foreach (['pickup_day_from' => '>=', 'pickup_day_to' => '<='] as $param => $operator) {
            if (!empty($q[$param])) {
                $day = $this->parseDay((string) $q[$param]);
                if ($day === null) {
                    return $this->error(422, $param . ' needs a date (YYYY-MM-DD)');
                }
                $query->where(['OrderDetails.pickup_day ' . $operator => $day]);
            }
        }
        if (isset($q['product_id'])) {
            $query->where(['OrderDetails.product_id' => (int) $q['product_id']]);
        }
        if (isset($q['attribute_id'])) {
            $query->where(['OrderDetails.product_attribute_id' => (int) $q['attribute_id']]);
        }
        if (isset($q['customer_id'])) {
            $query->where(['OrderDetails.id_customer' => (int) $q['customer_id']]);
        }
        if (isset($q['state'])) {
            $states = array_values(array_filter(array_map('intval', explode(',', (string) $q['state']))));
            if ($states) {
                $query->where(['OrderDetails.order_state IN' => $states]);
            }
        }
        if (!empty($q['modified_since'])) {
            try {
                $query->where(['OrderDetails.modified >=' => new \Cake\I18n\DateTime((string) $q['modified_since'])]);
            } catch (\Exception) {
                return $this->error(422, 'modified_since needs a date');
            }
        }

        $rows = [];
        foreach ($query->all() as $od) {
            $unit = $od->order_detail_unit ?? null;
            $rows[] = [
                'id' => (int) $od->id_order_detail,
                'product_id' => (int) $od->product_id,
                'attribute_id' => $od->product_attribute_id ? (int) $od->product_attribute_id : null,
                'product_name' => (string) $od->product_name,
                'amount' => (int) $od->product_amount,
                // goods counted by weight: ordered quantity in the unit of the product
                'quantity_in_units' => $unit && $unit->product_quantity_in_units !== null ? (float) $unit->product_quantity_in_units : null,
                'unit' => $unit ? (string) $unit->unit_name : null,
                'pickup_day' => $od->pickup_day?->format('Y-m-d'),
                'state' => (int) $od->order_state,
                'customer' => ['id' => (int) $od->id_customer, 'name' => $od->customer ? trim((string) $od->customer->name) : ''],
                'total_price_tax_incl' => (float) $od->total_price_tax_incl,
                'total_price_tax_excl' => (float) $od->total_price_tax_excl,
                'tax_rate' => (float) $od->tax_rate,
                'deposit' => (float) $od->deposit,
                'created' => $od->created?->toIso8601String(),
            ] + $this->discountFields($od);
        }
        return $this->json(['count' => count($rows), 'truncated' => count($rows) >= self::MAX_ROWS, 'orders' => $rows]);
    }

    /**
     * Aktion: Rabatt der Bestellposition. total_price_tax_incl ist immer der bezahlte Preis (mit Rabatt, ohne Pfand),
     * original_* der Preis ohne Rabatt, discount_amount_tax_incl die Differenz. Ohne Aktion: discount_percent null.
     *
     * @return array<string, mixed>
     */
    private function discountFields(\App\Model\Entity\OrderDetail $od): array
    {
        $discount = $od->order_detail_discount ?? null;
        if (empty($discount)) {
            return [
                'discount_percent' => null,
                'original_unit_price_tax_incl' => null,
                'original_price_incl_per_unit' => null,
                'original_total_price_tax_incl' => null,
                'original_total_price_tax_excl' => null,
                'discount_amount_tax_incl' => null,
            ];
        }
        $originalTotal = round((float) $discount->original_total_price_tax_incl, 2);
        return [
            'discount_percent' => (float) $discount->discount_percent,
            'original_unit_price_tax_incl' => round((float) $discount->original_unit_price_tax_incl, 2),
            'original_price_incl_per_unit' => $discount->original_price_incl_per_unit !== null ? (float) $discount->original_price_incl_per_unit : null,
            'original_total_price_tax_incl' => $originalTotal,
            'original_total_price_tax_excl' => round((float) $discount->original_total_price_tax_excl, 6),
            'discount_amount_tax_incl' => round($originalTotal - (float) $od->total_price_tax_incl, 2),
        ];
    }

    private function parseDay(string $value): ?Date
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        try {
            return new Date($value);
        } catch (\Exception) {
            return null;
        }
    }
}
