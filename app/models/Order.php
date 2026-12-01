<?php

class Order
{
    private PDO $connection;

    private const CURRENCY = 'GHS';

    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
    }

    // Place an order for a cart inside a single transaction.
    //
    // $input must already be validated by the controller:
    //   full_name, email, phone, country, region, city,
    //   delivery_address, delivery_notes, payment_method
    //
    // Returns ['success' => bool, 'message' => string,
    //          'order_id' => ?int, 'order_number' => ?string]
    // $customerId/$addressId, when provided, must come from the
    // validated customer session — never from request input.
    // Guests pass null and keep both columns NULL as before.
    public function placeOrder(
        int $cartId,
        array $input,
        ?int $customerId = null,
        ?int $addressId = null
    ): array
    {
        $paymentMethod = $input['payment_method'];

        try {
            $this->connection->beginTransaction();

            // Load the cart's items with current product/variant data.
            // Sorted by variant id so concurrent orders always lock
            // variant rows in the same order (deadlock avoidance).
            $itemsSql = "
                SELECT
                    ci.id AS cart_item_id,
                    ci.quantity,
                    v.id AS variant_id,
                    v.price,
                    v.stock_quantity,
                    v.is_active AS variant_active,
                    v.version,
                    v.size,
                    p.id AS product_id,
                    p.name AS product_name,
                    p.is_active AS product_active
                FROM kj_cart_items ci

                JOIN kj_product_variants v
                    ON v.id = ci.variant_id

                JOIN kj_products p
                    ON p.id = v.product_id

                WHERE ci.cart_id = :cart_id
                ORDER BY v.id ASC
            ";

            $itemsStatement = $this->connection->prepare($itemsSql);
            $itemsStatement->execute(['cart_id' => $cartId]);
            $cartRows = $itemsStatement->fetchAll();

            if (empty($cartRows)) {
                $this->connection->rollBack();

                return $this->failure('Your cart is empty.');
            }

            // Resolve the delivery fee inside the transaction before
            // any order records exist. A missing rate is never
            // treated as free shipping — the order cannot be placed.
            $shipping = $this->resolveShippingRate(
                $input['country'],
                $input['region'],
                $input['city']
            );

            if ($shipping === null) {
                $this->connection->rollBack();

                return $this->failure(
                    'Delivery fees must be confirmed for your location '
                    . 'before your order can be placed. Please contact '
                    . 'us or try again later.',
                    'shipping_unavailable'
                );
            }

            if (strtoupper((string) $shipping['currency']) !== self::CURRENCY) {
                $this->connection->rollBack();

                return $this->failure(
                    'Delivery fees for your location are not available '
                    . 'in your order currency. Please contact us.',
                    'shipping_unavailable'
                );
            }

            $shippingFee = (float) $shipping['shipping_fee'];

            // Lock every involved variant+product row in ascending
            // variant-id order and revalidate against live values.
            $lockSql = "
                SELECT
                    v.id AS variant_id,
                    v.price,
                    v.stock_quantity,
                    v.is_active AS variant_active,
                    p.is_active AS product_active
                FROM kj_product_variants v
                JOIN kj_products p
                    ON p.id = v.product_id
                WHERE v.id = :variant_id
                LIMIT 1
                FOR UPDATE
            ";

            $lockStatement = $this->connection->prepare($lockSql);
            $lockedVariants = [];

            foreach ($cartRows as $row) {
                $variantId = (int) $row['variant_id'];

                $lockStatement->execute(['variant_id' => $variantId]);
                $locked = $lockStatement->fetch();

                if (!$locked
                    || !(int) $locked['variant_active']
                    || !(int) $locked['product_active']) {
                    $this->connection->rollBack();

                    return $this->failure(
                        'An item in your cart is no longer available.'
                    );
                }

                $stock = (int) $locked['stock_quantity'];
                $needed = (int) $row['quantity'];

                if ($stock < $needed) {
                    $this->connection->rollBack();

                    return $this->failure(
                        'Insufficient stock for ' . $row['product_name']
                        . ' (' . $row['version'] . ' / ' . $row['size'] . ').'
                    );
                }

                $lockedVariants[$variantId] = $locked;
            }

            // Compute every amount on the server from locked DB prices.
            $subtotal = 0.0;
            $orderItems = [];

            foreach ($cartRows as $row) {
                $variantId = (int) $row['variant_id'];
                $locked = $lockedVariants[$variantId];
                $quantity = (int) $row['quantity'];
                $unitPrice = (float) $locked['price'];
                $lineTotal = $unitPrice * $quantity;

                $subtotal += $lineTotal;

                $orderItems[] = [
                    'variant_id' => $variantId,
                    'product_name' => $row['product_name'],
                    'jersey_version' => $row['version'],
                    'jersey_size' => $row['size'],
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'line_total' => $lineTotal,
                ];
            }

            $total = $subtotal + $shippingFee;

            // Order status starts pending; payment stays unverified.
            $orderStatus = 'pending';
            $orderPaymentStatus = $paymentMethod === 'cash_on_delivery'
                ? 'unpaid'
                : 'pending';

            $orderNumber = $this->generateOrderNumber();

            $orderSql = "
                INSERT INTO kj_orders (
                    order_number,
                    user_id,
                    address_id,
                    customer_name,
                    customer_email,
                    customer_phone,
                    delivery_country,
                    delivery_region,
                    delivery_city,
                    delivery_address,
                    delivery_notes,
                    currency,
                    subtotal,
                    shipping_fee,
                    customization_fee,
                    total_amount,
                    order_status,
                    payment_status
                ) VALUES (
                    :order_number,
                    :user_id,
                    :address_id,
                    :customer_name,
                    :customer_email,
                    :customer_phone,
                    :delivery_country,
                    :delivery_region,
                    :delivery_city,
                    :delivery_address,
                    :delivery_notes,
                    :currency,
                    :subtotal,
                    :shipping_fee,
                    0.00,
                    :total_amount,
                    :order_status,
                    :payment_status
                )
            ";

            $orderStatement = $this->connection->prepare($orderSql);
            $orderStatement->execute([
                'order_number' => $orderNumber,
                'user_id' => $customerId,
                'address_id' => $addressId,
                'customer_name' => $input['full_name'],
                'customer_email' => $input['email'],
                'customer_phone' => $input['phone'],
                'delivery_country' => $input['country'],
                'delivery_region' => $input['region'] !== ''
                    ? $input['region']
                    : null,
                'delivery_city' => $input['city'],
                'delivery_address' => $input['delivery_address'],
                'delivery_notes' => $input['delivery_notes'] !== ''
                    ? $input['delivery_notes']
                    : null,
                'currency' => self::CURRENCY,
                'subtotal' => $subtotal,
                'shipping_fee' => $shippingFee,
                'total_amount' => $total,
                'order_status' => $orderStatus,
                'payment_status' => $orderPaymentStatus,
            ]);

            $orderId = (int) $this->connection->lastInsertId();

            // Snapshot each line with the price captured at order time.
            $itemSql = "
                INSERT INTO kj_order_items (
                    order_id,
                    variant_id,
                    product_name,
                    jersey_version,
                    jersey_size,
                    quantity,
                    unit_price,
                    customization_fee,
                    line_total
                ) VALUES (
                    :order_id,
                    :variant_id,
                    :product_name,
                    :jersey_version,
                    :jersey_size,
                    :quantity,
                    :unit_price,
                    0.00,
                    :line_total
                )
            ";

            $itemStatement = $this->connection->prepare($itemSql);

            foreach ($orderItems as $item) {
                $itemStatement->execute([
                    'order_id' => $orderId,
                    'variant_id' => $item['variant_id'],
                    'product_name' => $item['product_name'],
                    'jersey_version' => $item['jersey_version'],
                    'jersey_size' => $item['jersey_size'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'line_total' => $item['line_total'],
                ]);
            }

            // Payment record is always created pending — it is only
            // marked successful later by administrator verification.
            $paymentSql = "
                INSERT INTO kj_payments (
                    order_id,
                    payment_method,
                    payment_provider,
                    transaction_reference,
                    amount,
                    currency,
                    payment_status,
                    paid_at
                ) VALUES (
                    :order_id,
                    :payment_method,
                    NULL,
                    NULL,
                    :amount,
                    :currency,
                    'pending',
                    NULL
                )
            ";

            $paymentStatement = $this->connection->prepare($paymentSql);
            $paymentStatement->execute([
                'order_id' => $orderId,
                'payment_method' => $paymentMethod,
                'amount' => $total,
                'currency' => self::CURRENCY,
            ]);

            // Initial audit entry for the order lifecycle.
            $historySql = "
                INSERT INTO kj_order_status_history (
                    order_id,
                    changed_by,
                    previous_status,
                    new_status,
                    notes
                ) VALUES (
                    :order_id,
                    NULL,
                    NULL,
                    'pending',
                    'Order placed'
                )
            ";

            $historyStatement = $this->connection->prepare($historySql);
            $historyStatement->execute(['order_id' => $orderId]);

            // Deduct stock atomically. The conditional UPDATE guards
            // against overselling even if state changed unexpectedly.
            $stockSql = "
                UPDATE kj_product_variants
                SET stock_quantity = stock_quantity - :quantity
                WHERE id = :variant_id
                AND stock_quantity >= :quantity_check
                AND is_active = 1
            ";

            $stockStatement = $this->connection->prepare($stockSql);

            foreach ($orderItems as $item) {
                $stockStatement->execute([
                    'quantity' => $item['quantity'],
                    'variant_id' => $item['variant_id'],
                    'quantity_check' => $item['quantity'],
                ]);

                if ($stockStatement->rowCount() !== 1) {
                    $this->connection->rollBack();

                    return $this->failure(
                        'Insufficient stock for one or more items.'
                    );
                }

                // Record the stock movement for inventory auditing.
                $newStockStmt = $this->connection->prepare(
                    "SELECT stock_quantity FROM kj_product_variants WHERE id = :vid"
                );
                $newStockStmt->execute([':vid' => $item['variant_id']]);
                $newQty = (int) $newStockStmt->fetchColumn();
                $this->connection->prepare("
                    INSERT INTO kj_stock_movements
                        (variant_id, movement_type, quantity_change,
                         previous_quantity, new_quantity, reason, order_id)
                    VALUES (:vid, 'order', :change, :prev, :new, :reason, :oid)
                ")->execute([
                    ':vid' => $item['variant_id'],
                    ':change' => -(int) $item['quantity'],
                    ':prev' => $newQty + (int) $item['quantity'],
                    ':new' => $newQty,
                    ':reason' => 'Order ' . $orderNumber,
                    ':oid' => $orderId,
                ]);
            }

            // Finalize the cart: mark converted and clear its items.
            $cartSql = "
                UPDATE kj_carts
                SET status = 'converted'
                WHERE id = :cart_id
                AND status = 'active'
            ";

            $cartStatement = $this->connection->prepare($cartSql);
            $cartStatement->execute(['cart_id' => $cartId]);

            if ($cartStatement->rowCount() !== 1) {
                $this->connection->rollBack();

                return $this->failure(
                    'Your cart could not be finalized. Please try again.'
                );
            }

            $deleteItemsSql = "
                DELETE FROM kj_cart_items
                WHERE cart_id = :cart_id
            ";

            $deleteItemsStatement = $this->connection->prepare($deleteItemsSql);
            $deleteItemsStatement->execute(['cart_id' => $cartId]);

            $this->connection->commit();

            // Notify admins of the new order (in-app inbox).
            try {
                require_once __DIR__ . '/Notification.php';
                (new Notification($this->connection))->notifyAdmins(
                    'New order ' . $orderNumber,
                    $input['full_name'] . ' placed order ' . $orderNumber
                        . ' for GHS ' . number_format((float) $total, 2) . '.',
                    $orderId
                );
            } catch (Throwable $e) {
                error_log('Order notification failed: ' . $e->getMessage());
            }

            return [
                'success' => true,
                'message' => 'Your order has been placed.',
                'order_id' => $orderId,
                'order_number' => $orderNumber,
            ];
        } catch (PDOException $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }

            error_log($error->getMessage());

            return $this->failure(
                'Could not place your order. Please try again.'
            );
        }
    }

    // Whether any active shipping zone has at least one active rate.
    // Used for checkout display only — the authoritative per-address
    // lookup happens inside placeOrder().
    public function hasActiveShippingRates(): bool
    {
        $statement = $this->connection->query("
            SELECT 1
            FROM kj_shipping_rates r
            JOIN kj_shipping_zones z
                ON z.id = r.zone_id
            WHERE r.is_active = 1
              AND z.is_active = 1
            LIMIT 1
        ");

        return $statement->fetch() !== false;
    }

    // Find the most specific active shipping rate for a delivery
    // address. Country matches either the ISO code or the stored
    // country name; region and city are wildcards when the zone
    // leaves them empty. Must be called inside a transaction — the
    // selected zone/rate rows are locked FOR UPDATE so the fee
    // cannot change before commit.
    private function resolveShippingRate(
        string $country,
        string $region,
        string $city
    ): ?array {
        $sql = "
            SELECT
                r.id AS rate_id,
                r.shipping_fee,
                r.currency
            FROM kj_shipping_zones z
            JOIN kj_shipping_rates r
                ON r.zone_id = z.id
            WHERE z.is_active = 1
              AND r.is_active = 1
              AND (
                  UPPER(z.country_code) = UPPER(:country_code)
                  OR LOWER(z.country) = LOWER(:country_name)
              )
              AND (
                  z.region IS NULL
                  OR z.region = ''
                  OR (
                      :region_check != ''
                      AND LOWER(z.region) = LOWER(:region_value)
                  )
              )
              AND (
                  z.city IS NULL
                  OR z.city = ''
                  OR (
                      :city_check != ''
                      AND LOWER(z.city) = LOWER(:city_value)
                  )
              )
            ORDER BY
                (z.region IS NOT NULL AND z.region != '')
                + (z.city IS NOT NULL AND z.city != '') DESC,
                r.id ASC
            LIMIT 1
            FOR UPDATE
        ";

        $statement = $this->connection->prepare($sql);
        $statement->execute([
            'country_code' => strtoupper(trim($country)),
            'country_name' => trim($country),
            'region_check' => trim($region),
            'region_value' => trim($region),
            'city_check' => trim($city),
            'city_value' => trim($city),
        ]);

        $rate = $statement->fetch();

        return $rate === false ? null : $rate;
    }

    // Server-generated, non-sequential order reference.
    private function generateOrderNumber(): string
    {
        return 'KJ-' . date('Ymd') . '-'
            . strtoupper(bin2hex(random_bytes(4)));
    }

    private function failure(string $message, ?string $code = null): array
    {
        return [
            'success' => false,
            'message' => $message,
            'code' => $code,
            'order_id' => null,
            'order_number' => null,
        ];
    }
}
