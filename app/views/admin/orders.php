<section class="checkout-section section-container">

    <div class="section-heading">
        <span class="section-label">ORDER MANAGEMENT</span>
        <h2>Orders</h2>
    </div>

    <?php foreach ($flashMessages as $flash): ?>
        <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endforeach; ?>

    <!-- FILTERS -->
    <form method="get" action="orders.php" class="checkout-form admin-filters">
        <div class="checkout-field-row">
            <div class="checkout-field">
                <label for="search">Search</label>
                <input
                    type="text"
                    id="search"
                    name="search"
                    maxlength="100"
                    placeholder="Order number, name, email or phone"
                    value="<?= htmlspecialchars($filters['search']) ?>">
            </div>

            <div class="checkout-field">
                <label for="order_status">Order Status</label>
                <select id="order_status" name="order_status">
                    <?php foreach ($orderStatusOptions as $value => $label): ?>
                        <option
                            value="<?= htmlspecialchars($value) ?>"
                            <?= $filters['order_status'] === $value ? 'selected' : '' ?>>
                            <?= htmlspecialchars($label) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="checkout-field">
                <label for="payment_status">Payment Status</label>
                <select id="payment_status" name="payment_status">
                    <?php foreach ($paymentStatusOptions as $value => $label): ?>
                        <option
                            value="<?= htmlspecialchars($value) ?>"
                            <?= $filters['payment_status'] === $value ? 'selected' : '' ?>>
                            <?= htmlspecialchars($label) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="checkout-actions">
            <button type="submit" class="btn btn-primary">Filter</button>
            <a href="orders.php" class="btn btn-light">Reset</a>
        </div>
    </form>

    <!-- ORDERS TABLE -->
    <?php if (empty($orders)): ?>
        <div class="empty-products">
            <div class="empty-icon">📦</div>
            <h3>No orders found</h3>
            <p>Orders will appear here once customers complete checkout.</p>
        </div>
    <?php else: ?>
        <div class="cart-table admin-orders-table">
            <div class="cart-row cart-header">
                <div class="cart-col cart-col-order">Order</div>
                <div class="cart-col cart-col-product">Customer</div>
                <div class="cart-col cart-col-date">Date</div>
                <div class="cart-col cart-col-subtotal">Total</div>
                <div class="cart-col cart-col-version">Order Status</div>
                <div class="cart-col cart-col-size">Payment</div>
            </div>

            <?php foreach ($orders as $order): ?>
                <div class="cart-row">
                    <div class="cart-col cart-col-order">
                        <a href="order.php?id=<?= (int) $order['id'] ?>">
                            <?= htmlspecialchars($order['order_number']) ?>
                        </a>
                    </div>
                    <div class="cart-col cart-col-product">
                        <span class="cart-product-name">
                            <?= htmlspecialchars($order['customer_name']) ?>
                        </span>
                        <br>
                        <small>
                            <?= htmlspecialchars($order['customer_email']) ?><br>
                            <?= htmlspecialchars($order['customer_phone']) ?>
                        </small>
                    </div>
                    <div class="cart-col cart-col-date">
                        <?= htmlspecialchars($order['created_at']) ?>
                    </div>
                    <div class="cart-col cart-col-subtotal">
                        <?= htmlspecialchars($order['currency']) ?>
                        <?= number_format((float) $order['total_amount'], 2) ?>
                    </div>
                    <div class="cart-col cart-col-version">
                        <span class="status-badge status-<?= htmlspecialchars($order['order_status']) ?>">
                            <?= htmlspecialchars(ucfirst($order['order_status'])) ?>
                        </span>
                    </div>
                    <div class="cart-col cart-col-size">
                        <span class="status-badge pay-<?= htmlspecialchars($order['payment_status']) ?>">
                            <?= htmlspecialchars(ucfirst($order['payment_status'])) ?>
                        </span>
                        <br>
                        <a
                            class="btn btn-light btn-small"
                            href="order.php?id=<?= (int) $order['id'] ?>"
                            aria-label="View order <?= htmlspecialchars($order['order_number']) ?>">View</a>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <p class="checkout-shipping-note">
            <?= (int) $totalOrders ?> order<?= $totalOrders === 1 ? '' : 's' ?> found
            — page <?= (int) $page ?> of <?= (int) $totalPages ?>
        </p>

        <!-- PAGINATION -->
        <?php if ($totalPages > 1): ?>
            <div class="pagination">
                <?php
                $baseParams = array_filter([
                    'search' => $filters['search'],
                    'order_status' => $filters['order_status'],
                    'payment_status' => $filters['payment_status'],
                    'per_page' => $perPage !== 20 ? $perPage : null,
                ]);
                ?>

                <?php if ($page > 1): ?>
                    <a
                        class="btn btn-light"
                        href="orders.php?<?= htmlspecialchars(http_build_query($baseParams + ['page' => $page - 1])) ?>">
                        &larr; Previous
                    </a>
                <?php endif; ?>

                <span class="pagination-info">
                    Page <?= (int) $page ?> / <?= (int) $totalPages ?>
                </span>

                <?php if ($page < $totalPages): ?>
                    <a
                        class="btn btn-light"
                        href="orders.php?<?= htmlspecialchars(http_build_query($baseParams + ['page' => $page + 1])) ?>">
                        Next &rarr;
                    </a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>

</section>
