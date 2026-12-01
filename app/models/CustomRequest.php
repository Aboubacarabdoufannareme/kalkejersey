<?php

// Custom jersey requests (kj_custom_requests). Guest and customer
// submissions share one table; user_id is NULL for guests and is
// only ever set from the validated customer session — never from
// request input. Submitted contact/details are stored as snapshots
// so later profile changes cannot alter a request.
class CustomRequest
{
    public const JERSEY_TYPES = [
        'home' => 'Home',
        'away' => 'Away',
        'third' => 'Third',
        'other' => 'Other',
    ];

    // Matches the size convention used by kj_product_variants.
    public const SIZES = ['S', 'M', 'L', 'XL', 'XXL'];

    public const STATUSES = [
        'new' => 'New',
        'reviewing' => 'Reviewing',
        'contacted' => 'Contacted',
        'quoted' => 'Quoted',
        'completed' => 'Completed',
        'rejected' => 'Rejected',
    ];

    private const MAX_QUANTITY = 20;
    private const MAX_PER_PAGE = 100;

    private PDO $connection;

    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
    }

    // Validate raw customer input. Returns [cleanData, errors].
    public static function validate(array $input): array
    {
        $errors = [];
        $data = [];

        $data['jersey_type'] = (string) ($input['jersey_type'] ?? '');
        if (!isset(self::JERSEY_TYPES[$data['jersey_type']])) {
            $errors['jersey_type'] = 'Please choose a jersey type.';
            $data['jersey_type'] = '';
        }

        $data['team_name'] = trim((string) ($input['team_name'] ?? ''));
        if ($data['team_name'] === '' || mb_strlen($data['team_name']) > 150) {
            $errors['team_name'] = 'Team or club name is required (max 150 characters).';
        }

        $data['player_name'] = trim((string) ($input['player_name'] ?? ''));
        if (mb_strlen($data['player_name']) > 150) {
            $errors['player_name'] = 'Player name is too long (max 150 characters).';
        }

        $data['jersey_number'] = trim((string) ($input['jersey_number'] ?? ''));
        if ($data['jersey_number'] !== ''
            && (!preg_match('/^\d{1,3}$/', $data['jersey_number'])
                || (int) $data['jersey_number'] > 99)) {
            $errors['jersey_number'] = 'Jersey number must be a whole number between 0 and 99.';
        }

        $data['size'] = strtoupper(trim((string) ($input['size'] ?? '')));
        if (!in_array($data['size'], self::SIZES, true)) {
            $errors['size'] = 'Please choose a size.';
            $data['size'] = '';
        }

        $quantity = filter_var($input['quantity'] ?? '', FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => self::MAX_QUANTITY],
        ]);
        if ($quantity === false) {
            $errors['quantity'] = 'Quantity must be between 1 and ' . self::MAX_QUANTITY . '.';
            $quantity = 1;
        }
        $data['quantity'] = $quantity;

        $data['full_name'] = trim((string) ($input['full_name'] ?? ''));
        if ($data['full_name'] === '' || mb_strlen($data['full_name']) > 150) {
            $errors['full_name'] = 'Full name is required (max 150 characters).';
        }

        $data['email'] = trim((string) ($input['email'] ?? ''));
        if ($data['email'] === ''
            || mb_strlen($data['email']) > 150
            || !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'A valid email address is required.';
        }

        $data['phone'] = trim((string) ($input['phone'] ?? ''));
        if ($data['phone'] === '' || mb_strlen($data['phone']) > 30) {
            $errors['phone'] = 'Phone number is required (max 30 characters).';
        }

        $data['instructions'] = trim((string) ($input['instructions'] ?? ''));
        if (mb_strlen($data['instructions']) > 2000) {
            $errors['instructions'] = 'Additional instructions are too long (max 2000 characters).';
        }

        return [$data, $errors];
    }

    // Persist a validated request. $customerId must come from the
    // customer session (or null for guests) — never from input.
    public function createRequest(?int $customerId, array $data): array
    {
        $requestNumber = $this->generateRequestNumber();

        try {
            $statement = $this->connection->prepare("
                INSERT INTO kj_custom_requests (
                    request_number,
                    user_id,
                    customer_name,
                    customer_email,
                    customer_phone,
                    jersey_type,
                    team_name,
                    player_name,
                    jersey_number,
                    size,
                    quantity,
                    instructions
                ) VALUES (
                    :request_number,
                    :user_id,
                    :customer_name,
                    :customer_email,
                    :customer_phone,
                    :jersey_type,
                    :team_name,
                    :player_name,
                    :jersey_number,
                    :size,
                    :quantity,
                    :instructions
                )
            ");
            $statement->execute([
                'request_number' => $requestNumber,
                'user_id' => $customerId,
                'customer_name' => $data['full_name'],
                'customer_email' => $data['email'],
                'customer_phone' => $data['phone'],
                'jersey_type' => $data['jersey_type'],
                'team_name' => $data['team_name'],
                'player_name' => $data['player_name'] !== '' ? $data['player_name'] : null,
                'jersey_number' => $data['jersey_number'] !== '' ? $data['jersey_number'] : null,
                'size' => $data['size'],
                'quantity' => $data['quantity'],
                'instructions' => $data['instructions'] !== '' ? $data['instructions'] : null,
            ]);

            // Notify admins of the new custom request (in-app inbox).
            try {
                require_once __DIR__ . '/Notification.php';
                (new Notification($this->connection))->notifyAdmins(
                    'New custom request ' . $requestNumber,
                    $data['full_name'] . ' requested a custom jersey ('
                        . $data['jersey_type'] . ') — ' . $requestNumber . '.',
                    null
                );
            } catch (Throwable $e) {
                error_log('Custom request notification failed: ' . $e->getMessage());
            }

            return [
                'success' => true,
                'request_number' => $requestNumber,
                'message' => 'Your custom jersey request has been received.',
            ];
        } catch (PDOException $error) {
            error_log($error->getMessage());

            return [
                'success' => false,
                'request_number' => null,
                'message' => 'Could not submit your request. Please try again.',
            ];
        }
    }

    // Non-sequential, unique request reference.
    private function generateRequestNumber(): string
    {
        do {
            $candidate = 'KJR-' . date('Ymd') . '-'
                . strtoupper(bin2hex(random_bytes(4)));

            $check = $this->connection->prepare("
                SELECT id FROM kj_custom_requests
                WHERE request_number = :request_number LIMIT 1
            ");
            $check->execute(['request_number' => $candidate]);
        } while ($check->fetch());

        return $candidate;
    }

    // ---------- Admin queries ----------

    public static function sanitizeAdminFilters(array $get): array
    {
        $filters = [
            'search' => '',
            'status' => '',
        ];

        $search = trim((string) ($get['search'] ?? ''));
        if (mb_strlen($search) <= 100) {
            $filters['search'] = $search;
        }

        $status = trim((string) ($get['status'] ?? ''));
        if (isset(self::STATUSES[$status])) {
            $filters['status'] = $status;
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

    private function buildAdminWhere(array $filters): array
    {
        $where = ['1 = 1'];
        $params = [];

        if ($filters['status'] !== '') {
            $where[] = 'r.status = :status';
            $params['status'] = $filters['status'];
        }

        if ($filters['search'] !== '') {
            // Escape LIKE wildcards so the term is matched literally.
            $term = addcslashes($filters['search'], '%_\\');
            $where[] = "(
                r.request_number LIKE :search
                OR r.customer_name LIKE :search
                OR r.customer_email LIKE :search
                OR r.team_name LIKE :search
            )";
            $params['search'] = '%' . $term . '%';
        }

        return [$where, $params];
    }

    public function countRequests(array $filters): int
    {
        [$where, $params] = $this->buildAdminWhere($filters);

        $statement = $this->connection->prepare("
            SELECT COUNT(*)
            FROM kj_custom_requests r
            WHERE " . implode(' AND ', $where) . "
        ");
        $statement->execute($params);

        return (int) $statement->fetchColumn();
    }

    public function listRequests(array $filters, int $page, int $perPage): array
    {
        [$where, $params] = $this->buildAdminWhere($filters);

        $offset = ($page - 1) * $perPage;

        $statement = $this->connection->prepare("
            SELECT
                r.id,
                r.request_number,
                r.customer_name,
                r.customer_email,
                r.customer_phone,
                r.jersey_type,
                r.team_name,
                r.player_name,
                r.jersey_number,
                r.size,
                r.quantity,
                r.instructions,
                r.status,
                r.admin_notes,
                r.created_at,
                r.updated_at
            FROM kj_custom_requests r
            WHERE " . implode(' AND ', $where) . "
            ORDER BY r.id DESC
            LIMIT :limit OFFSET :offset
        ");

        foreach ($params as $key => $value) {
            $statement->bindValue($key, $value);
        }
        $statement->bindValue('limit', $perPage, PDO::PARAM_INT);
        $statement->bindValue('offset', $offset, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    public function getRequest(int $id): ?array
    {
        $statement = $this->connection->prepare("
            SELECT *
            FROM kj_custom_requests
            WHERE id = :id
            LIMIT 1
        ");
        $statement->execute(['id' => $id]);
        $request = $statement->fetch();

        return $request === false ? null : $request;
    }

    public function countByStatus(string $status): int
    {
        $statement = $this->connection->prepare("
            SELECT COUNT(*)
            FROM kj_custom_requests
            WHERE status = :status
        ");
        $statement->execute(['status' => $status]);

        return (int) $statement->fetchColumn();
    }

    // Update status and/or internal admin notes. Status must be one
    // of the whitelisted values; notes are plain text (never shown
    // to customers).
    public function updateRequest(int $id, ?string $status, ?string $adminNotes): array
    {
        $sets = [];
        $params = ['id' => $id];

        if ($status !== null) {
            if (!isset(self::STATUSES[$status])) {
                return ['success' => false, 'message' => 'Invalid status.'];
            }
            // 'completed' is set only by convertToOrder() after an
            // accepted quotation becomes an order — never by hand.
            if ($status === 'completed') {
                $stmt = $this->connection->prepare("
                    SELECT converted_order_id FROM kj_custom_requests WHERE id = :id
                ");
                $stmt->execute(['id' => $id]);
                $converted = $stmt->fetchColumn();
                if ($converted === false || $converted === null) {
                    return ['success' => false, 'message' =>
                        'Requests are marked Completed automatically when an '
                        . 'accepted quotation is converted to an order.'];
                }
            }
            $sets[] = 'status = :status';
            $params['status'] = $status;
        }

        if ($adminNotes !== null) {
            $sets[] = 'admin_notes = :admin_notes';
            $params['admin_notes'] = $adminNotes !== '' ? $adminNotes : null;
        }

        if (empty($sets)) {
            return ['success' => false, 'message' => 'Nothing to update.'];
        }

        try {
            $statement = $this->connection->prepare("
                UPDATE kj_custom_requests
                SET " . implode(', ', $sets) . "
                WHERE id = :id
            ");
            $statement->execute($params);

            if ($statement->rowCount() === 0) {
                return ['success' => false, 'message' => 'Request not found or unchanged.'];
            }

            return ['success' => true, 'message' => 'Request updated.'];
        } catch (PDOException $error) {
            error_log($error->getMessage());

            return ['success' => false, 'message' => 'Could not update the request. Please try again.'];
        }
    }

    // ---------- quotations ----------

    public function getQuotes(int $requestId): array
    {
        $stmt = $this->connection->prepare("
            SELECT q.*, u.full_name AS quoted_by_name
            FROM kj_custom_request_quotes q
            LEFT JOIN kj_users u ON u.id = q.quoted_by
            WHERE q.request_id = :rid
            ORDER BY q.id DESC
        ");
        $stmt->execute([':rid' => $requestId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // Send (or re-send) a quotation. Supersedes any previously sent
    // quote and updates the request's quotation fields atomically.
    // Returns [success, message, quoteId].
    public function sendQuote(int $requestId, float $price, string $description, int $adminId): array
    {
        $request = $this->getRequest($requestId);
        if ($request === null) {
            return [false, 'Request not found.', null];
        }
        if (in_array($request['status'], ['completed', 'rejected'], true)) {
            return [false, 'Cannot quote a completed or rejected request.', null];
        }
        if ($request['converted_order_id'] !== null) {
            return [false, 'This request was already converted to an order.', null];
        }

        $this->connection->beginTransaction();
        try {
            // Supersede earlier unanswered quotes and invalidate any
            // guest response tokens issued for them.
            $this->connection->prepare("
                UPDATE kj_custom_request_quotes SET status = 'superseded'
                WHERE request_id = :rid AND status = 'sent'
            ")->execute([':rid' => $requestId]);
            $this->connection->prepare("
                DELETE t FROM kj_quote_guest_tokens t
                JOIN kj_custom_request_quotes q ON q.id = t.quote_id
                WHERE q.request_id = :rid AND q.status = 'superseded'
            ")->execute([':rid' => $requestId]);

            $stmt = $this->connection->prepare("
                INSERT INTO kj_custom_request_quotes
                    (request_id, quoted_price, description, status, quoted_by)
                VALUES (:rid, :price, :desc, 'sent', :aid)
            ");
            $stmt->execute([
                ':rid' => $requestId,
                ':price' => $price,
                ':desc' => $description !== '' ? $description : null,
                ':aid' => $adminId,
            ]);
            $quoteId = (int) $this->connection->lastInsertId();

            $this->connection->prepare("
                UPDATE kj_custom_requests
                SET quoted_price = :price, quoted_description = :desc,
                    quoted_by = :aid, quoted_at = NOW(), status = 'quoted'
                WHERE id = :rid
            ")->execute([
                ':price' => $price,
                ':desc' => $description !== '' ? $description : null,
                ':aid' => $adminId,
                ':rid' => $requestId,
            ]);

            $this->connection->commit();
            return [true, 'Quotation sent.', $quoteId];
        } catch (Throwable $e) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            error_log('Quote failed: ' . $e->getMessage());
            return [false, 'Could not save the quotation.', null];
        }
    }

    // Customer accepts or rejects the current sent quote.
    // Ownership is enforced: the request must belong to the customer.
    // Returns [success, message].
    public function respondToQuote(int $requestId, string $response, int $customerId): array
    {
        if (!in_array($response, ['accepted', 'rejected'], true)) {
            return [false, 'Invalid response.'];
        }

        $this->connection->beginTransaction();
        try {
            $stmt = $this->connection->prepare("
                SELECT id, user_id, status, converted_order_id
                FROM kj_custom_requests
                WHERE id = :rid FOR UPDATE
            ");
            $stmt->execute([':rid' => $requestId]);
            $request = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($request === false
                || (int) $request['user_id'] !== $customerId) {
                $this->connection->rollBack();
                return [false, 'Request not found.'];
            }
            if ($request['converted_order_id'] !== null) {
                $this->connection->rollBack();
                return [false, 'This request was already converted to an order.'];
            }

            // Latest sent quote must exist.
            $q = $this->connection->prepare("
                SELECT id FROM kj_custom_request_quotes
                WHERE request_id = :rid AND status = 'sent'
                ORDER BY id DESC LIMIT 1
            ");
            $q->execute([':rid' => $requestId]);
            $quoteId = $q->fetchColumn();
            if ($quoteId === false) {
                $this->connection->rollBack();
                return [false, 'No pending quotation to respond to.'];
            }

            $this->connection->prepare("
                UPDATE kj_custom_request_quotes
                SET status = :st, responded_at = NOW()
                WHERE id = :qid
            ")->execute([':st' => $response, ':qid' => $quoteId]);

            $newStatus = $response === 'accepted' ? 'quoted' : 'contacted';
            $this->connection->prepare("
                UPDATE kj_custom_requests SET status = :st WHERE id = :rid
            ")->execute([':st' => $newStatus, ':rid' => $requestId]);

            $this->connection->commit();
            return [true, $response === 'accepted'
                ? 'Quotation accepted. We will contact you to arrange payment and delivery.'
                : 'Quotation declined. We will be in touch to discuss alternatives.'];
        } catch (Throwable $e) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            error_log('Quote response failed: ' . $e->getMessage());
            return [false, 'Could not record your response. Please try again.'];
        }
    }

    // Latest 'sent' quote per request for a customer (account page).
    public function getPendingQuotesForCustomer(int $userId): array
    {
        $stmt = $this->connection->prepare("
            SELECT q.id AS quote_id, q.request_id, q.quoted_price,
                   q.description, q.created_at AS quoted_at
            FROM kj_custom_request_quotes q
            JOIN kj_custom_requests r ON r.id = q.request_id
            WHERE r.user_id = :uid AND q.status = 'sent'
              AND r.converted_order_id IS NULL
            ORDER BY q.id DESC
        ");
        $stmt->execute([':uid' => $userId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            // Keep only the newest sent quote per request.
            if (!isset($out[$row['request_id']])) {
                $out[$row['request_id']] = $row;
            }
        }
        return $out;
    }

    // Requests belonging to a logged-in customer (account page).
    public function getCustomerRequests(int $userId): array
    {
        $stmt = $this->connection->prepare("
            SELECT id, request_number, jersey_type, team_name, player_name,
                   jersey_number, size, quantity, status, quoted_price,
                   quoted_description, created_at, converted_order_id
            FROM kj_custom_requests
            WHERE user_id = :uid
            ORDER BY created_at DESC, id DESC
        ");
        $stmt->execute([':uid' => $userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // Convert an accepted quotation into an order, transactionally.
    // Delivery details are supplied by the admin (custom orders are
    // made-to-order and have no checkout address on file).
    // Returns [success, message, orderId].
    public function convertToOrder(
        int $requestId,
        array $delivery,
        int $adminId
    ): array {
        $this->connection->beginTransaction();
        try {
            $stmt = $this->connection->prepare("
                SELECT * FROM kj_custom_requests
                WHERE id = :rid FOR UPDATE
            ");
            $stmt->execute([':rid' => $requestId]);
            $request = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($request === false) {
                $this->connection->rollBack();
                return [false, 'Request not found.', null];
            }
            if ($request['converted_order_id'] !== null) {
                $this->connection->rollBack();
                return [false, 'This request was already converted to an order.', null];
            }

            // Require an accepted quote.
            $q = $this->connection->prepare("
                SELECT id, quoted_price FROM kj_custom_request_quotes
                WHERE request_id = :rid AND status = 'accepted'
                ORDER BY id DESC LIMIT 1
            ");
            $q->execute([':rid' => $requestId]);
            $quote = $q->fetch(PDO::FETCH_ASSOC);
            if ($quote === false) {
                $this->connection->rollBack();
                return [false, 'The customer has not accepted a quotation yet.', null];
            }

            $price = (float) $quote['quoted_price'];
            $qty = max(1, (int) $request['quantity']);
            $subtotal = round($price * $qty, 2);
            $shipping = round((float) ($delivery['shipping_fee'] ?? 0), 2);
            if ($shipping < 0) {
                $shipping = 0;
            }
            $total = round($subtotal + $shipping, 2);

            // Order number: KJ-YYYYMMDD-XXXX pattern consistent with
            // storefront orders (random suffix, uniqueness retried).
            $orderNumber = $this->generateOrderNumber();

            $orderStmt = $this->connection->prepare("
                INSERT INTO kj_orders (
                    order_number, user_id, address_id,
                    customer_name, customer_email, customer_phone,
                    delivery_country, delivery_region, delivery_city,
                    delivery_address, delivery_notes,
                    currency, subtotal, shipping_fee, customization_fee,
                    total_amount, order_status, payment_status
                ) VALUES (
                    :num, :uid, NULL,
                    :cname, :cemail, :cphone,
                    :country, :region, :city,
                    :address, :notes,
                    'GHS', :subtotal, :shipping, 0.00,
                    :total, 'pending', 'unpaid'
                )
            ");
            $orderStmt->execute([
                ':num' => $orderNumber,
                ':uid' => $request['user_id'] !== null ? (int) $request['user_id'] : null,
                ':cname' => $request['customer_name'],
                ':cemail' => $request['customer_email'],
                ':cphone' => $delivery['customer_phone'] ?? $request['customer_phone'],
                ':country' => $delivery['country'],
                ':region' => $delivery['region'] ?? null,
                ':city' => $delivery['city'],
                ':address' => $delivery['address'],
                ':notes' => $delivery['notes'] ?? null,
                ':subtotal' => $subtotal,
                ':shipping' => $shipping,
                ':total' => $total,
            ]);
            $orderId = (int) $this->connection->lastInsertId();

            $descParts = array_filter([
                'Custom ' . $request['jersey_type'] . ' jersey',
                $request['team_name'] !== '' ? $request['team_name'] : null,
                $request['player_name'] ? 'Player: ' . $request['player_name'] : null,
                $request['jersey_number'] ? '#' . $request['jersey_number'] : null,
                'Size ' . $request['size'],
            ]);
            $itemName = implode(' — ', $descParts);
            if ($request['instructions']) {
                $itemName .= ' (' . mb_substr($request['instructions'], 0, 150) . ')';
            }

            $this->connection->prepare("
                INSERT INTO kj_order_items
                    (order_id, variant_id, product_name, jersey_version,
                     jersey_size, quantity, unit_price, customization_fee,
                     line_total)
                VALUES (:oid, NULL, :pname, 'custom', :size, :qty, :price, 0.00, :line)
            ")->execute([
                ':oid' => $orderId,
                ':pname' => mb_substr($itemName, 0, 200),
                ':size' => $request['size'],
                ':qty' => $qty,
                ':price' => $price,
                ':line' => $subtotal,
            ]);

            $this->connection->prepare("
                INSERT INTO kj_order_status_history
                    (order_id, previous_status, new_status, changed_by, notes)
                VALUES (:oid, NULL, 'pending', :aid, 'Created from custom request')
            ")->execute([':oid' => $orderId, ':aid' => $adminId]);

            // Pending payment so the order can flow through the normal
            // manual verification and refund workflows. Method 'other':
            // custom orders have no checkout payment selection — the
            // admin collects payment offline and records the provider
            // and reference at verification time. No provider reference
            // is stored here.
            $this->connection->prepare("
                INSERT INTO kj_payments (
                    order_id, payment_method, payment_provider,
                    transaction_reference, amount, currency,
                    payment_status, paid_at
                ) VALUES (
                    :oid, 'other', NULL, NULL, :amount, 'GHS', 'pending', NULL
                )
            ")->execute([':oid' => $orderId, ':amount' => $total]);

            $this->connection->prepare("
                UPDATE kj_custom_requests
                SET converted_order_id = :oid, status = 'completed'
                WHERE id = :rid
            ")->execute([':oid' => $orderId, ':rid' => $requestId]);

            $this->connection->commit();
            return [true, 'Order ' . $orderNumber . ' created.', $orderId];
        } catch (Throwable $e) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            error_log('Quote conversion failed: ' . $e->getMessage());
            return [false, 'Could not create the order.', null];
        }
    }

    private function generateOrderNumber(): string
    {
        for ($i = 0; $i < 10; $i++) {
            $num = 'KJ-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $stmt = $this->connection->prepare(
                "SELECT COUNT(*) FROM kj_orders WHERE order_number = :n"
            );
            $stmt->execute([':n' => $num]);
            if ((int) $stmt->fetchColumn() === 0) {
                return $num;
            }
        }
        return 'KJ-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
    }

    // ---------- guest quotation response tokens ----------
    // Guest requests (user_id IS NULL) cannot use the authenticated
    // account workflow. Each sent quotation can be answered through a
    // single-use, expiring token. Only the SHA-256 hash is stored; the
    // raw token exists only in the URL shown to the admin (no email
    // transport exists in this project, so the link is shared manually).

    public const GUEST_TOKEN_TTL_HOURS = 168; // 7 days

    // Issue a guest response token for the request's latest 'sent'
    // quote. Any previously issued tokens for the request are revoked.
    // Returns the raw token (shown once to the admin) or null on failure.
    public function issueGuestResponseToken(int $requestId): ?string
    {
        $request = $this->getRequest($requestId);
        if ($request === null || $request['user_id'] !== null) {
            return null; // authenticated customers use the account flow
        }
        if ($request['converted_order_id'] !== null
            || in_array($request['status'], ['completed', 'rejected'], true)) {
            return null;
        }

        // Latest sent quote must exist.
        $stmt = $this->connection->prepare("
            SELECT id FROM kj_custom_request_quotes
            WHERE request_id = :rid AND status = 'sent'
            ORDER BY id DESC LIMIT 1
        ");
        $stmt->execute([':rid' => $requestId]);
        $quoteId = $stmt->fetchColumn();
        if ($quoteId === false) {
            return null;
        }
        $quoteId = (int) $quoteId;

        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);

        $this->connection->beginTransaction();
        try {
            // Revoke all outstanding tokens for this request — only the
            // newest quotation is answerable.
            $this->connection->prepare("
                DELETE t FROM kj_quote_guest_tokens t
                JOIN kj_custom_request_quotes q ON q.id = t.quote_id
                WHERE q.request_id = :rid
            ")->execute([':rid' => $requestId]);

            $this->connection->prepare("
                INSERT INTO kj_quote_guest_tokens
                    (quote_id, request_id, token_hash, expires_at)
                VALUES (:qid, :rid, :hash, DATE_ADD(NOW(), INTERVAL :ttl HOUR))
            ")->execute([
                ':qid' => $quoteId,
                ':rid' => $requestId,
                ':hash' => $hash,
                ':ttl' => self::GUEST_TOKEN_TTL_HOURS,
            ]);

            $this->connection->commit();
            return $token;
        } catch (Throwable $e) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            error_log('Guest token issue failed: ' . $e->getMessage());
            return null;
        }
    }

    // Look up the state of a guest token without mutating anything.
    // Returns ['state' => 'pending'|'answered'|'expired'|'invalid',
    //          'request' => ?array, 'quote' => ?array, 'response' => ?string]
    public function getGuestQuoteState(string $token): array
    {
        $empty = ['state' => 'invalid', 'request' => null, 'quote' => null, 'response' => null];
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return $empty;
        }
        $hash = hash('sha256', $token);

        $stmt = $this->connection->prepare("
            SELECT t.id AS token_id, t.used_at,
                   (t.expires_at > NOW()) AS not_expired,
                   q.id AS quote_id, q.quoted_price, q.description AS quote_description,
                   q.status AS quote_status, q.responded_at,
                   r.id AS request_id, r.request_number, r.customer_name,
                   r.customer_email, r.customer_phone, r.jersey_type,
                   r.team_name, r.player_name, r.jersey_number, r.size,
                   r.quantity, r.instructions, r.status AS request_status,
                   r.converted_order_id
            FROM kj_quote_guest_tokens t
            JOIN kj_custom_request_quotes q ON q.id = t.quote_id
            JOIN kj_custom_requests r ON r.id = q.request_id
            WHERE t.token_hash = :hash
            LIMIT 1
        ");
        $stmt->execute([':hash' => $hash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return $empty;
        }

        $request = [
            'id' => (int) $row['request_id'],
            'request_number' => $row['request_number'],
            'customer_name' => $row['customer_name'],
            'customer_email' => $row['customer_email'],
            'customer_phone' => $row['customer_phone'],
            'jersey_type' => $row['jersey_type'],
            'team_name' => $row['team_name'],
            'player_name' => $row['player_name'],
            'jersey_number' => $row['jersey_number'],
            'size' => $row['size'],
            'quantity' => (int) $row['quantity'],
            'instructions' => $row['instructions'],
            'status' => $row['request_status'],
            'converted_order_id' => $row['converted_order_id'],
        ];
        $quote = [
            'id' => (int) $row['quote_id'],
            'quoted_price' => $row['quoted_price'],
            'description' => $row['quote_description'],
            'status' => $row['quote_status'],
        ];

        // Token consumed -> show what was answered.
        if ($row['used_at'] !== null) {
            return ['state' => 'answered', 'request' => $request,
                    'quote' => $quote, 'response' => $quote['status']];
        }
        // Expired tokens and non-'sent' quotes (superseded/answered via
        // another channel) are both unusable. Expiry is evaluated by the
        // database clock (NOW()) so PHP/DB timezone differences cannot
        // skew the result.
        if (!(bool) $row['not_expired']
            || $quote['status'] !== 'sent'
            || $request['converted_order_id'] !== null
            || in_array($request['status'], ['completed', 'rejected'], true)) {
            return ['state' => 'expired', 'request' => $request,
                    'quote' => $quote, 'response' => null];
        }
        return ['state' => 'pending', 'request' => $request,
                'quote' => $quote, 'response' => null];
    }

    // Atomically consume a guest token and record the quote response.
    // Mirrors respondToQuote()'s business rules for guest requests.
    // Returns [success, message].
    public function respondToGuestQuote(string $token, string $response): array
    {
        if (!in_array($response, ['accepted', 'rejected'], true)) {
            return [false, 'Invalid response.'];
        }
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return [false, 'This response link is invalid or has expired.'];
        }
        $hash = hash('sha256', $token);

        $this->connection->beginTransaction();
        try {
            // Lock token + quote + request rows together.
            $stmt = $this->connection->prepare("
                SELECT t.id AS token_id, t.used_at,
                       (t.expires_at > NOW()) AS not_expired,
                       q.id AS quote_id, q.status AS quote_status,
                       r.id AS request_id, r.status AS request_status,
                       r.converted_order_id, r.user_id
                FROM kj_quote_guest_tokens t
                JOIN kj_custom_request_quotes q ON q.id = t.quote_id
                JOIN kj_custom_requests r ON q.request_id = r.id
                WHERE t.token_hash = :hash
                LIMIT 1
                FOR UPDATE
            ");
            $stmt->execute([':hash' => $hash]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            $fail = function (string $msg) {
                $this->connection->rollBack();
                return [false, $msg];
            };

            if ($row === false) {
                return $fail('This response link is invalid or has expired.');
            }
            // Guest tokens must never resolve to an account-owned request.
            if ($row['user_id'] !== null) {
                return $fail('This response link is invalid or has expired.');
            }
            if ($row['used_at'] !== null) {
                return $fail('This quotation has already been answered.');
            }
            if (!(bool) $row['not_expired']) {
                return $fail('This response link has expired. Please contact us for a new quotation.');
            }
            if ($row['quote_status'] !== 'sent'
                || $row['converted_order_id'] !== null
                || in_array($row['request_status'], ['completed', 'rejected'], true)) {
                return $fail('This quotation is no longer available for a response.');
            }

            // Consume the token and record the response atomically.
            $upd = $this->connection->prepare("
                UPDATE kj_quote_guest_tokens SET used_at = NOW()
                WHERE id = :tid AND used_at IS NULL
            ");
            $upd->execute([':tid' => (int) $row['token_id']]);
            if ($upd->rowCount() !== 1) {
                return $fail('This quotation has already been answered.');
            }

            $this->connection->prepare("
                UPDATE kj_custom_request_quotes
                SET status = :st, responded_at = NOW()
                WHERE id = :qid AND status = 'sent'
            ")->execute([':st' => $response, ':qid' => (int) $row['quote_id']]);

            $newStatus = $response === 'accepted' ? 'quoted' : 'contacted';
            $this->connection->prepare("
                UPDATE kj_custom_requests SET status = :st WHERE id = :rid
            ")->execute([':st' => $newStatus, ':rid' => (int) $row['request_id']]);

            $this->connection->commit();
            return [true, $response === 'accepted'
                ? 'Quotation accepted. We will contact you to arrange payment and delivery.'
                : 'Quotation declined. We will be in touch to discuss alternatives.'];
        } catch (Throwable $e) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            error_log('Guest quote response failed: ' . $e->getMessage());
            return [false, 'Could not record your response. Please try again.'];
        }
    }
}
