<section class="checkout-section section-container">

    <div class="section-heading">
        <span class="section-label">STOCK</span>
        <h1>Inventory</h1>
    </div>

    <?php foreach ($flashMessages as $flash): ?>
        <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>"
             role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endforeach; ?>

    <div class="admin-stats-grid">
        <div class="admin-stat-card">
            <span class="admin-stat-value"><?= (int) $stats['total_variants'] ?></span>
            <span class="admin-stat-label">Active Variants</span>
        </div>
        <div class="admin-stat-card">
            <span class="admin-stat-value"><?= (int) $stats['total_units'] ?></span>
            <span class="admin-stat-label">Units in Stock</span>
        </div>
        <div class="admin-stat-card">
            <span class="admin-stat-value"><?= (int) $stats['low_stock'] ?></span>
            <span class="admin-stat-label">Low Stock</span>
        </div>
        <div class="admin-stat-card">
            <span class="admin-stat-value"><?= (int) $stats['out_of_stock'] ?></span>
            <span class="admin-stat-label">Out of Stock</span>
        </div>
    </div>

    <form method="get" action="inventory.php" class="checkout-form admin-filters">
        <div class="checkout-field-row">
            <div class="checkout-field">
                <label for="search">Search</label>
                <input type="text" id="search" name="search" maxlength="100"
                       placeholder="Product name, SKU or size"
                       value="<?= htmlspecialchars($filters['search']) ?>">
            </div>
            <div class="checkout-field">
                <label for="product_id">Product</label>
                <select id="product_id" name="product_id">
                    <option value="0">All Products</option>
                    <?php foreach ($products as $p): ?>
                        <option value="<?= (int) $p['id'] ?>"
                            <?= $filters['product_id'] === (int) $p['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($p['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="checkout-field">
                <label for="stock">Stock Level</label>
                <select id="stock" name="stock">
                    <option value="" <?= $filters['stock'] === '' ? 'selected' : '' ?>>All Levels</option>
                    <option value="in" <?= $filters['stock'] === 'in' ? 'selected' : '' ?>>In Stock</option>
                    <option value="low" <?= $filters['stock'] === 'low' ? 'selected' : '' ?>>Low Stock</option>
                    <option value="out" <?= $filters['stock'] === 'out' ? 'selected' : '' ?>>Out of Stock</option>
                </select>
            </div>
        </div>
        <div class="checkout-actions">
            <button type="submit" class="btn btn-primary">Filter</button>
            <a href="inventory.php" class="btn btn-light">Reset</a>
        </div>
    </form>

    <?php if ($variants === []): ?>
        <div class="empty-products">
            <div class="empty-icon">📦</div>
            <h3>No variants found</h3>
        </div>
    <?php else: ?>
        <div class="cart-table admin-orders-table">
            <div class="cart-row cart-header">
                <div class="cart-col cart-col-product">Product / Variant</div>
                <div class="cart-col cart-col-date">Price</div>
                <div class="cart-col cart-col-version">Stock</div>
                <div class="cart-col cart-col-size">Status</div>
                <div class="cart-col cart-col-order">Adjust</div>
            </div>
            <?php foreach ($variants as $v): ?>
                <?php
                $isOut = (int) $v['stock_quantity'] === 0;
                $isLow = !$isOut && (int) $v['stock_quantity'] <= (int) $v['low_stock_threshold'];
                ?>
                <div class="cart-row">
                    <div class="cart-col cart-col-product">
                        <?= htmlspecialchars($v['product_name']) ?><br>
                        <small><?= htmlspecialchars(ucfirst($v['version'])) ?> / <?= htmlspecialchars($v['size']) ?>
                            — <?= htmlspecialchars($v['sku']) ?></small>
                    </div>
                    <div class="cart-col cart-col-date">GHS <?= number_format((float) $v['price'], 2) ?></div>
                    <div class="cart-col cart-col-version"><strong><?= (int) $v['stock_quantity'] ?></strong></div>
                    <div class="cart-col cart-col-size">
                        <?php if ($isOut): ?>
                            <span class="status-badge status-cancelled">Out</span>
                        <?php elseif ($isLow): ?>
                            <span class="status-badge status-pending">Low</span>
                        <?php else: ?>
                            <span class="status-badge status-delivered">OK</span>
                        <?php endif; ?>
                        <?php if (!(int) $v['variant_active'] || !(int) $v['product_active']): ?>
                            <span class="status-badge status-failed">Inactive</span>
                        <?php endif; ?>
                    </div>
                    <div class="cart-col cart-col-order">
                        <form method="post" action="inventory.php" class="admin-inline-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="adjust_stock" value="1">
                            <input type="hidden" name="variant_id" value="<?= (int) $v['id'] ?>">
                            <input type="number" name="new_quantity" min="0" max="4294967295"
                                   value="<?= (int) $v['stock_quantity'] ?>"
                                   aria-label="New stock quantity for <?= htmlspecialchars($v['product_name'] . ' ' . $v['version'] . ' ' . $v['size']) ?>"
                                   style="width:80px;">
                            <input type="text" name="reason" maxlength="255" required
                                   placeholder="Reason"
                                   aria-label="Reason for stock adjustment"
                                   style="width:140px;">
                            <button type="submit" class="btn btn-light btn-small">Set</button>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <p class="checkout-shipping-note">
            <?= (int) $totalVariants ?> variant<?= $totalVariants === 1 ? '' : 's' ?>
            — page <?= (int) $page ?> of <?= (int) $totalPages ?>
        </p>

        <?php if ($totalPages > 1): ?>
            <div class="pagination">
                <?php
                $baseParams = array_filter([
                    'search' => $filters['search'],
                    'product_id' => $filters['product_id'] > 0 ? $filters['product_id'] : null,
                    'stock' => $filters['stock'] !== '' ? $filters['stock'] : null,
                    'per_page' => $perPage !== 20 ? $perPage : null,
                ]);
                ?>
                <?php if ($page > 1): ?>
                    <a class="btn btn-light" href="inventory.php?<?= htmlspecialchars(http_build_query($baseParams + ['page' => $page - 1])) ?>">&larr; Previous</a>
                <?php endif; ?>
                <span class="pagination-info">Page <?= (int) $page ?> / <?= (int) $totalPages ?></span>
                <?php if ($page < $totalPages): ?>
                    <a class="btn btn-light" href="inventory.php?<?= htmlspecialchars(http_build_query($baseParams + ['page' => $page + 1])) ?>">Next &rarr;</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>

    <h2 id="movements" style="margin: 35px 0 10px;">Recent Stock Movements</h2>
    <?php if ($movements === []): ?>
        <p class="checkout-shipping-note">No stock movements recorded yet.</p>
    <?php else: ?>
        <div class="cart-table">
            <div class="cart-row cart-header">
                <div class="cart-col cart-col-order">When</div>
                <div class="cart-col cart-col-product">Variant</div>
                <div class="cart-col cart-col-version">Change</div>
                <div class="cart-col cart-col-date">Stock</div>
                <div class="cart-col cart-col-size">Type / Reason</div>
            </div>
            <?php foreach ($movements as $m): ?>
                <div class="cart-row">
                    <div class="cart-col cart-col-order"><small><?= htmlspecialchars($m['created_at']) ?></small></div>
                    <div class="cart-col cart-col-product">
                        <?= htmlspecialchars($m['product_name']) ?> —
                        <?= htmlspecialchars(ucfirst($m['version'])) ?>/<?= htmlspecialchars($m['size']) ?>
                    </div>
                    <div class="cart-col cart-col-version">
                        <strong><?= (int) $m['quantity_change'] >= 0 ? '+' : '' ?><?= (int) $m['quantity_change'] ?></strong>
                    </div>
                    <div class="cart-col cart-col-date">
                        <?= (int) $m['previous_quantity'] ?> → <?= (int) $m['new_quantity'] ?>
                    </div>
                    <div class="cart-col cart-col-size">
                        <?= htmlspecialchars(ucfirst(str_replace('_', ' ', $m['movement_type']))) ?><br>
                        <small><?= htmlspecialchars((string) $m['reason']) ?></small>
                        <?php if ($m['admin_name']): ?><br><small>by <?= htmlspecialchars($m['admin_name']) ?></small><?php endif; ?>
                        <?php if ($m['order_number']): ?><br><small>Order <?= htmlspecialchars($m['order_number']) ?></small><?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <?php if ($movementPages > 1): ?>
            <div class="pagination">
                <?php if ($movePage > 1): ?>
                    <a class="btn btn-light" href="inventory.php?movements_page=<?= $movePage - 1 ?>#movements">&larr; Newer</a>
                <?php endif; ?>
                <span class="pagination-info">Movements page <?= $movePage ?> / <?= $movementPages ?></span>
                <?php if ($movePage < $movementPages): ?>
                    <a class="btn btn-light" href="inventory.php?movements_page=<?= $movePage + 1 ?>#movements">Older &rarr;</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>

</section>
