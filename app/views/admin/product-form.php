<section class="checkout-section section-container">

    <div class="section-heading">
        <span class="section-label">CATALOG</span>
        <h1><?= $isEdit ? 'Edit Product' : 'Add Product' ?></h1>
    </div>

    <?php foreach ($flashMessages as $flash): ?>
        <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>"
             role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endforeach; ?>

    <?php if ($errors !== []): ?>
        <div class="flash-message flash-error" role="alert">
            <strong>Please fix the following:</strong>
            <ul>
                <?php foreach ($errors as $error): ?>
                    <li><?= htmlspecialchars($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form method="post" action="product-form.php<?= $isEdit ? '?id=' . (int) $productId : '' ?>"
          enctype="multipart/form-data" class="checkout-form">
        <?= csrf_field() ?>
        <input type="hidden" name="save_product" value="1">

        <div class="checkout-field-row">
            <div class="checkout-field">
                <label for="name">Product Name *</label>
                <input type="text" id="name" name="name" maxlength="200" required
                       value="<?= htmlspecialchars($oldInput['name']) ?>">
            </div>

            <div class="checkout-field">
                <label for="category_id">Category</label>
                <select id="category_id" name="category_id">
                    <option value="0">— No category —</option>
                    <?php foreach ($categories as $cat): ?>
                        <option value="<?= (int) $cat['id'] ?>"
                            <?= (int) $oldInput['category_id'] === (int) $cat['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($cat['name']) ?><?= $cat['is_active'] ? '' : ' (inactive)' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="checkout-field">
            <label for="description">Description</label>
            <textarea id="description" name="description" rows="5" maxlength="10000"
                      placeholder="Product description shown on the storefront"><?= htmlspecialchars($oldInput['description']) ?></textarea>
        </div>

        <div class="checkout-field">
            <label class="payment-ack">
                <input type="checkbox" name="is_active" value="1"
                       <?= $oldInput['is_active'] ? 'checked' : '' ?>>
                Product is active (visible in the store)
            </label>
        </div>

        <h2 style="margin: 25px 0 10px;">Variants — Price, Stock &amp; Sizes</h2>
        <p class="checkout-shipping-note">
            Leave price and stock blank to skip a size. Approved reference prices:
            Fan GHS 120.00, Pro GHS 140.00 — editable per variant.
        </p>

        <?php foreach (AdminProduct::VERSIONS as $ver): ?>
            <h3 style="margin: 18px 0 8px; text-transform: capitalize;"><?= $ver ?> Version</h3>
            <div class="cart-table">
                <div class="cart-row cart-header">
                    <div class="cart-col" style="flex:0 0 60px;">Size</div>
                    <div class="cart-col">Price (GHS)</div>
                    <div class="cart-col">Stock</div>
                    <div class="cart-col">Low-stock alert at</div>
                    <div class="cart-col">SKU (optional)</div>
                    <div class="cart-col">Active</div>
                </div>
                <?php foreach (AdminProduct::SIZES as $size): ?>
                    <?php $key = $ver . '-' . $size; $dv = $displayVariants[$key]; ?>
                    <div class="cart-row" style="align-items:center;">
                        <div class="cart-col" style="flex:0 0 60px; font-weight:700;"><?= $size ?></div>
                        <div class="cart-col">
                            <input type="number" step="0.01" min="0" max="999999.99"
                                   name="variants[<?= $key ?>][price]"
                                   value="<?= htmlspecialchars((string) $dv['price']) ?>"
                                   aria-label="<?= $ver ?> <?= $size ?> price"
                                   style="width:110px;">
                        </div>
                        <div class="cart-col">
                            <input type="number" step="1" min="0"
                                   name="variants[<?= $key ?>][stock]"
                                   value="<?= htmlspecialchars((string) $dv['stock']) ?>"
                                   aria-label="<?= $ver ?> <?= $size ?> stock quantity"
                                   style="width:90px;">
                        </div>
                        <div class="cart-col">
                            <input type="number" step="1" min="0" max="65535"
                                   name="variants[<?= $key ?>][low_stock]"
                                   value="<?= (int) $dv['low_stock'] ?>"
                                   aria-label="<?= $ver ?> <?= $size ?> low stock threshold"
                                   style="width:80px;">
                        </div>
                        <div class="cart-col">
                            <input type="text" maxlength="100"
                                   name="variants[<?= $key ?>][sku]"
                                   value="<?= htmlspecialchars($dv['sku']) ?>"
                                   aria-label="<?= $ver ?> <?= $size ?> SKU"
                                   placeholder="auto"
                                   style="width:160px;">
                        </div>
                        <div class="cart-col">
                            <input type="checkbox" name="variants[<?= $key ?>][is_active]" value="1"
                                   <?= $dv['is_active'] ? 'checked' : '' ?>
                                   aria-label="<?= $ver ?> <?= $size ?> variant active">
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>

        <?php if ($isEdit): ?>
            <h2 style="margin: 30px 0 10px;">Product Images</h2>

            <?php if ($images !== []): ?>
                <div class="cart-table" style="margin-bottom:15px;">
                    <?php foreach ($images as $img): ?>
                        <div class="cart-row" style="align-items:center;">
                            <div class="cart-col">
                                <img src="../<?= htmlspecialchars($img['image_path']) ?>" alt=""
                                     style="width:56px;height:56px;object-fit:cover;border-radius:6px;">
                            </div>
                            <div class="cart-col">
                                <?= htmlspecialchars($img['image_path']) ?><br>
                                <small><?= htmlspecialchars((string) ($img['alt_text'] ?? '')) ?></small>
                            </div>
                            <div class="cart-col">
                                <?php if ((int) $img['is_primary'] === 1): ?>
                                    <span class="status-badge status-delivered">Primary</span>
                                <?php else: ?>
                                    <label class="payment-ack">
                                        <input type="radio" name="primary_image_id"
                                               value="<?= (int) $img['id'] ?>">
                                        Set primary
                                    </label>
                                <?php endif; ?>
                            </div>
                            <div class="cart-col">
                                <label class="payment-ack">
                                    <input type="checkbox" name="delete_images[]"
                                           value="<?= (int) $img['id'] ?>">
                                    Delete
                                </label>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <p class="checkout-shipping-note">
                    Deleting the primary image automatically promotes the next image.
                    Images referenced by past orders are snapshot-based and unaffected.
                </p>
            <?php else: ?>
                <p class="checkout-shipping-note">No images yet — upload one below.</p>
            <?php endif; ?>

            <div class="checkout-field">
                <label for="new_images">Upload Images (JPEG, PNG or WebP — max 5&nbsp;MB each)</label>
                <input type="file" id="new_images" name="new_images[]" multiple
                       accept="image/jpeg,image/png,image/webp">
            </div>
        <?php else: ?>
            <div class="checkout-field">
                <label for="new_images">Product Image (optional — JPEG, PNG or WebP, max 5&nbsp;MB)</label>
                <input type="file" id="new_images" name="new_images[]" accept="image/jpeg,image/png,image/webp">
            </div>
        <?php endif; ?>

        <div class="checkout-actions" style="margin-top:25px;">
            <button type="submit" class="btn btn-primary">
                <?= $isEdit ? 'Save Changes' : 'Create Product' ?>
            </button>
            <a href="products.php" class="btn btn-light">Cancel</a>
        </div>
    </form>

</section>
