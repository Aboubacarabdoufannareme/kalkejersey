<?php

// Customer-facing order reads. EVERY method takes the authenticated
// customer's id and enforces ownership in SQL — an order id alone
// never grants access.
class CustomerOrder
{
    private const PER_PAGE = 10;

    private PDO $connection;

    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
    }

    public static function perPage(): int
    {
        return self::PER_PAGE;
    }

    public function countOrders(int $customerId): int
    {
        $statement = $this->connection->prepare("
            SELECT COUNT(*)
            FROM kj_orders
            WHERE user_id = :user_id
        ");
        $statement->execute(['user_id' => $customerId]);

        return (int) $statement->fetchColumn();
    }

    // Newest first, paginated. $page is already validated >= 1.
    public function getOrders(int $customerId, int $page): array
    {
        $perPage = self::PER_PAGE;

        $statement = $this->connection->prepare("
            SELECT
                id,
                order_number,
                currency,
                total_amount,
                order_status,
                payment_status,
                created_at
            FROM kj_orders
            WHERE user_id = :user_id
            ORDER BY created_at DESC, id DESC
            LIMIT :limit OFFSET :offset
        ");

        $statement->bindValue('user_id', $customerId, PDO::PARAM_INT);
        $statement->bindValue('limit', $perPage, PDO::PARAM_INT);
        $statement->bindValue('offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    // Single order, ownership enforced inside the query. Returns
    // null when the order does not exist OR belongs to someone else
    // — the two cases are deliberately indistinguishable.
    public function getOrder(int $customerId, int $orderId): ?array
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
              AND user_id = :user_id
            LIMIT 1
        ");
        $statement->execute(['id' => $orderId, 'user_id' => $customerId]);
        $order = $statement->fetch();

        return $order === false ? null : $order;
    }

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

    // Customer-visible history: placement and fulfilment status
    // transitions only. Internal payment-event rows (same-status),
    // admin notes and admin identities are never exposed.
    public function getOrderHistory(int $orderId): array
    {
        $statement = $this->connection->prepare("
            SELECT previous_status, new_status, created_at
            FROM kj_order_status_history
            WHERE order_id = :order_id
              AND (previous_status IS NULL
                   OR previous_status != new_status)
            ORDER BY id ASC
        ");
        $statement->execute(['order_id' => $orderId]);

        return $statement->fetchAll();
    }
}
