<section class="checkout-section section-container">

    <div class="section-heading">
        <span class="section-label">CATALOG</span>
        <h1>Products</h1>
    </div>

    <?php foreach ($flashMessages as $flash): ?>
        <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>"
             role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endforeach; ?>

    <div class="checkout-actions" style="margin-bottom: 20px;">
        <a href="product-form.php" class="btn btn-primary">+ Add Product</a>
    </div>

    <form method="get" action="products.php" class="checkout-form admin-filters">
        <div class="checkout-field-row">
            <div class="checkout-field">
                <label for="search">Search</label>
                <input
                    type="text"
                    id="search"
                    name="search"
                    maxlength="100"
                    placeholder="Product name, slug or SKU"
                    value="<?= htmlspecialchars($filters['search']) ?>">
            </div>

            <div class="checkout-field">
                <label for="category_id">Category</label>
                <select id="category_id" name="category_id">
                    <option value="0">All Categories</option>
                    <?php foreach ($categories as $cat): ?>
                        <option
                            value="<?= (int) $cat['id'] ?>"
                            <?= $filters['category_id'] === (int) $cat['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($cat['name']) ?>
                            <?= $cat['is_active'] ? '' : ' (inactive)' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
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
            <a href="products.php" class="btn btn-light">Reset</a>
        </div>
    </form>

    <?php if ($products === []): ?>
        <div class="empty-products">
            <div class="empty-icon">👕</div>
            <h3>No products found</h3>
            <p>Try adjusting your filters, or add a new product.</p>
        </div>
    <?php else: ?>
        <div class="cart-table admin-orders-table">
            <div class="cart-row cart-header">
                <div class="cart-col cart-col-order">Product</div>
                <div class="cart-col cart-col-product">Category</div>
                <div class="cart-col cart-col-date">Variants</div>
                <div class="cart-col cart-col-subtotal">Price</div>
                <div class="cart-col cart-col-version">Status</div>
                <div class="cart-col cart-col-size">Actions</div>
            </div>

            <?php foreach ($products as $product): ?>
                <div class="cart-row">
                    <div class="cart-col cart-col-order">
                        <?php if ($product['primary_image']): ?>
                            <img
                                src="../<?= htmlspecialchars($product['primary_image']) ?>"
                                alt=""
                                style="width:48px;height:48px;object-fit:cover;border-radius:6px;vertical-align:middle;margin-right:10px;">
                        <?php endif; ?>
                        <span class="cart-product-name">
                            <a href="product-form.php?id=<?= (int) $product['id'] ?>">
                                <?= htmlspecialchars($product['name']) ?>
                            </a>
                            <br><small><?= htmlspecialchars($product['slug']) ?></small>
                        </span>
                    </div>
                    <div class="cart-col cart-col-product">
                        <?= htmlspecialchars($product['category_name'] ?? '—') ?>
                    </div>
                    <div class="cart-col cart-col-date">
                        <?= (int) $product['variant_count'] ?> total<br>
                        <small><?= (int) $product['available_variants'] ?> purchasable</small>
                    </div>
                    <div class="cart-col cart-col-subtotal">
                        <?php if ($product['min_price'] !== null): ?>
                            GHS <?= number_format((float) $product['min_price'], 2) ?>+
                        <?php else: ?>
                            —
                        <?php endif; ?>
                    </div>
                    <div class="cart-col cart-col-version">
                        <span class="status-badge status-<?= $product['is_active'] ? 'delivered' : 'cancelled' ?>">
                            <?= $product['is_active'] ? 'Active' : 'Inactive' ?>
                        </span>
                    </div>
                    <div class="cart-col cart-col-size">
                        <a
                            class="btn btn-light btn-small"
                            href="product-form.php?id=<?= (int) $product['id'] ?>">Edit</a>
                        <form
                            method="post"
                            action="product-action.php"
                            style="display:inline;"
                            onsubmit="return confirm('<?= $product['is_active'] ? 'Deactivate' : 'Activate' ?> this product?');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="product_id" value="<?= (int) $product['id'] ?>">
                            <input type="hidden" name="action" value="toggle">
                            <button type="submit" class="btn btn-light btn-small">
                                <?= $product['is_active'] ? 'Deactivate' : 'Activate' ?>
                            </button>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <p class="checkout-shipping-note">
            <?= (int) $totalProducts ?> product<?= $totalProducts === 1 ? '' : 's' ?> found
            — page <?= (int) $page ?> of <?= (int) $totalPages ?>
        </p>

        <?php if ($totalPages > 1): ?>
            <div class="pagination">
                <?php
                $baseParams = array_filter([
                    'search' => $filters['search'],
                    'category_id' => $filters['category_id'] > 0 ? $filters['category_id'] : null,
                    'status' => $filters['status'] !== '' ? $filters['status'] : null,
                    'per_page' => $perPage !== 20 ? $perPage : null,
                ]);
                ?>
                <?php if ($page > 1): ?>
                    <a class="btn btn-light" href="products.php?<?= htmlspecialchars(http_build_query($baseParams + ['page' => $page - 1])) ?>">
                        &larr; Previous
                    </a>
                <?php endif; ?>
                <span class="pagination-info">Page <?= (int) $page ?> / <?= (int) $totalPages ?></span>
                <?php if ($page < $totalPages): ?>
                    <a class="btn btn-light" href="products.php?<?= htmlspecialchars(http_build_query($baseParams + ['page' => $page + 1])) ?>">
                        Next &rarr;
                    </a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>

</section>
