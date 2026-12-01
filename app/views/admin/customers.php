<section class="checkout-section section-container">

    <div class="section-heading">
        <span class="section-label">CUSTOMERS</span>
        <h1>Customer Accounts</h1>
    </div>

    <?php foreach ($flashMessages as $flash): ?>
        <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>"
             role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endforeach; ?>

    <form method="get" action="customers.php" class="checkout-form admin-filters">
        <div class="checkout-field-row">
            <div class="checkout-field">
                <label for="search">Search</label>
                <input type="text" id="search" name="search" maxlength="100"
                       placeholder="Name, email or phone"
                       value="<?= htmlspecialchars($filters['search']) ?>">
            </div>
            <div class="checkout-field">
                <label for="status">Status</label>
                <select id="status" name="status">
                    <option value="" <?= $filters['status'] === '' ? 'selected' : '' ?>>All Statuses</option>
                    <option value="active" <?= $filters['status'] === 'active' ? 'selected' : '' ?>>Active</option>
                    <option value="inactive" <?= $filters['status'] === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                </select>
            </div>
        </div>
        <div class="checkout-actions">
            <button type="submit" class="btn btn-primary">Filter</button>
            <a href="customers.php" class="btn btn-light">Reset</a>
        </div>
    </form>

    <?php if ($customers === []): ?>
        <div class="empty-products">
            <div class="empty-icon">👤</div>
            <h3>No customers found</h3>
        </div>
    <?php else: ?>
        <div class="cart-table admin-orders-table">
            <div class="cart-row cart-header">
                <div class="cart-col cart-col-order">Customer</div>
                <div class="cart-col cart-col-product">Contact</div>
                <div class="cart-col cart-col-date">Joined</div>
                <div class="cart-col cart-col-version">Orders</div>
                <div class="cart-col cart-col-subtotal">Total Spent</div>
                <div class="cart-col cart-col-size">Status</div>
            </div>
            <?php foreach ($customers as $c): ?>
                <div class="cart-row">
                    <div class="cart-col cart-col-order">
                        <a href="customer.php?id=<?= (int) $c['id'] ?>">
                            <?= htmlspecialchars($c['full_name']) ?>
                        </a>
                    </div>
                    <div class="cart-col cart-col-product">
                        <?= htmlspecialchars($c['email']) ?><br>
                        <small><?= htmlspecialchars((string) ($c['phone'] ?? '')) ?></small>
                    </div>
                    <div class="cart-col cart-col-date"><?= htmlspecialchars(substr((string) $c['created_at'], 0, 10)) ?></div>
                    <div class="cart-col cart-col-version"><?= (int) $c['order_count'] ?></div>
                    <div class="cart-col cart-col-subtotal">GHS <?= number_format((float) $c['total_spent'], 2) ?></div>
                    <div class="cart-col cart-col-size">
                        <span class="status-badge status-<?= $c['is_active'] ? 'delivered' : 'cancelled' ?>">
                            <?= $c['is_active'] ? 'Active' : 'Inactive' ?>
                        </span>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <p class="checkout-shipping-note">
            <?= (int) $totalCustomers ?> customer<?= $totalCustomers === 1 ? '' : 's' ?> found
            — page <?= (int) $page ?> of <?= (int) $totalPages ?>
        </p>

        <?php if ($totalPages > 1): ?>
            <div class="pagination">
                <?php
                $baseParams = array_filter([
                    'search' => $filters['search'],
                    'status' => $filters['status'] !== '' ? $filters['status'] : null,
                    'per_page' => $perPage !== 20 ? $perPage : null,
                ]);
                ?>
                <?php if ($page > 1): ?>
                    <a class="btn btn-light" href="customers.php?<?= htmlspecialchars(http_build_query($baseParams + ['page' => $page - 1])) ?>">&larr; Previous</a>
                <?php endif; ?>
                <span class="pagination-info">Page <?= (int) $page ?> / <?= (int) $totalPages ?></span>
                <?php if ($page < $totalPages): ?>
                    <a class="btn btn-light" href="customers.php?<?= htmlspecialchars(http_build_query($baseParams + ['page' => $page + 1])) ?>">Next &rarr;</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>

</section>
