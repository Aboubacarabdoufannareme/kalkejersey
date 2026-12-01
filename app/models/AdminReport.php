<?php

// Read-only business reporting for the admin dashboard and reports page.
// All aggregation happens in SQL; date ranges are validated and bound.
class AdminReport
{
    public const RANGES = ['today', '7d', '30d', 'this_month', 'last_month', 'custom'];

    private PDO $connection;

    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
    }

    // Normalize a requested range into [key, from, to] (Y-m-d, inclusive).
    public static function resolveRange(string $range, string $from = '', string $to = ''): array
    {
        $today = new DateTimeImmutable('today');
        switch ($range) {
            case '7d':
                return ['7d', $today->modify('-6 days')->format('Y-m-d'), $today->format('Y-m-d')];
            case '30d':
                return ['30d', $today->modify('-29 days')->format('Y-m-d'), $today->format('Y-m-d')];
            case 'this_month':
                return ['this_month', $today->format('Y-m-01'), $today->format('Y-m-d')];
            case 'last_month':
                $first = $today->modify('first day of last month');
                return ['last_month', $first->format('Y-m-01'), $first->format('Y-m-t')];
            case 'custom':
                $f = self::validDate($from) ? $from : $today->format('Y-m-d');
                $t = self::validDate($to) ? $to : $f;
                if ($f > $t) {
                    [$f, $t] = [$t, $f];
                }
                return ['custom', $f, $t];
            case 'today':
            default:
                return ['today', $today->format('Y-m-d'), $today->format('Y-m-d')];
        }
    }

    private static function validDate(string $d): bool
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
            return false;
        }
        $dt = DateTimeImmutable::createFromFormat('Y-m-d', $d);
        return $dt !== false && $dt->format('Y-m-d') === $d;
    }

    private function rangeWhere(array $range, string $dateColumn = 'o.created_at'): array
    {
        // $range = [key, from, to]; compare DATE() for day granularity.
        return [
            "DATE({$dateColumn}) BETWEEN :rfrom AND :rto",
            [':rfrom' => $range[1], ':rto' => $range[2]],
        ];
    }

    // ---- dashboard summary (all-time + today's counts) ----

    public function dashboardSummary(): array
    {
        $s = [];
        $s['total_orders'] = (int) $this->connection->query(
            "SELECT COUNT(*) FROM kj_orders WHERE order_status <> 'cancelled'"
        )->fetchColumn();
        $s['today_orders'] = (int) $this->connection->query(
            "SELECT COUNT(*) FROM kj_orders WHERE DATE(created_at) = CURDATE()
             AND order_status <> 'cancelled'"
        )->fetchColumn();
        $s['pending_orders'] = (int) $this->connection->query(
            "SELECT COUNT(*) FROM kj_orders WHERE order_status IN ('pending','confirmed','processing')"
        )->fetchColumn();
        $s['completed_orders'] = (int) $this->connection->query(
            "SELECT COUNT(*) FROM kj_orders WHERE order_status = 'delivered'"
        )->fetchColumn();
        $s['total_customers'] = (int) $this->connection->query(
            "SELECT COUNT(*) FROM kj_users WHERE role = 'customer'"
        )->fetchColumn();
        $s['active_products'] = (int) $this->connection->query(
            "SELECT COUNT(*) FROM kj_products WHERE is_active = 1"
        )->fetchColumn();
        $s['new_custom_requests'] = (int) $this->connection->query(
            "SELECT COUNT(*) FROM kj_custom_requests WHERE status = 'new'"
        )->fetchColumn();
        $s['low_stock_variants'] = $this->countLowStock();
        $s['out_of_stock_variants'] = $this->countOutOfStock();
        return $s;
    }

    public function countLowStock(): int
    {
        return (int) $this->connection->query("
            SELECT COUNT(*) FROM kj_product_variants v
            JOIN kj_products p ON p.id = v.product_id
            WHERE v.is_active = 1 AND p.is_active = 1
              AND v.stock_quantity > 0
              AND v.stock_quantity <= v.low_stock_threshold
        ")->fetchColumn();
    }

    public function lowStockVariants(int $limit = 10): array
    {
        $stmt = $this->connection->prepare("
            SELECT v.id AS variant_id, p.name AS product_name, v.version, v.size,
                   v.stock_quantity, v.low_stock_threshold, v.sku
            FROM kj_product_variants v
            JOIN kj_products p ON p.id = v.product_id
            WHERE v.is_active = 1 AND p.is_active = 1
              AND v.stock_quantity > 0
              AND v.stock_quantity <= v.low_stock_threshold
            ORDER BY v.stock_quantity ASC
            LIMIT :lim
        ");
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function outOfStockVariants(int $limit = 10): array
    {
        $stmt = $this->connection->prepare("
            SELECT v.id AS variant_id, p.name AS product_name, v.version, v.size,
                   v.stock_quantity, v.sku
            FROM kj_product_variants v
            JOIN kj_products p ON p.id = v.product_id
            WHERE v.is_active = 1 AND p.is_active = 1
              AND v.stock_quantity = 0
            ORDER BY p.name, v.version, v.size
            LIMIT :lim
        ");
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function pendingPayments(int $limit = 10): array
    {
        $stmt = $this->connection->prepare("
            SELECT p.id, o.id AS order_id, o.order_number, p.amount,
                   p.payment_method, p.created_at
            FROM kj_payments p
            JOIN kj_orders o ON o.id = p.order_id
            WHERE p.payment_status = 'pending'
              AND o.order_status <> 'cancelled'
            ORDER BY p.created_at ASC
            LIMIT :lim
        ");
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function countOutOfStock(): int
    {
        return (int) $this->connection->query("
            SELECT COUNT(*) FROM kj_product_variants v
            JOIN kj_products p ON p.id = v.product_id
            WHERE v.is_active = 1 AND p.is_active = 1
              AND v.stock_quantity = 0
        ")->fetchColumn();
    }

    // ---- revenue & payment reporting ----

    // Revenue figures for a date range, based on kj_payments joined to
    // non-cancelled orders. 'successful' payments count as revenue;
    // completed refunds are subtracted for net revenue.
    public function revenueSummary(array $range): array
    {
        [$where, $params] = $this->rangeWhere($range, 'p.created_at');
        $stmt = $this->connection->prepare("
            SELECT p.payment_status, COALESCE(SUM(p.amount),0) AS total, COUNT(*) AS cnt
            FROM kj_payments p
            JOIN kj_orders o ON o.id = p.order_id
            WHERE {$where} AND o.order_status <> 'cancelled'
            GROUP BY p.payment_status
        ");
        $stmt->execute($params);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[$row['payment_status']] = $row;
        }

        $paid = (float) ($rows['successful']['total'] ?? 0);
        $pending = (float) ($rows['pending']['total'] ?? 0);
        $failed = (float) ($rows['failed']['total'] ?? 0);

        // Completed refunds split two ways:
        //  - $refunded: all completed refunds (informational total)
        //  - refunds on payments STILL 'successful' reduce net revenue.
        //    Fully refunded payments already left the 'successful'
        //    bucket, so subtracting them again would double-count.
        [$rWhere, $rParams] = $this->rangeWhere($range, 'r.created_at');
        $refStmt = $this->connection->prepare("
            SELECT COALESCE(SUM(r.amount),0)
            FROM kj_refunds r
            JOIN kj_payments p ON p.id = r.payment_id
            JOIN kj_orders o ON o.id = r.order_id
            WHERE {$rWhere} AND r.status = 'completed'
              AND o.order_status <> 'cancelled'
        ");
        $refStmt->execute($rParams);
        $refunded = (float) $refStmt->fetchColumn();

        $netStmt = $this->connection->prepare("
            SELECT COALESCE(SUM(r.amount),0)
            FROM kj_refunds r
            JOIN kj_payments p ON p.id = r.payment_id
            JOIN kj_orders o ON o.id = r.order_id
            WHERE {$rWhere} AND r.status = 'completed'
              AND p.payment_status = 'successful'
              AND o.order_status <> 'cancelled'
        ");
        $netStmt->execute($rParams);
        $refundsOnSuccessful = (float) $netStmt->fetchColumn();

        return [
            'paid_revenue' => $paid,
            'pending_payments' => $pending,
            'failed_payments' => $failed,
            'refunded_amount' => $refunded,
            'net_revenue' => round($paid - $refundsOnSuccessful, 2),
            'successful_count' => (int) ($this->paymentCount($range, 'successful')),
            'pending_count' => (int) ($this->paymentCount($range, 'pending')),
            'failed_count' => (int) ($this->paymentCount($range, 'failed')),
        ];
    }

    private function paymentCount(array $range, string $status): int
    {
        [$where, $params] = $this->rangeWhere($range, 'p.created_at');
        $stmt = $this->connection->prepare("
            SELECT COUNT(*) FROM kj_payments p
            JOIN kj_orders o ON o.id = p.order_id
            WHERE {$where} AND p.payment_status = :st
              AND o.order_status <> 'cancelled'
        ");
        $params[':st'] = $status;
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    // ---- order reports ----

    public function ordersByStatus(array $range): array
    {
        [$where, $params] = $this->rangeWhere($range, 'created_at');
        $stmt = $this->connection->prepare("
            SELECT order_status, COUNT(*) AS cnt,
                   COALESCE(SUM(total_amount),0) AS total
            FROM kj_orders
            WHERE {$where}
            GROUP BY order_status
            ORDER BY cnt DESC
        ");
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function ordersByDay(array $range): array
    {
        [$where, $params] = $this->rangeWhere($range, 'created_at');
        $stmt = $this->connection->prepare("
            SELECT DATE(created_at) AS day, COUNT(*) AS orders,
                   COALESCE(SUM(total_amount),0) AS revenue
            FROM kj_orders
            WHERE {$where} AND order_status <> 'cancelled'
            GROUP BY DATE(created_at)
            ORDER BY day
        ");
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function paymentStatusBreakdown(array $range): array
    {
        // Based on order-level payment_status for simplicity & clarity.
        [$where, $params] = $this->rangeWhere($range, 'created_at');
        $stmt = $this->connection->prepare("
            SELECT payment_status, COUNT(*) AS cnt,
                   COALESCE(SUM(total_amount),0) AS total
            FROM kj_orders
            WHERE {$where} AND order_status <> 'cancelled'
            GROUP BY payment_status
            ORDER BY cnt DESC
        ");
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // ---- product reports ----

    public function bestSellers(array $range, int $limit = 20): array
    {
        [$where, $params] = $this->rangeWhere($range, 'o.created_at');
        $stmt = $this->connection->prepare("
            SELECT i.product_name, i.jersey_version AS version, i.jersey_size AS size,
                   SUM(i.quantity) AS units,
                   COALESCE(SUM(i.unit_price * i.quantity),0) AS revenue,
                   COUNT(DISTINCT o.id) AS orders
            FROM kj_order_items i
            JOIN kj_orders o ON o.id = i.order_id
            WHERE {$where} AND o.order_status <> 'cancelled'
            GROUP BY i.product_name, i.jersey_version, i.jersey_size
            ORDER BY units DESC, revenue DESC
            LIMIT :lim
        ");
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // ---- exports (CSV-safe rows; injection escaping applied by caller) ----

    public function ordersForExport(array $range): array
    {
        [$where, $params] = $this->rangeWhere($range);
        $stmt = $this->connection->prepare("
            SELECT o.order_number, o.created_at, o.customer_name, o.customer_email,
                   o.order_status, o.payment_status, o.total_amount, o.shipping_fee
            FROM kj_orders o
            WHERE {$where}
            ORDER BY o.created_at DESC
        ");
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function paymentsForExport(array $range): array
    {
        [$where, $params] = $this->rangeWhere($range, 'p.created_at');
        $stmt = $this->connection->prepare("
            SELECT p.id, o.order_number, p.payment_method, p.payment_status,
                   p.amount, p.created_at
            FROM kj_payments p
            JOIN kj_orders o ON o.id = p.order_id
            WHERE {$where}
            ORDER BY p.created_at DESC
        ");
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function refundsForExport(array $range): array
    {
        [$where, $params] = $this->rangeWhere($range, 'r.created_at');
        $stmt = $this->connection->prepare("
            SELECT r.id, o.order_number, r.amount, r.reason, r.status,
                   r.provider_reference, r.created_at, r.processed_at
            FROM kj_refunds r
            JOIN kj_orders o ON o.id = r.order_id
            WHERE {$where}
            ORDER BY r.created_at DESC
        ");
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
