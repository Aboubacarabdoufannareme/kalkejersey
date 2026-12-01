<section class="checkout-section section-container">

    <div class="section-heading">
        <span class="section-label">MY ACCOUNT</span>
        <h2>My Orders</h2>
        <p>
            <a href="index.php">&larr; Back to Dashboard</a>
        </p>
    </div>

    <?php foreach ($flashMessages as $flash): ?>
        <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endforeach; ?>

    <?php if (empty($orders)): ?>

        <div class="empty-products">
            <div class="empty-icon" aria-hidden="true">📦</div>
            <h3>No orders yet</h3>
            <p>When you place an order while logged in, it will appear
               here.</p>
            <a href="../shop.php" class="btn btn-primary">Start Shopping</a>
        </div>

    <?php else: ?>

        <p class="catalog-results-count">
            <?= (int) $totalOrders ?> order<?= $totalOrders === 1 ? '' : 's' ?>
            <?= $totalPages > 1 ? ' — page ' . (int) $page . ' of ' . (int) $totalPages : '' ?>
        </p>

        <div class="cart-table">
            <div class="cart-row cart-header">
                <div class="cart-col cart-col-product">Order</div>
                <div class="cart-col cart-col-date">Date</div>
                <div class="cart-col cart-col-version">Status</div>
                <div class="cart-col cart-col-size">Payment</div>
                <div class="cart-col cart-col-subtotal">Total</div>
                <div class="cart-col cart-col-actions"></div>
            </div>

            <?php foreach ($orders as $order): ?>
                <div class="cart-row">
                    <div class="cart-col cart-col-product">
                        <span class="cart-product-name">
                            <?= htmlspecialchars($order['order_number']) ?>
                        </span>
                    </div>
                    <div class="cart-col cart-col-date">
                        <?= htmlspecialchars($order['created_at']) ?>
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
                    </div>
                    <div class="cart-col cart-col-subtotal">
                        <?= htmlspecialchars($order['currency']) ?>
                        <?= number_format((float) $order['total_amount'], 2) ?>
                    </div>
                    <div class="cart-col cart-col-actions">
                        <a
                            href="order.php?id=<?= (int) $order['id'] ?>"
                            class="btn btn-light btn-small">
                            View
                        </a>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <?php if ($totalPages > 1): ?>
            <div class="pagination">
                <?php if ($page > 1): ?>
                    <a
                        class="btn btn-light"
                        href="orders.php?page=<?= (int) ($page - 1) ?>">
                        &larr; Previous
                    </a>
                <?php endif; ?>

                <span class="pagination-info">
                    Page <?= (int) $page ?> / <?= (int) $totalPages ?>
                </span>

                <?php if ($page < $totalPages): ?>
                    <a
                        class="btn btn-light"
                        href="orders.php?page=<?= (int) ($page + 1) ?>">
                        Next &rarr;
                    </a>
                <?php endif; ?>
            </div>
        <?php endif; ?>

    <?php endif; ?>

</section>
