<section class="checkout-section section-container">

    <div class="section-heading">
        <span class="section-label">REPORTING</span>
        <h1>Business Reports</h1>
    </div>

    <?php foreach ($flashMessages as $flash): ?>
        <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>"
             role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endforeach; ?>

    <form method="get" action="reports.php" class="checkout-form admin-filters">
        <div class="checkout-field-row">
            <div class="checkout-field">
                <label for="range">Period</label>
                <select id="range" name="range">
                    <?php foreach ($rangeLabels as $key => $label): ?>
                        <option value="<?= $key ?>" <?= $range[0] === $key ? 'selected' : '' ?>>
                            <?= htmlspecialchars($label) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php if ($range[0] === 'custom'): ?>
                <div class="checkout-field">
                    <label for="from">From</label>
                    <input type="date" id="from" name="from" value="<?= htmlspecialchars($range[1]) ?>">
                </div>
                <div class="checkout-field">
                    <label for="to">To</label>
                    <input type="date" id="to" name="to" value="<?= htmlspecialchars($range[2]) ?>">
                </div>
            <?php endif; ?>
        </div>
        <div class="checkout-actions">
            <button type="submit" class="btn btn-primary">Apply</button>
        </div>
    </form>

    <p class="checkout-shipping-note">
        Showing <?= htmlspecialchars($rangeLabels[$range[0]]) ?>:
        <?= htmlspecialchars($range[1]) ?> to <?= htmlspecialchars($range[2]) ?>
    </p>

    <h2 style="margin: 20px 0 10px;">Revenue &amp; Payments</h2>
    <div class="admin-stats-grid">
        <div class="admin-stat-card">
            <span class="admin-stat-value">GHS <?= number_format($revenue['paid_revenue'], 2) ?></span>
            <span class="admin-stat-label">Paid Revenue</span>
        </div>
        <div class="admin-stat-card">
            <span class="admin-stat-value">GHS <?= number_format($revenue['net_revenue'], 2) ?></span>
            <span class="admin-stat-label">Net Revenue (after refunds)</span>
        </div>
        <div class="admin-stat-card">
            <span class="admin-stat-value">GHS <?= number_format($revenue['pending_payments'], 2) ?></span>
            <span class="admin-stat-label">Pending Payments</span>
        </div>
        <div class="admin-stat-card">
            <span class="admin-stat-value">GHS <?= number_format($revenue['failed_payments'], 2) ?></span>
            <span class="admin-stat-label">Failed Payments</span>
        </div>
        <div class="admin-stat-card">
            <span class="admin-stat-value">GHS <?= number_format($revenue['refunded_amount'], 2) ?></span>
            <span class="admin-stat-label">Refunded</span>
        </div>
    </div>
    <p class="checkout-shipping-note">
        Revenue counts only payments marked <strong>successful</strong> on non-cancelled orders.
        Pending and failed payments are excluded. Partial refunds reduce net revenue by the
        refunded amount; once refunds cover the full payment, the payment is marked
        <em>refunded</em> and drops out of paid revenue entirely.
    </p>

    <h2 style="margin: 30px 0 10px;">Orders by Status</h2>
    <?php if ($ordersByStatus === []): ?>
        <p class="checkout-shipping-note">No orders in this period.</p>
    <?php else: ?>
        <div class="cart-table">
            <div class="cart-row cart-header">
                <div class="cart-col cart-col-order">Status</div>
                <div class="cart-col cart-col-date">Orders</div>
                <div class="cart-col cart-col-subtotal">Order Value</div>
            </div>
            <?php foreach ($ordersByStatus as $row): ?>
                <div class="cart-row">
                    <div class="cart-col cart-col-order">
                        <span class="status-badge status-<?= htmlspecialchars($row['order_status']) ?>">
                            <?= htmlspecialchars(ucfirst($row['order_status'])) ?>
                        </span>
                    </div>
                    <div class="cart-col cart-col-date"><?= (int) $row['cnt'] ?></div>
                    <div class="cart-col cart-col-subtotal">GHS <?= number_format((float) $row['total'], 2) ?></div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <h2 style="margin: 30px 0 10px;">Daily Orders</h2>
    <?php if ($ordersByDay === []): ?>
        <p class="checkout-shipping-note">No orders in this period.</p>
    <?php else: ?>
        <div class="cart-table">
            <div class="cart-row cart-header">
                <div class="cart-col cart-col-order">Date</div>
                <div class="cart-col cart-col-date">Orders</div>
                <div class="cart-col cart-col-subtotal">Order Value</div>
            </div>
            <?php foreach ($ordersByDay as $row): ?>
                <div class="cart-row">
                    <div class="cart-col cart-col-order"><?= htmlspecialchars($row['day']) ?></div>
                    <div class="cart-col cart-col-date"><?= (int) $row['orders'] ?></div>
                    <div class="cart-col cart-col-subtotal">GHS <?= number_format((float) $row['revenue'], 2) ?></div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <h2 style="margin: 30px 0 10px;">Payment Status Breakdown</h2>
    <?php if ($paymentBreakdown === []): ?>
        <p class="checkout-shipping-note">No orders in this period.</p>
    <?php else: ?>
        <div class="cart-table">
            <div class="cart-row cart-header">
                <div class="cart-col cart-col-order">Payment Status</div>
                <div class="cart-col cart-col-date">Orders</div>
                <div class="cart-col cart-col-subtotal">Order Value</div>
            </div>
            <?php foreach ($paymentBreakdown as $row): ?>
                <div class="cart-row">
                    <div class="cart-col cart-col-order">
                        <span class="status-badge status-<?= htmlspecialchars($row['payment_status']) ?>">
                            <?= htmlspecialchars(ucfirst($row['payment_status'])) ?>
                        </span>
                    </div>
                    <div class="cart-col cart-col-date"><?= (int) $row['cnt'] ?></div>
                    <div class="cart-col cart-col-subtotal">GHS <?= number_format((float) $row['total'], 2) ?></div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <h2 style="margin: 30px 0 10px;">Best-Selling Products</h2>
    <?php if ($bestSellers === []): ?>
        <p class="checkout-shipping-note">No sales in this period.</p>
    <?php else: ?>
        <div class="cart-table">
            <div class="cart-row cart-header">
                <div class="cart-col cart-col-product">Product</div>
                <div class="cart-col cart-col-version">Version</div>
                <div class="cart-col cart-col-size">Size</div>
                <div class="cart-col cart-col-date">Units</div>
                <div class="cart-col cart-col-subtotal">Revenue</div>
            </div>
            <?php foreach ($bestSellers as $row): ?>
                <div class="cart-row">
                    <div class="cart-col cart-col-product"><?= htmlspecialchars($row['product_name']) ?></div>
                    <div class="cart-col cart-col-version"><?= htmlspecialchars(ucfirst($row['version'])) ?></div>
                    <div class="cart-col cart-col-size"><?= htmlspecialchars($row['size']) ?></div>
                    <div class="cart-col cart-col-date"><?= (int) $row['units'] ?></div>
                    <div class="cart-col cart-col-subtotal">GHS <?= number_format((float) $row['revenue'], 2) ?></div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <h2 style="margin: 30px 0 10px;">Export</h2>
    <div class="checkout-actions" style="flex-wrap:wrap;gap:10px;">
        <?php
        $exportParams = [
            'range' => $range[0],
            'from' => $range[1],
            'to' => $range[2],
        ];
        $exports = [
            'orders' => 'Orders CSV',
            'payments' => 'Payments CSV',
            'refunds' => 'Refunds CSV',
            'products' => 'Best Sellers CSV',
        ];
        foreach ($exports as $type => $label):
        ?>
            <a class="btn btn-light"
               href="reports.php?<?= htmlspecialchars(http_build_query($exportParams + ['export' => $type])) ?>">
                <?= $label ?>
            </a>
        <?php endforeach; ?>
    </div>

</section>
