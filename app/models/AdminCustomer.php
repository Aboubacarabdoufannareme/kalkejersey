<?php

// Admin customer management: search/list, profile with order history,
// and activation/deactivation. Deactivation relies on
// CustomerAuth::check() re-validating is_active on every request, so a
// deactivated customer loses access immediately. Orders are never
// touched — history is preserved.
class AdminCustomer
{
    public const MAX_PER_PAGE = 100;
    private const STATUSES = ['', 'active', 'inactive'];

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
            'status' => '',
        ];
        $status = (string) ($get['status'] ?? '');
        if (in_array($status, self::STATUSES, true)) {
            $filters['status'] = $status;
        }
        return $filters;
    }

    private function whereClause(array $filters, array &$params): string
    {
        $clauses = ["u.role = 'customer'"];
        if ($filters['search'] !== '') {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $filters['search']) . '%';
            $clauses[] = '(u.full_name LIKE :s_name OR u.email LIKE :s_email
                OR u.phone LIKE :s_phone)';
            $params[':s_name'] = $like;
            $params[':s_email'] = $like;
            $params[':s_phone'] = $like;
        }
        if ($filters['status'] === 'active') {
            $clauses[] = 'u.is_active = 1';
        } elseif ($filters['status'] === 'inactive') {
            $clauses[] = 'u.is_active = 0';
        }
        return implode(' AND ', $clauses);
    }

    public function countCustomers(array $filters): int
    {
        $params = [];
        $where = $this->whereClause($filters, $params);
        $stmt = $this->connection->prepare("SELECT COUNT(*) FROM kj_users u WHERE {$where}");
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    public function listCustomers(array $filters, int $page, int $perPage): array
    {
        $params = [];
        $where = $this->whereClause($filters, $params);
        $offset = ($page - 1) * $perPage;

        $stmt = $this->connection->prepare("
            SELECT u.id, u.full_name, u.email, u.phone, u.is_active, u.created_at,
                   (SELECT COUNT(*) FROM kj_orders o WHERE o.user_id = u.id
                       AND o.order_status <> 'cancelled') AS order_count,
                   (SELECT COALESCE(SUM(o.total_amount),0) FROM kj_orders o
                       WHERE o.user_id = u.id AND o.order_status <> 'cancelled') AS total_spent
            FROM kj_users u
            WHERE {$where}
            ORDER BY u.created_at DESC, u.id DESC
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

    // Profile: user row (never password_hash) + order history.
    public function getCustomer(int $id): ?array
    {
        $stmt = $this->connection->prepare("
            SELECT id, full_name, email, phone, role, is_active, created_at
            FROM kj_users
            WHERE id = :id AND role = 'customer'
        ");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public function getCustomerOrders(int $customerId, int $page = 1, int $perPage = 20): array
    {
        $offset = ($page - 1) * $perPage;
        $stmt = $this->connection->prepare("
            SELECT o.id, o.order_number, o.created_at, o.order_status,
                   o.payment_status, o.total_amount, o.currency,
                   (SELECT COUNT(*) FROM kj_order_items i WHERE i.order_id = o.id) AS item_count
            FROM kj_orders o
            WHERE o.user_id = :uid
            ORDER BY o.created_at DESC, o.id DESC
            LIMIT :lim OFFSET :off
        ");
        $stmt->bindValue(':uid', $customerId, PDO::PARAM_INT);
        $stmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function countCustomerOrders(int $customerId): int
    {
        $stmt = $this->connection->prepare(
            "SELECT COUNT(*) FROM kj_orders WHERE user_id = :uid"
        );
        $stmt->execute([':uid' => $customerId]);
        return (int) $stmt->fetchColumn();
    }

    // Toggle active state. Logs the action to kj_admin_activity.
    // Refuses to deactivate the account that is somehow also an admin
    // target — customers and admins are separate roles, so this only
    // guards against deactivating a non-customer row.
    public function setActive(int $customerId, bool $active, int $adminId): bool
    {
        $customer = $this->getCustomer($customerId);
        if ($customer === null) {
            return false;
        }

        $stmt = $this->connection->prepare(
            "UPDATE kj_users SET is_active = :a WHERE id = :id AND role = 'customer'"
        );
        $stmt->execute([':a' => $active ? 1 : 0, ':id' => $customerId]);

        (new AdminAudit($this->connection))->log(
            $adminId,
            $active ? 'customer.activated' : 'customer.deactivated',
            'customer',
            $customerId,
            $customer['email']
        );
        return true;
    }
}
