<?php

require_once __DIR__ . '/../services/Money.php';

// Read-only queries for the admin order list.
// Every method uses prepared statements; filter values are validated
// against the real ENUM definitions before reaching the database.
class AdminOrder
{
    private const ORDER_STATUSES = [
        'pending',
        'confirmed',
        'processing',
        'shipped',
        'delivered',
        'cancelled',
    ];

    private const PAYMENT_STATUSES = [
        'unpaid',
        'pending',
        'paid',
        'failed',
        'refunded',
    ];

    private const MAX_PER_PAGE = 100;

    // Allowed order-status transitions. Anything not listed here is
    // rejected server-side. 'delivered' and 'cancelled' are terminal.
    private const TRANSITIONS = [
        'pending' => ['confirmed', 'processing', 'cancelled'],
        'confirmed' => ['processing', 'cancelled'],
        'processing' => ['shipped', 'cancelled'],
        'shipped' => ['delivered'],
        'delivered' => [],
        'cancelled' => [],
    ];

    private PDO $connection;

    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
    }

    // Sanitize raw GET input into safe filter values.
    public static function sanitizeFilters(array $get): array
    {
        $filters = [
            'order_status' => '',
            'payment_status' => '',
            'search' => '',
        ];

        $orderStatus = trim((string) ($get['order_status'] ?? ''));
        if (in_array($orderStatus, self::ORDER_STATUSES, true)) {
            $filters['order_status'] = $orderStatus;
        }

        $paymentStatus = trim((string) ($get['payment_status'] ?? ''));
        if (in_array($paymentStatus, self::PAYMENT_STATUSES, true)) {
            $filters['payment_status'] = $paymentStatus;
        }

        $search = trim((string) ($get['search'] ?? ''));
        if (mb_strlen($search) <= 100) {
            $filters['search'] = $search;
        }

        return $filters;
    }

    public static function clampPerPage(int $perPage): int
    {
        if ($perPage < 1) {
            return 20;
        }

        return min($perPage, self::MAX_PER_PAGE);
    }

    // Build the shared WHERE clause and bound parameters.
    // Returns [sqlFragment, params].
    private function buildWhere(array $filters): array
    {
        $conditions = [];
        $params = [];

        if ($filters['order_status'] !== '') {
            $conditions[] = 'o.order_status = :order_status';
            $params['order_status'] = $filters['order_status'];
        }

        if ($filters['payment_status'] !== '') {
            $conditions[] = 'o.payment_status = :payment_status';
            $params['payment_status'] = $filters['payment_status'];
        }

        if ($filters['search'] !== '') {
            // Escape LIKE wildcards so user input matches literally.
            $term = '%' . addcslashes($filters['search'], '%_\\') . '%';

            $conditions[] = '(
                o.order_number LIKE :search_number
                OR o.customer_name LIKE :search_name
                OR o.customer_email LIKE :search_email
                OR o.customer_phone LIKE :search_phone
            )';
            $params['search_number'] = $term;
            $params['search_name'] = $term;
            $params['search_email'] = $term;
            $params['search_phone'] = $term;
        }

        $where = empty($conditions)
            ? ''
            : 'WHERE ' . implode(' AND ', $conditions);

        return [$where, $params];
    }

    public function countOrders(array $filters): int
    {
        [$where, $params] = $this->buildWhere($filters);

        $statement = $this->connection->prepare(
            "SELECT COUNT(*) FROM kj_orders o {$where}"
        );
        $statement->execute($params);

        return (int) $statement->fetchColumn();
    }

    // Newest orders first. page/perPage are already sanitized.
    public function listOrders(array $filters, int $page, int $perPage): array
    {
        [$where, $params] = $this->buildWhere($filters);

        $offset = ($page - 1) * $perPage;

        $params['limit'] = $perPage;
        $params['offset'] = $offset;

        $statement = $this->connection->prepare("
            SELECT
                o.id,
                o.order_number,
                o.customer_name,
                o.customer_email,
                o.customer_phone,
                o.delivery_city,
                o.delivery_country,
                o.currency,
                o.total_amount,
                o.order_status,
                o.payment_status,
                o.created_at
            FROM kj_orders o
            {$where}
            ORDER BY o.created_at DESC, o.id DESC
            LIMIT :limit OFFSET :offset
        ");

        foreach ($params as $key => $value) {
            $statement->bindValue(
                ":{$key}",
                $value,
                is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR
            );
        }

        $statement->execute();

        return $statement->fetchAll();
    }

    // Single order header by primary key. Returns null when absent.
    public function getOrder(int $id): ?array
    {
        $statement = $this->connection->prepare("
            SELECT
                id,
                order_number,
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
                payment_status,
                created_at
            FROM kj_orders
            WHERE id = :id
            LIMIT 1
        ");
        $statement->execute(['id' => $id]);

        $order = $statement->fetch();

        return $order === false ? null : $order;
    }

    // Order lines from kj_order_items snapshots — no joins to live
    // product/variant tables so deleted products still display.
    public function getOrderItems(int $orderId): array
    {
        $statement = $this->connection->prepare("
            SELECT
                product_name,
                jersey_version,
                jersey_size,
                quantity,
                unit_price,
                customization_fee,
                line_total
            FROM kj_order_items
            WHERE order_id = :order_id
            ORDER BY id ASC
        ");
        $statement->execute(['order_id' => $orderId]);

        return $statement->fetchAll();
    }

    // Payment records for the order. provider_response is
    // intentionally not selected — it is never displayed.
    public function getOrderPayments(int $orderId): array
    {
        $statement = $this->connection->prepare("
            SELECT
                id,
                payment_method,
                payment_status,
                amount,
                currency,
                transaction_reference,
                payment_provider,
                paid_at,
                created_at
            FROM kj_payments
            WHERE order_id = :order_id
            ORDER BY id ASC
        ");
        $statement->execute(['order_id' => $orderId]);

        return $statement->fetchAll();
    }

    // Status history, oldest first. changed_by resolves to the
    // admin's display name only — password hashes are never read.
    public function getOrderHistory(int $orderId): array
    {
        $statement = $this->connection->prepare("
            SELECT
                h.previous_status,
                h.new_status,
                h.notes,
                h.created_at,
                u.full_name AS changed_by_name
            FROM kj_order_status_history h
            LEFT JOIN kj_users u
                ON u.id = h.changed_by
            WHERE h.order_id = :order_id
            ORDER BY h.id ASC
        ");
        $statement->execute(['order_id' => $orderId]);

        return $statement->fetchAll();
    }

    // Valid next statuses for the order-status form.
    public static function allowedTransitions(string $status): array
    {
        return self::TRANSITIONS[$status] ?? [];
    }

    public static function isValidStatus(string $status): bool
    {
        return array_key_exists($status, self::TRANSITIONS);
    }

    // Apply an order-status transition inside one transaction.
    //
    // For 'cancelled', stock is restored per order item (items with
    // variant_id NULL are skipped because the variant no longer
    // exists). The conditional status UPDATE + rowCount() check makes
    // the whole operation idempotent: a concurrent or repeated
    // cancellation affects zero rows and rolls back.
    //
    // $adminId must come from the authenticated session — never from
    // request input.
    public function updateStatus(
        int $orderId,
        string $newStatus,
        int $adminId,
        ?string $note
    ): array {
        try {
            $this->connection->beginTransaction();

            // Lock the order row: concurrent admin actions serialize
            // here until this transaction commits or rolls back.
            $lockStatement = $this->connection->prepare("
                SELECT order_status, payment_status
                FROM kj_orders
                WHERE id = :id
                LIMIT 1
                FOR UPDATE
            ");
            $lockStatement->execute(['id' => $orderId]);
            $current = $lockStatement->fetch();

            if (!$current) {
                $this->connection->rollBack();

                return $this->statusFailure('Order not found.');
            }

            $currentStatus = (string) $current['order_status'];

            if (!in_array(
                $newStatus,
                self::TRANSITIONS[$currentStatus] ?? [],
                true
            )) {
                $this->connection->rollBack();

                return $this->statusFailure(
                    "Cannot change order status from "
                    . ucfirst($currentStatus) . " to "
                    . ucfirst($newStatus) . "."
                );
            }

            // Paid orders cannot be cancelled through the ordinary
            // status path — money must be returned through the refund
            // workflow first. Both checks run inside this transaction
            // while the order row is locked: the order-level flag AND
            // any successful payment record (which covers inconsistent
            // states where the flags disagree).
            if ($newStatus === 'cancelled') {
                if ($current['payment_status'] === 'paid') {
                    $this->connection->rollBack();

                    return $this->statusFailure(
                        'This order has been paid and cannot be '
                        . 'cancelled. Use the refund workflow to '
                        . 'return the payment first.'
                    );
                }

                $paidCheck = $this->connection->prepare("
                    SELECT COUNT(*)
                    FROM kj_payments
                    WHERE order_id = :order_id
                      AND payment_status = 'successful'
                ");
                $paidCheck->execute(['order_id' => $orderId]);

                if ((int) $paidCheck->fetchColumn() > 0) {
                    $this->connection->rollBack();

                    return $this->statusFailure(
                        'This order has a successful payment and cannot '
                        . 'be cancelled. Use the refund workflow to '
                        . 'return the payment first.'
                    );
                }
            }

            // Cancellation resolves every still-open payment: pending
            // and processing rows can never be collected for a
            // cancelled order, so they are failed here. Rows already
            // failed or refunded are left untouched. The rows are
            // locked FOR UPDATE inside this transaction, which also
            // serializes against any concurrent payment action.
            $openPayments = [];

            if ($newStatus === 'cancelled') {
                $paymentLock = $this->connection->prepare("
                    SELECT id, payment_method
                    FROM kj_payments
                    WHERE order_id = :order_id
                      AND payment_status IN ('pending', 'processing')
                    ORDER BY id ASC
                    FOR UPDATE
                ");
                $paymentLock->execute(['order_id' => $orderId]);
                $openPayments = $paymentLock->fetchAll();

                if (!empty($openPayments)) {
                    $failPayments = $this->connection->prepare("
                        UPDATE kj_payments
                        SET payment_status = 'failed'
                        WHERE order_id = :order_id
                          AND payment_status IN ('pending', 'processing')
                    ");
                    $failPayments->execute(['order_id' => $orderId]);
                }

                // Keep the order-level flag consistent with the payment
                // rows just failed: a cancelled order must not keep
                // showing 'pending' (or 'unpaid') payment status.
                // 'paid' and 'refunded' are never overwritten — paid
                // orders were already rejected above, and refunded
                // orders keep their refund state.
                $orderPaymentUpdate = $this->connection->prepare("
                    UPDATE kj_orders
                    SET payment_status = 'failed'
                    WHERE id = :id
                      AND payment_status NOT IN ('paid', 'refunded')
                ");
                $orderPaymentUpdate->execute(['id' => $orderId]);
            }

            // Cancellation restores stock for every item that still
            // has a live variant reference.
            if ($newStatus === 'cancelled') {
                $itemsStatement = $this->connection->prepare("
                    SELECT variant_id, quantity
                    FROM kj_order_items
                    WHERE order_id = :order_id
                      AND variant_id IS NOT NULL
                ");
                $itemsStatement->execute(['order_id' => $orderId]);
                $items = $itemsStatement->fetchAll();

                $restoreStatement = $this->connection->prepare("
                    UPDATE kj_product_variants
                    SET stock_quantity = stock_quantity + :quantity
                    WHERE id = :variant_id
                ");

                foreach ($items as $item) {
                    $restoreStatement->execute([
                        'quantity' => (int) $item['quantity'],
                        'variant_id' => (int) $item['variant_id'],
                    ]);

                    if ($restoreStatement->rowCount() !== 1) {
                        $this->connection->rollBack();

                        return $this->statusFailure(
                            'Stock could not be restored. The order was '
                            . 'not cancelled.'
                        );
                    }

                    // Record the restoration for inventory auditing.
                    $newStockStmt = $this->connection->prepare(
                        "SELECT stock_quantity FROM kj_product_variants WHERE id = :vid"
                    );
                    $newStockStmt->execute([':vid' => $item['variant_id']]);
                    $newQty = (int) $newStockStmt->fetchColumn();
                    $this->connection->prepare("
                        INSERT INTO kj_stock_movements
                            (variant_id, movement_type, quantity_change,
                             previous_quantity, new_quantity, reason,
                             admin_user_id, order_id)
                        VALUES (:vid, 'cancel_restore', :change, :prev, :new,
                                :reason, :aid, :oid)
                    ")->execute([
                        ':vid' => $item['variant_id'],
                        ':change' => (int) $item['quantity'],
                        ':prev' => $newQty - (int) $item['quantity'],
                        ':new' => $newQty,
                        ':reason' => 'Order cancelled',
                        ':aid' => $adminId,
                        ':oid' => $orderId,
                    ]);
                }
            }

            // Conditional update: only succeeds if the status is still
            // the value we locked and validated.
            $updateStatement = $this->connection->prepare("
                UPDATE kj_orders
                SET order_status = :new_status
                WHERE id = :id
                  AND order_status = :current_status
            ");
            $updateStatement->execute([
                'new_status' => $newStatus,
                'id' => $orderId,
                'current_status' => $currentStatus,
            ]);

            if ($updateStatement->rowCount() !== 1) {
                $this->connection->rollBack();

                return $this->statusFailure(
                    'The order status was changed by someone else. '
                    . 'Please refresh and try again.'
                );
            }

            $historyStatement = $this->connection->prepare("
                INSERT INTO kj_order_status_history (
                    order_id,
                    changed_by,
                    previous_status,
                    new_status,
                    notes
                ) VALUES (
                    :order_id,
                    :changed_by,
                    :previous_status,
                    :new_status,
                    :notes
                )
            ");
            $historyStatement->execute([
                'order_id' => $orderId,
                'changed_by' => $adminId,
                'previous_status' => $currentStatus,
                'new_status' => $newStatus,
                'notes' => $note,
            ]);

            // The payment failures caused by this cancellation get
            // their own audit row (same-status convention used for
            // payment events) naming each method and the reason.
            if (!empty($openPayments)) {
                $methods = implode(', ', array_map(
                    static function (array $payment): string {
                        return str_replace('_', ' ', $payment['payment_method']);
                    },
                    $openPayments
                ));

                $paymentHistory = $this->connection->prepare("
                    INSERT INTO kj_order_status_history (
                        order_id,
                        changed_by,
                        previous_status,
                        new_status,
                        notes
                    ) VALUES (
                        :order_id,
                        :changed_by,
                        :previous_status,
                        :new_status,
                        :notes
                    )
                ");
                $paymentHistory->execute([
                    'order_id' => $orderId,
                    'changed_by' => $adminId,
                    'previous_status' => $newStatus,
                    'new_status' => $newStatus,
                    'notes' => 'Payment cancelled due to order '
                        . 'cancellation (' . $methods . '): '
                        . ($note !== null && $note !== ''
                            ? $note
                            : 'No reason recorded'),
                ]);
            }

            $this->connection->commit();

            return [
                'success' => true,
                'message' => 'Order status updated to '
                    . ucfirst($newStatus) . '.',
            ];
        } catch (PDOException $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }

            error_log($error->getMessage());

            return $this->statusFailure(
                'Could not update the order status. Please try again.'
            );
        }
    }

    private function statusFailure(string $message): array
    {
        return ['success' => false, 'message' => $message];
    }

    // Verify a SPECIFIC pending payment belonging to an order.
    //
    // Everything happens in one transaction: the order row is locked
    // FOR UPDATE, then the payment row is locked and its ownership is
    // verified. The order is marked 'paid' only when no other payment
    // remains pending or processing. order_status is never touched.
    //
    // $adminId must come from the authenticated session.
    public function verifyPayment(
        int $orderId,
        int $paymentId,
        ?string $reference,
        ?string $provider,
        int $adminId
    ): array {
        // Normalize admin input consistently: references are trimmed
        // only (internal characters may be meaningful); provider names
        // get trimmed, whitespace-collapsed, and lowercased so the
        // same provider is always stored identically.
        $reference = $reference !== null ? trim($reference) : '';
        $provider = $provider !== null
            ? mb_strtolower((string) preg_replace('/\s+/', ' ', trim($provider)))
            : '';

        try {
            $this->connection->beginTransaction();

            // Lock the order row first — consistent lock ordering.
            $orderStatement = $this->connection->prepare("
                SELECT id, order_status, payment_status, total_amount
                FROM kj_orders
                WHERE id = :id
                LIMIT 1
                FOR UPDATE
            ");
            $orderStatement->execute(['id' => $orderId]);
            $order = $orderStatement->fetch();

            if (!$order) {
                $this->connection->rollBack();

                return $this->statusFailure('Order not found.');
            }

            if (in_array($order['payment_status'], ['paid', 'refunded'], true)) {
                $this->connection->rollBack();

                return $this->statusFailure(
                    'This order is already paid or refunded.'
                );
            }

            // Cancelled orders can never be paid — their open
            // payments were already failed during cancellation.
            // Delivered orders remain verifiable (e.g. COD cash
            // collected at the door).
            if ($order['order_status'] === 'cancelled') {
                $this->connection->rollBack();

                return $this->statusFailure(
                    'This order has been cancelled; payment actions '
                    . 'are no longer available.'
                );
            }

            // Lock the payment row and prove it belongs to this order.
            $paymentStatement = $this->connection->prepare("
                SELECT
                    id,
                    order_id,
                    payment_method,
                    payment_status,
                    amount,
                    transaction_reference,
                    payment_provider
                FROM kj_payments
                WHERE id = :id
                LIMIT 1
                FOR UPDATE
            ");
            $paymentStatement->execute(['id' => $paymentId]);
            $payment = $paymentStatement->fetch();

            if (!$payment || (int) $payment['order_id'] !== $orderId) {
                $this->connection->rollBack();

                return $this->statusFailure('Payment record not found for this order.');
            }

            // Paystack payments settle ONLY through the verified
            // server-side integration (callback/webhook + Paystack
            // verify). Manual verification is never allowed for them —
            // enforced here, not just hidden in the UI.
            if ($payment['payment_method'] === 'paystack'
                || $payment['payment_provider'] === 'paystack') {
                $this->connection->rollBack();

                return $this->statusFailure(
                    'Paystack payments are settled automatically through '
                    . 'the verified integration and cannot be verified '
                    . 'manually.'
                );
            }

            if ($payment['payment_status'] !== 'pending') {
                $this->connection->rollBack();

                return $this->statusFailure(
                    'This payment has already been processed.'
                );
            }

            // Only one payment per order may ever succeed. If another
            // payment is already successful, this one must stay
            // pending — two successful payments would mean the
            // customer paid twice.
            $successCheck = $this->connection->prepare("
                SELECT COUNT(*)
                FROM kj_payments
                WHERE order_id = :order_id
                  AND id != :payment_id
                  AND payment_status = 'successful'
            ");
            $successCheck->execute([
                'order_id' => $orderId,
                'payment_id' => $paymentId,
            ]);

            if ((int) $successCheck->fetchColumn() > 0) {
                $this->connection->rollBack();

                return $this->statusFailure(
                    'Another payment for this order has already been '
                    . 'verified successfully.'
                );
            }

            // The payment must cover the full order total — partial
            // payments are not supported. Money::compare converts
            // both DECIMAL(12,2) values to integer cents for an
            // exact comparison, avoiding floating-point equality
            // issues. On mismatch the payment stays pending and
            // nothing else is touched.
            if (Money::compare(
                (string) $payment['amount'],
                (string) $order['total_amount']
            ) !== 0) {
                $this->connection->rollBack();

                return $this->statusFailure(
                    'Payment amount does not match the order total.'
                );
            }

            // The effective provider/reference pair that will be
            // stored: admin input wins, otherwise keep existing values.
            $newProvider = $provider !== ''
                ? $provider
                : $payment['payment_provider'];
            $newReference = $reference !== ''
                ? $reference
                : $payment['transaction_reference'];

            // Friendly pre-check for a duplicate provider/reference
            // pair. The unique index uq_kj_payments_provider_ref is
            // the race-safe backstop; this SELECT gives a clear
            // message in the common case. Comparison uses the column
            // collation (utf8mb4_unicode_ci = case-insensitive).
            // Only non-empty pairs can conflict — NULLs are exempt.
            if ($newProvider !== null && $newProvider !== ''
                && $newReference !== null && $newReference !== '') {
                $duplicateCheck = $this->connection->prepare("
                    SELECT id
                    FROM kj_payments
                    WHERE id != :id
                      AND payment_provider = :provider
                      AND transaction_reference = :reference
                    LIMIT 1
                ");
                $duplicateCheck->execute([
                    'id' => $paymentId,
                    'provider' => $newProvider,
                    'reference' => $newReference,
                ]);

                if ($duplicateCheck->fetch() !== false) {
                    $this->connection->rollBack();

                    return $this->statusFailure(
                        'This transaction reference has already been '
                        . 'used with this payment provider.'
                    );
                }
            }

            // Mark the payment successful. Reference/provider are only
            // overwritten when the admin supplied new values.
            $updateStatement = $this->connection->prepare("
                UPDATE kj_payments
                SET
                    payment_status = 'successful',
                    paid_at = NOW(),
                    transaction_reference = :transaction_reference,
                    payment_provider = :payment_provider
                WHERE id = :id
                  AND payment_status = 'pending'
            ");
            $updateStatement->execute([
                'transaction_reference' => $newReference,
                'payment_provider' => $newProvider,
                'id' => $paymentId,
            ]);

            if ($updateStatement->rowCount() !== 1) {
                $this->connection->rollBack();

                return $this->statusFailure(
                    'This payment has already been processed.'
                );
            }

            // A verified payment means the order is paid immediately —
            // other pending/processing payment rows do not delay it.
            // 'paid' and 'refunded' were already rejected above.
            $orderUpdate = $this->connection->prepare("
                UPDATE kj_orders
                SET payment_status = 'paid'
                WHERE id = :id
                  AND payment_status NOT IN ('paid', 'refunded')
            ");
            $orderUpdate->execute(['id' => $orderId]);

            // Audit record: order fulfilment status is unchanged, so
            // previous and new status are both the current status.
            $details = 'Payment verified ('
                . str_replace('_', ' ', $payment['payment_method']) . ')';
            if ($reference !== '') {
                $details .= ', reference: ' . $reference;
            }
            if ($provider !== '') {
                $details .= ', provider: ' . $provider;
            }

            $historyStatement = $this->connection->prepare("
                INSERT INTO kj_order_status_history (
                    order_id,
                    changed_by,
                    previous_status,
                    new_status,
                    notes
                ) VALUES (
                    :order_id,
                    :changed_by,
                    :previous_status,
                    :new_status,
                    :notes
                )
            ");
            $historyStatement->execute([
                'order_id' => $orderId,
                'changed_by' => $adminId,
                'previous_status' => $order['order_status'],
                'new_status' => $order['order_status'],
                'notes' => $details,
            ]);

            $this->connection->commit();

            return [
                'success' => true,
                'message' => 'Payment verified successfully.',
            ];
        } catch (PDOException $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }

            error_log($error->getMessage());

            // A concurrent verification on a DIFFERENT order can slip
            // past the pre-check (different row locks); the unique
            // index then rejects the write. Map only that specific
            // duplicate-key error to the friendly message.
            if (($error->errorInfo[1] ?? null) === 1062
                && str_contains(
                    $error->getMessage(),
                    'uq_kj_payments_provider_ref'
                )) {
                return $this->statusFailure(
                    'This transaction reference has already been '
                    . 'used with this payment provider.'
                );
            }

            return $this->statusFailure(
                'Could not verify the payment. Please try again.'
            );
        }
    }

    // Mark a SPECIFIC pending payment as failed. Requires a reason.
    // The order's payment_status becomes 'failed' only when no other
    // payment is pending, processing, or successful and the order is
    // not already paid/refunded. Never touches order_status or stock.
    public function failPayment(
        int $orderId,
        int $paymentId,
        string $reason,
        int $adminId
    ): array {
        $reason = trim($reason);

        if ($reason === '') {
            return $this->statusFailure('A reason is required.');
        }

        try {
            $this->connection->beginTransaction();

            $orderStatement = $this->connection->prepare("
                SELECT id, order_status, payment_status
                FROM kj_orders
                WHERE id = :id
                LIMIT 1
                FOR UPDATE
            ");
            $orderStatement->execute(['id' => $orderId]);
            $order = $orderStatement->fetch();

            if (!$order) {
                $this->connection->rollBack();

                return $this->statusFailure('Order not found.');
            }

            // Cancelled orders already had their open payments
            // failed during cancellation — nothing left to fail.
            if ($order['order_status'] === 'cancelled') {
                $this->connection->rollBack();

                return $this->statusFailure(
                    'This order has been cancelled; payment actions '
                    . 'are no longer available.'
                );
            }

            $paymentStatement = $this->connection->prepare("
                SELECT
                    id,
                    order_id,
                    payment_method,
                    payment_provider,
                    payment_status
                FROM kj_payments
                WHERE id = :id
                LIMIT 1
                FOR UPDATE
            ");
            $paymentStatement->execute(['id' => $paymentId]);
            $payment = $paymentStatement->fetch();

            if (!$payment || (int) $payment['order_id'] !== $orderId) {
                $this->connection->rollBack();

                return $this->statusFailure('Payment record not found for this order.');
            }

            // Paystack payments are managed exclusively by the
            // verified integration — manual fail is not allowed either.
            if ($payment['payment_method'] === 'paystack'
                || $payment['payment_provider'] === 'paystack') {
                $this->connection->rollBack();

                return $this->statusFailure(
                    'Paystack payments are managed automatically through '
                    . 'the verified integration.'
                );
            }

            if ($payment['payment_status'] !== 'pending') {
                $this->connection->rollBack();

                return $this->statusFailure(
                    'This payment has already been processed.'
                );
            }

            $updateStatement = $this->connection->prepare("
                UPDATE kj_payments
                SET payment_status = 'failed'
                WHERE id = :id
                  AND payment_status = 'pending'
            ");
            $updateStatement->execute(['id' => $paymentId]);

            if ($updateStatement->rowCount() !== 1) {
                $this->connection->rollBack();

                return $this->statusFailure(
                    'This payment has already been processed.'
                );
            }

            // Order payment status becomes 'failed' only when nothing
            // else could still result in a successful payment, and the
            // order is not already paid or refunded.
            $blockingStatement = $this->connection->prepare("
                SELECT COUNT(*)
                FROM kj_payments
                WHERE order_id = :order_id
                  AND id != :payment_id
                  AND payment_status IN ('pending', 'processing', 'successful')
            ");
            $blockingStatement->execute([
                'order_id' => $orderId,
                'payment_id' => $paymentId,
            ]);

            if ((int) $blockingStatement->fetchColumn() === 0) {
                $orderUpdate = $this->connection->prepare("
                    UPDATE kj_orders
                    SET payment_status = 'failed'
                    WHERE id = :id
                      AND payment_status NOT IN ('paid', 'refunded', 'failed')
                ");
                $orderUpdate->execute(['id' => $orderId]);
            }

            $historyStatement = $this->connection->prepare("
                INSERT INTO kj_order_status_history (
                    order_id,
                    changed_by,
                    previous_status,
                    new_status,
                    notes
                ) VALUES (
                    :order_id,
                    :changed_by,
                    :previous_status,
                    :new_status,
                    :notes
                )
            ");
            $historyStatement->execute([
                'order_id' => $orderId,
                'changed_by' => $adminId,
                'previous_status' => $order['order_status'],
                'new_status' => $order['order_status'],
                'notes' => 'Payment marked failed ('
                    . str_replace('_', ' ', $payment['payment_method'])
                    . '): ' . $reason,
            ]);

            $this->connection->commit();

            return [
                'success' => true,
                'message' => 'Payment marked as failed.',
            ];
        } catch (PDOException $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }

            error_log($error->getMessage());

            return $this->statusFailure(
                'Could not update the payment. Please try again.'
            );
        }
    }
}
