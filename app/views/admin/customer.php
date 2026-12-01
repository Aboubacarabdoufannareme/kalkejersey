<section class="checkout-section section-container">

    <div class="section-heading">
        <span class="section-label">CUSTOMER PROFILE</span>
        <h1><?= htmlspecialchars($customer['full_name']) ?></h1>
    </div>

    <?php foreach ($flashMessages as $flash): ?>
        <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>"
             role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endforeach; ?>

    <div class="checkout-summary">
        <h3>Account Details</h3>
        <div class="cart-table">
            <div class="cart-row">
                <div class="cart-col cart-col-product">Email</div>
                <div class="cart-col cart-col-subtotal"><?= htmlspecialchars($customer['email']) ?></div>
            </div>
            <div class="cart-row">
                <div class="cart-col cart-col-product">Phone</div>
                <div class="cart-col cart-col-subtotal"><?= htmlspecialchars((string) ($customer['phone'] ?? '—')) ?></div>
            </div>
            <div class="cart-row">
                <div class="cart-col cart-col-product">Status</div>
                <div class="cart-col cart-col-subtotal">
                    <span class="status-badge status-<?= $customer['is_active'] ? 'delivered' : 'cancelled' ?>">
                        <?= $customer['is_active'] ? 'Active' : 'Inactive' ?>
                    </span>
                </div>
            </div>
            <div class="cart-row">
                <div class="cart-col cart-col-product">Registered</div>
                <div class="cart-col cart-col-subtotal"><?= htmlspecialchars($customer['created_at']) ?></div>
            </div>
        </div>

        <div class="checkout-actions" style="margin-top:15px;">
            <?php if ($customer['is_active']): ?>
                <form method="post" action="customer.php?id=<?= (int) $customer['id'] ?>"
                      onsubmit="return confirm('Deactivate this customer account? They will be logged out and unable to sign in. Order history is preserved.');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="customer_id" value="<?= (int) $customer['id'] ?>">
                    <input type="hidden" name="toggle_active" value="deactivate">
                    <button type="submit" class="btn btn-light">Deactivate Account</button>
                </form>
            <?php else: ?>
                <form method="post" action="customer.php?id=<?= (int) $customer['id'] ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="customer_id" value="<?= (int) $customer['id'] ?>">
                    <input type="hidden" name="toggle_active" value="activate">
                    <button type="submit" class="btn btn-primary">Reactivate Account</button>
                </form>
            <?php endif; ?>
            <a href="customers.php" class="btn btn-light">Back to Customers</a>
        </div>
    </div>

    <h2 style="margin: 30px 0 10px;">Order History (<?= (int) $totalOrders ?>)</h2>
    <?php if ($orders === []): ?>
        <div class="empty-products">
            <div class="empty-icon">📦</div>
            <h3>No orders yet</h3>
        </div>
    <?php else: ?>
        <div class="cart-table admin-orders-table">
            <div class="cart-row cart-header">
                <div class="cart-col cart-col-order">Order</div>
                <div class="cart-col cart-col-date">Date</div>
                <div class="cart-col cart-col-subtotal">Total</div>
                <div class="cart-col cart-col-version">Order Status</div>
                <div class="cart-col cart-col-size">Payment</div>
            </div>
            <?php foreach ($orders as $o): ?>
                <div class="cart-row">
                    <div class="cart-col cart-col-order">
                        <a href="order.php?id=<?= (int) $o['id'] ?>"><?= htmlspecialchars($o['order_number']) ?></a>
                        <br><small><?= (int) $o['item_count'] ?> item(s)</small>
                    </div>
                    <div class="cart-col cart-col-date"><?= htmlspecialchars(substr((string) $o['created_at'], 0, 10)) ?></div>
                    <div class="cart-col cart-col-subtotal">GHS <?= number_format((float) $o['total_amount'], 2) ?></div>
                    <div class="cart-col cart-col-version">
                        <span class="status-badge status-<?= htmlspecialchars($o['order_status']) ?>">
                            <?= htmlspecialchars(ucfirst($o['order_status'])) ?>
                        </span>
                    </div>
                    <div class="cart-col cart-col-size">
                        <span class="status-badge status-<?= htmlspecialchars($o['payment_status']) ?>">
                            <?= htmlspecialchars(ucfirst($o['payment_status'])) ?>
                        </span>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <?php if ($orderPages > 1): ?>
            <div class="pagination">
                <?php if ($orderPage > 1): ?>
                    <a class="btn btn-light" href="customer.php?id=<?= (int) $customer['id'] ?>&orders_page=<?= $orderPage - 1 ?>">&larr; Previous</a>
                <?php endif; ?>
                <span class="pagination-info">Page <?= $orderPage ?> / <?= $orderPages ?></span>
                <?php if ($orderPage < $orderPages): ?>
                    <a class="btn btn-light" href="customer.php?id=<?= (int) $customer['id'] ?>&orders_page=<?= $orderPage + 1 ?>">Next &rarr;</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>

</section>
