<?php

class Cart
{
    private PDO $connection;

    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
    }

    // Find the active cart for a session, or create one.
    // Returns the cart id.
    public function getOrCreateCart(string $sessionId): int
    {
        $cartId = $this->findCartId($sessionId);

        if ($cartId !== null) {
            return $cartId;
        }

        $sql = "
            INSERT INTO kj_carts (session_id, status)
            VALUES (:session_id, 'active')
        ";

        try {
            $statement = $this->connection->prepare($sql);
            $statement->execute(['session_id' => $sessionId]);

            return (int) $this->connection->lastInsertId();
        } catch (PDOException $error) {
            // 1062 = duplicate entry on the unique session_id key.
            // Only handle that conflict; re-throw everything else.
            if (($error->errorInfo[1] ?? null) !== 1062) {
                throw $error;
            }

            // A concurrent request may have created the cart first.
            $cartId = $this->findCartId($sessionId);

            if ($cartId !== null) {
                return $cartId;
            }

            // The session already has a cart row in a non-active
            // status (converted/abandoned). Do not silently
            // reactivate it or retry the INSERT.
            throw new RuntimeException(
                'A cart for this session already exists but is not active.'
            );
        }
    }

    // Move an active cart from one PHP session id to another.
    // Used after session_regenerate_id() on customer login so the
    // cart survives. Never overwrites an existing active cart for
    // the new session, and silently does nothing when the old
    // session has no active cart. Database errors are logged and
    // swallowed — a cart migration failure must not break login.
    public function migrateSession(string $oldId, string $newId): void
    {
        if ($oldId === '' || $newId === '' || $oldId === $newId) {
            return;
        }

        try {
            // If the new session already has an active cart, keep it
            // and leave the old one untouched (avoids duplicates).
            $existing = $this->connection->prepare("
                SELECT id
                FROM kj_carts
                WHERE session_id = :session_id
                  AND status = 'active'
                LIMIT 1
            ");
            $existing->execute(['session_id' => $newId]);

            if ($existing->fetch()) {
                return;
            }

            $update = $this->connection->prepare("
                UPDATE kj_carts
                SET session_id = :new_id
                WHERE session_id = :old_id
                  AND status = 'active'
            ");
            $update->execute([
                'new_id' => $newId,
                'old_id' => $oldId,
            ]);
        } catch (PDOException $error) {
            error_log($error->getMessage());
        }
    }

    // Find the active cart id for a session without creating one.
    // Returns null when the visitor has no cart yet.
    public function findCartId(string $sessionId): ?int
    {
        $sql = "
            SELECT id
            FROM kj_carts
            WHERE session_id = :session_id
            AND status = 'active'
            LIMIT 1
        ";

        $statement = $this->connection->prepare($sql);
        $statement->execute(['session_id' => $sessionId]);

        $cart = $statement->fetch();

        return $cart ? (int) $cart['id'] : null;
    }

    // Add a variant to the cart.
    // $productId must be the id of the active product the variant
    // belongs to; the variant is rejected when it does not match.
    // Returns ['success' => bool, 'message' => string].
    public function addItem(int $cartId, int $variantId, int $quantity, int $productId): array
    {
        if ($quantity < 1) {
            return [
                'success' => false,
                'message' => 'Quantity must be at least 1.',
            ];
        }

        try {
            $this->connection->beginTransaction();

            // Lock the variant row so stock checks are safe
            // even if two requests update the cart at once.
            $variantSql = "
                SELECT
                    v.id,
                    v.price,
                    v.stock_quantity,
                    v.is_active,
                    p.is_active AS product_active
                FROM kj_product_variants v
                JOIN kj_products p
                    ON p.id = v.product_id
                WHERE v.id = :variant_id
                AND v.product_id = :product_id
                LIMIT 1
                FOR UPDATE
            ";

            $variantStatement = $this->connection->prepare($variantSql);
            $variantStatement->execute([
                'variant_id' => $variantId,
                'product_id' => $productId,
            ]);
            $variant = $variantStatement->fetch();

            if (!$variant
                || !(int) $variant['is_active']
                || !(int) $variant['product_active']) {
                $this->connection->rollBack();

                return [
                    'success' => false,
                    'message' => 'This item is no longer available.',
                ];
            }

            $stock = (int) $variant['stock_quantity'];

            if ($stock <= 0) {
                $this->connection->rollBack();

                return [
                    'success' => false,
                    'message' => 'This item is out of stock.',
                ];
            }

            // Check whether this variant is already in the cart.
            $itemSql = "
                SELECT id, quantity
                FROM kj_cart_items
                WHERE cart_id = :cart_id
                AND variant_id = :variant_id
                LIMIT 1
                FOR UPDATE
            ";

            $itemStatement = $this->connection->prepare($itemSql);
            $itemStatement->execute([
                'cart_id' => $cartId,
                'variant_id' => $variantId,
            ]);
            $existingItem = $itemStatement->fetch();

            $currentQuantity = $existingItem
                ? (int) $existingItem['quantity']
                : 0;

            // Never allow the cart quantity to exceed stock.
            $requestedQuantity = $currentQuantity + $quantity;
            $newQuantity = min($requestedQuantity, $stock);
            $wasAdjusted = $newQuantity < $requestedQuantity;

            if ($newQuantity <= $currentQuantity && $existingItem) {
                $this->connection->rollBack();

                return [
                    'success' => false,
                    'message' => 'You already have the maximum available quantity in your cart.',
                ];
            }

            if ($existingItem) {
                $updateSql = "
                    UPDATE kj_cart_items
                    SET quantity = :quantity
                    WHERE id = :item_id
                ";

                $updateStatement = $this->connection->prepare($updateSql);
                $updateStatement->execute([
                    'quantity' => $newQuantity,
                    'item_id' => (int) $existingItem['id'],
                ]);
            } else {
                $insertSql = "
                    INSERT INTO kj_cart_items (cart_id, variant_id, quantity)
                    VALUES (:cart_id, :variant_id, :quantity)
                ";

                $insertStatement = $this->connection->prepare($insertSql);
                $insertStatement->execute([
                    'cart_id' => $cartId,
                    'variant_id' => $variantId,
                    'quantity' => $newQuantity,
                ]);
            }

            $this->connection->commit();

            if ($wasAdjusted) {
                $addedQuantity = $newQuantity - $currentQuantity;

                return [
                    'success' => true,
                    'message' => "Quantity adjusted to the available stock. {$addedQuantity} unit(s) added.",
                ];
            }

            return [
                'success' => true,
                'message' => 'Item added to your cart.',
            ];
        } catch (PDOException $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }

            error_log($error->getMessage());

            return [
                'success' => false,
                'message' => 'Could not add the item to your cart. Please try again.',
            ];
        }
    }

    // Get all cart items with product and variant details.
    public function getCartItems(int $cartId): array
    {
        $sql = "
            SELECT
                ci.id AS cart_item_id,
                ci.quantity,
                v.id AS variant_id,
                v.sku,
                v.version,
                v.size,
                v.price,
                p.id AS product_id,
                p.name AS product_name,
                p.slug,
                (
                    SELECT pi.image_path
                    FROM kj_product_images pi
                    WHERE pi.product_id = p.id
                    ORDER BY pi.is_primary DESC, pi.sort_order ASC
                    LIMIT 1
                ) AS image_path
            FROM kj_cart_items ci

            JOIN kj_product_variants v
                ON v.id = ci.variant_id

            JOIN kj_products p
                ON p.id = v.product_id

            WHERE ci.cart_id = :cart_id
            AND v.is_active = 1
            AND p.is_active = 1

            ORDER BY ci.created_at ASC
        ";

        $statement = $this->connection->prepare($sql);
        $statement->execute(['cart_id' => $cartId]);

        return $statement->fetchAll();
    }

    // Update the quantity of a cart item.
    // Quantity 0 or less removes the item.
    // Returns ['success' => bool, 'message' => string].
    public function updateQuantity(int $cartId, int $cartItemId, int $quantity): array
    {
        try {
            $this->connection->beginTransaction();

            if ($quantity <= 0) {
                // Removal only needs the cart-item lock.
                $itemSql = "
                    SELECT ci.id
                    FROM kj_cart_items ci
                    WHERE ci.id = :item_id
                    AND ci.cart_id = :cart_id
                    LIMIT 1
                    FOR UPDATE
                ";

                $itemStatement = $this->connection->prepare($itemSql);
                $itemStatement->execute([
                    'item_id' => $cartItemId,
                    'cart_id' => $cartId,
                ]);

                if (!$itemStatement->fetch()) {
                    $this->connection->rollBack();

                    return [
                        'success' => false,
                        'message' => 'Cart item not found.',
                    ];
                }

                $deleteSql = "
                    DELETE FROM kj_cart_items
                    WHERE id = :item_id
                    AND cart_id = :cart_id
                ";

                $deleteStatement = $this->connection->prepare($deleteSql);
                $deleteStatement->execute([
                    'item_id' => $cartItemId,
                    'cart_id' => $cartId,
                ]);

                $this->connection->commit();

                return [
                    'success' => true,
                    'message' => 'Item removed from your cart.',
                ];
            }

            // Read the variant id without locking. variant_id never
            // changes, and ownership/existence is re-verified under
            // FOR UPDATE after the variant lock below.
            $peekSql = "
                SELECT variant_id
                FROM kj_cart_items
                WHERE id = :item_id
                AND cart_id = :cart_id
                LIMIT 1
            ";

            $peekStatement = $this->connection->prepare($peekSql);
            $peekStatement->execute([
                'item_id' => $cartItemId,
                'cart_id' => $cartId,
            ]);
            $peekedItem = $peekStatement->fetch();

            if (!$peekedItem) {
                $this->connection->rollBack();

                return [
                    'success' => false,
                    'message' => 'Cart item not found.',
                ];
            }

            $variantId = (int) $peekedItem['variant_id'];

            // Lock the variant first — the same order addItem() uses,
            // so concurrent add/update operations cannot deadlock.
            // Also confirm both the variant and its product are active.
            $variantSql = "
                SELECT
                    v.stock_quantity,
                    v.is_active,
                    p.is_active AS product_active
                FROM kj_product_variants v
                JOIN kj_products p
                    ON p.id = v.product_id
                WHERE v.id = :variant_id
                LIMIT 1
                FOR UPDATE
            ";

            $variantStatement = $this->connection->prepare($variantSql);
            $variantStatement->execute(['variant_id' => $variantId]);
            $variant = $variantStatement->fetch();

            if (!$variant
                || !(int) $variant['is_active']
                || !(int) $variant['product_active']) {
                $this->connection->rollBack();

                return [
                    'success' => false,
                    'message' => 'This item is no longer available.',
                ];
            }

            // Now lock the cart item and re-verify it still belongs
            // to this cart before changing its quantity.
            $itemSql = "
                SELECT ci.id, ci.variant_id
                FROM kj_cart_items ci
                WHERE ci.id = :item_id
                AND ci.cart_id = :cart_id
                LIMIT 1
                FOR UPDATE
            ";

            $itemStatement = $this->connection->prepare($itemSql);
            $itemStatement->execute([
                'item_id' => $cartItemId,
                'cart_id' => $cartId,
            ]);
            $item = $itemStatement->fetch();

            if (!$item) {
                $this->connection->rollBack();

                return [
                    'success' => false,
                    'message' => 'Cart item not found.',
                ];
            }

            $stock = (int) $variant['stock_quantity'];
            $newQuantity = min($quantity, max(0, $stock));

            if ($newQuantity <= 0) {
                $this->connection->rollBack();

                return [
                    'success' => false,
                    'message' => 'This item is out of stock.',
                ];
            }

            $updateSql = "
                UPDATE kj_cart_items
                SET quantity = :quantity
                WHERE id = :item_id
            ";

            $updateStatement = $this->connection->prepare($updateSql);
            $updateStatement->execute([
                'quantity' => $newQuantity,
                'item_id' => $cartItemId,
            ]);

            $this->connection->commit();

            $message = $newQuantity < $quantity
                ? 'Quantity adjusted to the available stock.'
                : 'Cart updated.';

            return [
                'success' => true,
                'message' => $message,
            ];
        } catch (PDOException $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }

            error_log($error->getMessage());

            return [
                'success' => false,
                'message' => 'Could not update the cart. Please try again.',
            ];
        }
    }

    // Remove an item from the cart.
    public function removeItem(int $cartId, int $cartItemId): array
    {
        $sql = "
            DELETE FROM kj_cart_items
            WHERE id = :item_id
            AND cart_id = :cart_id
        ";

        // Deadlocks (1213) are transient under concurrent writes, so
        // retry a bounded number of times. Any other database error
        // is logged and reported without exposing details.
        $maxAttempts = 3;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $statement = $this->connection->prepare($sql);
                $statement->execute([
                    'item_id' => $cartItemId,
                    'cart_id' => $cartId,
                ]);

                if ($statement->rowCount() === 0) {
                    return [
                        'success' => false,
                        'message' => 'Cart item not found.',
                    ];
                }

                return [
                    'success' => true,
                    'message' => 'Item removed from your cart.',
                ];
            } catch (PDOException $error) {
                $isDeadlock = ($error->errorInfo[1] ?? null) === 1213;
                $canRetry = $isDeadlock && $attempt < $maxAttempts;

                if (!$canRetry) {
                    error_log($error->getMessage());

                    return [
                        'success' => false,
                        'message' => 'Could not remove the item. Please try again.',
                    ];
                }

                usleep(random_int(10000, 50000) * $attempt);
            }
        }

        return [
            'success' => false,
            'message' => 'Could not remove the item. Please try again.',
        ];
    }

    // Total number of items (sum of quantities) in the cart.
    // Only counts items that are actually visible in the cart:
    // both the variant and its product must be active.
    public function getCartCount(int $cartId): int
    {
        $sql = "
            SELECT COALESCE(SUM(ci.quantity), 0) AS total
            FROM kj_cart_items ci

            JOIN kj_product_variants v
                ON v.id = ci.variant_id

            JOIN kj_products p
                ON p.id = v.product_id

            WHERE ci.cart_id = :cart_id
            AND v.is_active = 1
            AND p.is_active = 1
        ";

        $statement = $this->connection->prepare($sql);
        $statement->execute(['cart_id' => $cartId]);

        return (int) $statement->fetchColumn();
    }

    // Cart total based on current database prices.
    public function getCartTotal(int $cartId): float
    {
        $sql = "
            SELECT COALESCE(SUM(ci.quantity * v.price), 0) AS total
            FROM kj_cart_items ci

            JOIN kj_product_variants v
                ON v.id = ci.variant_id

            JOIN kj_products p
                ON p.id = v.product_id
                AND p.is_active = 1

            WHERE ci.cart_id = :cart_id
            AND v.is_active = 1
        ";

        $statement = $this->connection->prepare($sql);
        $statement->execute(['cart_id' => $cartId]);

        return (float) $statement->fetchColumn();
    }
}
