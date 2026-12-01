<section class="checkout-section section-container">

    <div class="section-heading">
        <span class="section-label">ADMIN DASHBOARD</span>
        <h2>Welcome, <?= htmlspecialchars($admin['full_name']) ?></h2>
    </div>

    <?php foreach ($flashMessages as $flash): ?>
        <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endforeach; ?>

    <div class="admin-stats-grid">
        <a class="admin-stat-card" href="orders.php">
            <span class="admin-stat-value"><?= (int) $summary['total_orders'] ?></span>
            <span class="admin-stat-label">Total Orders</span>
        </a>
        <a class="admin-stat-card" href="orders.php">
            <span class="admin-stat-value"><?= (int) $summary['today_orders'] ?></span>
            <span class="admin-stat-label">Today's Orders</span>
        </a>
        <a class="admin-stat-card" href="orders.php?order_status=pending">
            <span class="admin-stat-value"><?= (int) $summary['pending_orders'] ?></span>
            <span class="admin-stat-label">Pending Orders</span>
        </a>
        <a class="admin-stat-card" href="orders.php?order_status=delivered">
            <span class="admin-stat-value"><?= (int) $summary['completed_orders'] ?></span>
            <span class="admin-stat-label">Completed Orders</span>
        </a>
        <a class="admin-stat-card" href="reports.php">
            <span class="admin-stat-value">GHS <?= number_format($todayRevenue['paid_revenue'], 2) ?></span>
            <span class="admin-stat-label">Revenue Today (paid)</span>
        </a>
        <a class="admin-stat-card" href="orders.php">
            <span class="admin-stat-value"><?= count($pendingPayments) > 0 ? count($pendingPayments) . '+' : '0' ?></span>
            <span class="admin-stat-label">Payments Awaiting Verification</span>
        </a>
        <a class="admin-stat-card" href="customers.php">
            <span class="admin-stat-value"><?= (int) $summary['total_customers'] ?></span>
            <span class="admin-stat-label">Customers</span>
        </a>
        <a class="admin-stat-card" href="products.php">
            <span class="admin-stat-value"><?= (int) $summary['active_products'] ?></span>
            <span class="admin-stat-label">Active Products</span>
        </a>
        <a class="admin-stat-card" href="inventory.php">
            <span class="admin-stat-value"><?= (int) $summary['low_stock_variants'] ?></span>
            <span class="admin-stat-label">Low-Stock Variants</span>
        </a>
        <a class="admin-stat-card" href="inventory.php?stock=out">
            <span class="admin-stat-value"><?= (int) $summary['out_of_stock_variants'] ?></span>
            <span class="admin-stat-label">Out of Stock</span>
        </a>
        <a class="admin-stat-card" href="custom-requests.php">
            <span class="admin-stat-value"><?= (int) $summary['new_custom_requests'] ?></span>
            <span class="admin-stat-label">New Custom Requests</span>
        </a>
    </div>

    <div class="checkout-summary">
        <h3>Needs Attention</h3>

        <h4 style="margin: 15px 0 8px;">Pending Payments</h4>
        <?php if ($pendingPayments === []): ?>
            <p class="checkout-shipping-note">No payments awaiting verification.</p>
        <?php else: ?>
            <div class="cart-table">
                <?php foreach ($pendingPayments as $p): ?>
                    <div class="cart-row">
                        <div class="cart-col cart-col-order">
                            <a href="order.php?id=<?= (int) $p['order_id'] ?>">
                                <?= htmlspecialchars($p['order_number']) ?>
                            </a>
                        </div>
                        <div class="cart-col cart-col-subtotal">
                            GHS <?= number_format((float) $p['amount'], 2) ?>
                        </div>
                        <div class="cart-col cart-col-date">
                            <?= htmlspecialchars(ucfirst(str_replace('_', ' ', $p['payment_method']))) ?><br>
                            <small><?= htmlspecialchars($p['created_at']) ?></small>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($lowStock !== [] || $outOfStock !== []): ?>
            <h4 style="margin: 20px 0 8px;">Inventory Alerts</h4>
            <div class="cart-table">
                <?php foreach (array_merge($lowStock, $outOfStock) as $v): ?>
                    <div class="cart-row">
                        <div class="cart-col cart-col-product">
                            <?= htmlspecialchars($v['product_name']) ?> —
                            <?= htmlspecialchars(ucfirst($v['version'])) ?> / <?= htmlspecialchars($v['size']) ?>
                        </div>
                        <div class="cart-col cart-col-subtotal">
                            <?php if ((int) $v['stock_quantity'] === 0): ?>
                                <span class="status-badge status-cancelled">Out of stock</span>
                            <?php else: ?>
                                <span class="status-badge status-pending">
                                    <?= (int) $v['stock_quantity'] ?> left
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <p><a href="inventory.php">Open inventory manager &rarr;</a></p>
        <?php endif; ?>

        <p class="checkout-shipping-note" style="margin-top:20px;">
            <a href="reports.php">View full business reports &rarr;</a>
        </p>
    </div>

</section>
