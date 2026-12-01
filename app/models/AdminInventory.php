<?php

// Admin inventory management: variant stock views, safe stock
// adjustments with movement logging, and movement history.
// All writes lock the variant row and never permit negative stock.
class AdminInventory
{
    public const MAX_PER_PAGE = 100;
    private const STOCK_FILTERS = ['', 'all', 'in', 'low', 'out'];

    private PDO $connection;

    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
    }

    public static function clampPerPage(int $perPage): int
    {
        if ($perPage < 1) {
            return 20;
        }
        return min($perPage, self::MAX_PER_PAGE);
    }

    public static function sanitizeFilters(array $get): array
    {
        $filters = [
            'search' => mb_substr(trim((string) ($get['search'] ?? '')), 0, 100),
            'stock' => '',
            'product_id' => 0,
        ];
        $stock = (string) ($get['stock'] ?? '');
        if (in_array($stock, self::STOCK_FILTERS, true)) {
            $filters['stock'] = $stock;
        }
        $filters['product_id'] = max(0, (int) ($get['product_id'] ?? 0));
        return $filters;
    }

    private function variantWhere(array $filters, array &$params): string
    {
        $clauses = ['1=1'];
        if ($filters['search'] !== '') {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $filters['search']) . '%';
            $clauses[] = '(p.name LIKE :s_name OR v.sku LIKE :s_sku OR v.size LIKE :s_size)';
            $params[':s_name'] = $like;
            $params[':s_sku'] = $like;
            $params[':s_size'] = $like;
        }
        if ($filters['product_id'] > 0) {
            $clauses[] = 'v.product_id = :pid';
            $params[':pid'] = $filters['product_id'];
        }
        switch ($filters['stock']) {
            case 'in':
                $clauses[] = 'v.stock_quantity > v.low_stock_threshold';
                break;
            case 'low':
                $clauses[] = 'v.stock_quantity > 0 AND v.stock_quantity <= v.low_stock_threshold';
                break;
            case 'out':
                $clauses[] = 'v.stock_quantity = 0';
                break;
        }
        return implode(' AND ', $clauses);
    }

    public function stats(): array
    {
        $row = $this->connection->query("
            SELECT
                COUNT(*) AS total_variants,
                COALESCE(SUM(v.stock_quantity),0) AS total_units,
                SUM(CASE WHEN v.is_active = 1 AND p.is_active = 1
                          AND v.stock_quantity > 0
                          AND v.stock_quantity <= v.low_stock_threshold
                         THEN 1 ELSE 0 END) AS low_stock,
                SUM(CASE WHEN v.is_active = 1 AND p.is_active = 1
                          AND v.stock_quantity = 0
                         THEN 1 ELSE 0 END) AS out_of_stock
            FROM kj_product_variants v
            JOIN kj_products p ON p.id = v.product_id
        ")->fetch(PDO::FETCH_ASSOC);
        return [
            'total_variants' => (int) $row['total_variants'],
            'total_units' => (int) $row['total_units'],
            'low_stock' => (int) $row['low_stock'],
            'out_of_stock' => (int) $row['out_of_stock'],
        ];
    }

    public function countVariants(array $filters): int
    {
        $params = [];
        $where = $this->variantWhere($filters, $params);
        $stmt = $this->connection->prepare("
            SELECT COUNT(*) FROM kj_product_variants v
            JOIN kj_products p ON p.id = v.product_id
            WHERE {$where}
        ");
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    public function listVariants(array $filters, int $page, int $perPage): array
    {
        $params = [];
        $where = $this->variantWhere($filters, $params);
        $offset = ($page - 1) * $perPage;

        $stmt = $this->connection->prepare("
            SELECT v.id, v.sku, v.version, v.size, v.price, v.stock_quantity,
                   v.low_stock_threshold, v.is_active AS variant_active,
                   p.id AS product_id, p.name AS product_name, p.is_active AS product_active
            FROM kj_product_variants v
            JOIN kj_products p ON p.id = v.product_id
            WHERE {$where}
            ORDER BY p.name, FIELD(v.version,'fan','pro'),
                     FIELD(v.size,'S','M','L','XL','XXL','XXXL'), v.id
            LIMIT :lim OFFSET :off
        ");
        foreach ($params as $k => $val) {
            $stmt->bindValue($k, $val);
        }
        $stmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getVariant(int $id): ?array
    {
        $stmt = $this->connection->prepare("
            SELECT v.*, p.name AS product_name
            FROM kj_product_variants v
            JOIN kj_products p ON p.id = v.product_id
            WHERE v.id = :id
        ");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public function products(): array
    {
        return $this->connection
            ->query("SELECT id, name FROM kj_products ORDER BY name")
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    // Set absolute stock. Locks the variant row, rejects negative
    // quantities, and writes a movement record. Returns
    // ['ok'=>bool,'error'=>?string,'previous'=>?int,'new'=>?int].
    public function setStock(int $variantId, int $newQuantity, string $reason, int $adminId): array
    {
        if ($newQuantity < 0) {
            return ['ok' => false, 'error' => 'Stock cannot be negative.', 'previous' => null, 'new' => null];
        }
        $reason = trim(mb_substr($reason, 0, 255));
        if ($reason === '') {
            return ['ok' => false, 'error' => 'A reason is required for stock adjustments.', 'previous' => null, 'new' => null];
        }

        $this->connection->beginTransaction();
        try {
            $stmt = $this->connection->prepare(
                "SELECT stock_quantity FROM kj_product_variants
                 WHERE id = :id FOR UPDATE"
            );
            $stmt->execute([':id' => $variantId]);
            $prev = $stmt->fetchColumn();
            if ($prev === false) {
                $this->connection->rollBack();
                return ['ok' => false, 'error' => 'Variant not found.', 'previous' => null, 'new' => null];
            }
            $prev = (int) $prev;

            $upd = $this->connection->prepare(
                "UPDATE kj_product_variants SET stock_quantity = :qty WHERE id = :id"
            );
            $upd->execute([':qty' => $newQuantity, ':id' => $variantId]);

            $type = $newQuantity === $prev ? 'correction' : 'admin_adjust';
            $this->connection->prepare("
                INSERT INTO kj_stock_movements
                    (variant_id, movement_type, quantity_change,
                     previous_quantity, new_quantity, reason, admin_user_id)
                VALUES (:vid, :type, :change, :prev, :new, :reason, :aid)
            ")->execute([
                ':vid' => $variantId,
                ':type' => $type,
                ':change' => $newQuantity - $prev,
                ':prev' => $prev,
                ':new' => $newQuantity,
                ':reason' => $reason,
                ':aid' => $adminId,
            ]);

            $this->connection->commit();
            return ['ok' => true, 'error' => null, 'previous' => $prev, 'new' => $newQuantity];
        } catch (Throwable $e) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            error_log('Stock adjustment failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Stock adjustment failed.', 'previous' => null, 'new' => null];
        }
    }

    public function listMovements(int $page, int $perPage, int $variantId = 0): array
    {
        $where = '1=1';
        $params = [];
        if ($variantId > 0) {
            $where = 'm.variant_id = :vid';
            $params[':vid'] = $variantId;
        }
        $offset = ($page - 1) * $perPage;

        $stmt = $this->connection->prepare("
            SELECT m.*, v.sku, v.version, v.size, p.name AS product_name,
                   u.full_name AS admin_name, o.order_number
            FROM kj_stock_movements m
            JOIN kj_product_variants v ON v.id = m.variant_id
            JOIN kj_products p ON p.id = v.product_id
            LEFT JOIN kj_users u ON u.id = m.admin_user_id
            LEFT JOIN kj_orders o ON o.id = m.order_id
            WHERE {$where}
            ORDER BY m.id DESC
            LIMIT :lim OFFSET :off
        ");
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function countMovements(int $variantId = 0): int
    {
        if ($variantId > 0) {
            $stmt = $this->connection->prepare(
                "SELECT COUNT(*) FROM kj_stock_movements WHERE variant_id = :vid"
            );
            $stmt->execute([':vid' => $variantId]);
        } else {
            $stmt = $this->connection->query("SELECT COUNT(*) FROM kj_stock_movements");
        }
        return (int) $stmt->fetchColumn();
    }
}
