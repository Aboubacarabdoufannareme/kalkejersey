<section class="checkout-section section-container">

    <div class="section-heading">
        <span class="section-label">CATALOG</span>
        <h1>Categories</h1>
    </div>

    <?php foreach ($flashMessages as $flash): ?>
        <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>"
             role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endforeach; ?>

    <form method="post" action="categories.php<?= $editing ? '?edit=' . (int) $editing['id'] : '' ?>"
          class="checkout-form" style="max-width:640px;margin-bottom:30px;">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save">
        <?php if ($editing): ?>
            <input type="hidden" name="category_id" value="<?= (int) $editing['id'] ?>">
        <?php endif; ?>

        <h2 style="margin:0 0 12px;font-size:20px;">
            <?= $editing ? 'Edit Category' : 'Add Category' ?>
        </h2>

        <?php if ($errors !== []): ?>
            <div class="flash-message flash-error" role="alert">
                <ul>
                    <?php foreach ($errors as $error): ?>
                        <li><?= htmlspecialchars($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <div class="checkout-field">
            <label for="name">Category Name *</label>
            <input type="text" id="name" name="name" maxlength="100" required
                   value="<?= htmlspecialchars($formValues['name']) ?>">
        </div>

        <div class="checkout-field">
            <label for="description">Description</label>
            <textarea id="description" name="description" rows="3" maxlength="10000"><?= htmlspecialchars($formValues['description']) ?></textarea>
        </div>

        <div class="checkout-field">
            <label class="payment-ack">
                <input type="checkbox" name="is_active" value="1"
                       <?= $formValues['is_active'] ? 'checked' : '' ?>>
                Category is active (visible in the store)
            </label>
        </div>

        <div class="checkout-actions">
            <button type="submit" class="btn btn-primary">
                <?= $editing ? 'Save Changes' : 'Create Category' ?>
            </button>
            <?php if ($editing): ?>
                <a href="categories.php" class="btn btn-light">Cancel</a>
            <?php endif; ?>
        </div>
    </form>

    <?php if ($categories === []): ?>
        <div class="empty-products">
            <div class="empty-icon">🗂️</div>
            <h3>No categories yet</h3>
        </div>
    <?php else: ?>
        <div class="cart-table admin-orders-table">
            <div class="cart-row cart-header">
                <div class="cart-col cart-col-order">Category</div>
                <div class="cart-col cart-col-date">Products</div>
                <div class="cart-col cart-col-version">Status</div>
                <div class="cart-col cart-col-size">Actions</div>
            </div>
            <?php foreach ($categories as $cat): ?>
                <div class="cart-row">
                    <div class="cart-col cart-col-order">
                        <span class="cart-product-name">
                            <?= htmlspecialchars($cat['name']) ?><br>
                            <small><?= htmlspecialchars($cat['slug']) ?></small>
                        </span>
                    </div>
                    <div class="cart-col cart-col-date">
                        <?= (int) $cat['product_count'] ?> total<br>
                        <small><?= (int) $cat['active_product_count'] ?> active</small>
                    </div>
                    <div class="cart-col cart-col-version">
                        <span class="status-badge status-<?= $cat['is_active'] ? 'delivered' : 'cancelled' ?>">
                            <?= $cat['is_active'] ? 'Active' : 'Inactive' ?>
                        </span>
                    </div>
                    <div class="cart-col cart-col-size">
                        <a class="btn btn-light btn-small" href="categories.php?edit=<?= (int) $cat['id'] ?>">Edit</a>
                        <form method="post" action="categories.php" style="display:inline;"
                              onsubmit="return confirm('<?= $cat['is_active'] ? 'Deactivate' : 'Activate' ?> this category? Products in an inactive category are hidden from the store.');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="toggle">
                            <input type="hidden" name="category_id" value="<?= (int) $cat['id'] ?>">
                            <button type="submit" class="btn btn-light btn-small">
                                <?= $cat['is_active'] ? 'Deactivate' : 'Activate' ?>
                            </button>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <p class="checkout-shipping-note">
            Categories are never deleted — deactivation hides them and their products safely.
        </p>
    <?php endif; ?>

</section>
