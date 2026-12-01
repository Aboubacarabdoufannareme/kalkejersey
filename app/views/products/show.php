<section class="product-details section-container">

    <div class="product-details-grid">

        <!-- Product Image -->
        <div class="product-details-image">
            <?php if (!empty($productDetails['image_path'])): ?>
                <img
                    src="<?= htmlspecialchars($productDetails['image_path']) ?>"
                    alt="<?= htmlspecialchars($productDetails['name']) ?>">
            <?php else: ?>
                <div class="product-image-placeholder">
                    <span aria-hidden="true">👕</span>
                </div>
            <?php endif; ?>
        </div>

        <!-- Product Information -->
        <div class="product-details-info">

            <span class="product-category">
                <?= htmlspecialchars($productDetails['category_name'] ?? 'Jersey') ?>
            </span>

            <h1><?= htmlspecialchars($productDetails['name']) ?></h1>

            <p class="product-description">
                <?= htmlspecialchars($productDetails['description'] ?? '') ?>
            </p>

            <div class="product-price" id="selected-price">
                Select options
            </div>

            <?php
            $availableVersions = [];

            foreach ($productVariants as $variant) {
                $availableVersions[$variant['version']][] = $variant;
            }
            ?>

            <form
                method="post"
                action="cart.php?action=add"
                class="add-to-cart-form">

                <?= csrf_field() ?>

                <input
                    type="hidden"
                    name="product_slug"
                    value="<?= htmlspecialchars($productDetails['slug']) ?>">

                <input
                    type="hidden"
                    name="variant_id"
                    id="variant-id"
                    value="">

                <div class="product-options">

                    <fieldset class="product-option-group">
                        <legend>Select Version</legend>

                        <div class="version-options">
                            <?php foreach ($availableVersions as $version => $variants): ?>
                                <label class="version-option">
                                    <input
                                        type="radio"
                                        name="version"
                                        value="<?= htmlspecialchars($version) ?>"
                                        <?= $version === 'fan' ? 'checked' : '' ?>>

                                    <?= htmlspecialchars(ucfirst($version)) ?>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </fieldset>

                    <fieldset class="product-option-group">
                        <legend>Select Size</legend>

                        <div class="size-options">
                        <?php foreach ($productVariants as $variant): ?>
                            <?php $outOfStock = (int) $variant['stock_quantity'] <= 0; ?>
                            <label class="size-option<?= $outOfStock ? ' size-out-of-stock' : '' ?>">
                                <input
                                    type="radio"
                                    name="size"
                                    value="<?= (int) $variant['id'] ?>"
                                    data-version="<?= htmlspecialchars($variant['version']) ?>"
                                    data-size="<?= htmlspecialchars($variant['size']) ?>"
                                    data-price="<?= htmlspecialchars($variant['price']) ?>"
                                    data-stock="<?= (int) $variant['stock_quantity'] ?>"
                                    <?= $outOfStock ? 'disabled' : '' ?>>

                                <?= htmlspecialchars($variant['size']) ?>
                                <?= $outOfStock ? '<span class="stock-label">Out of stock</span>' : '' ?>
                            </label>
                        <?php endforeach; ?>
                        </div>
                    </fieldset>

                    <div class="quantity-row">
                        <label for="quantity">Quantity</label>
                        <input
                            type="number"
                            name="quantity"
                            id="quantity"
                            value="1"
                            min="1"
                            class="quantity-input">
                    </div>

                    <button type="submit" class="product-button add-to-cart-btn" id="add-to-cart-btn">
                        Add to Cart
                    </button>

                </div>

            </form>

            <a href="shop.php" class="product-button back-button">
                Back to Shop
            </a>

        </div>

    </div>

</section>

<script>
    document.addEventListener('DOMContentLoaded', function() {

        const versionInputs = document.querySelectorAll('input[name="version"]');
        const sizeInputs = document.querySelectorAll('input[name="size"]');
        const variantIdInput = document.getElementById('variant-id');
        const priceBox = document.getElementById('selected-price');
        const quantityInput = document.getElementById('quantity');
        const addButton = document.getElementById('add-to-cart-btn');

        function updateSelection() {
            const selectedVersion = document.querySelector(
                'input[name="version"]:checked'
            ).value;

            let firstAvailableSize = null;

            sizeInputs.forEach(function(sizeInput) {
                const label = sizeInput.closest('.size-option');
                const matchesVersion = sizeInput.dataset.version === selectedVersion;
                const inStock = parseInt(sizeInput.dataset.stock, 10) > 0;

                if (matchesVersion) {
                    label.style.display = 'inline-flex';
                    sizeInput.disabled = !inStock;
                    label.classList.toggle('size-out-of-stock', !inStock);

                    if (!firstAvailableSize && inStock && !sizeInput.checked) {
                        firstAvailableSize = sizeInput;
                    }
                } else {
                    label.style.display = 'none';
                    sizeInput.checked = false;
                }
            });

            // Prefer an already-checked in-stock size for this version.
            const checkedSize = document.querySelector(
                'input[name="size"]:checked:not(:disabled)'
            );

            const activeSize = checkedSize || firstAvailableSize;

            if (activeSize && activeSize !== checkedSize) {
                activeSize.checked = true;
            }

            const selectedSize = document.querySelector(
                'input[name="size"]:checked:not(:disabled)'
            );

            if (selectedSize) {
                variantIdInput.value = selectedSize.value;
                priceBox.textContent =
                    'GHS ' + parseFloat(selectedSize.dataset.price).toFixed(2);

                const stock = parseInt(selectedSize.dataset.stock, 10);
                quantityInput.max = stock;
                quantityInput.value = Math.min(
                    Math.max(parseInt(quantityInput.value, 10) || 1, 1),
                    stock
                );
                addButton.disabled = false;
            } else {
                variantIdInput.value = '';
                priceBox.textContent = 'Select options';
                addButton.disabled = true;
            }
        }

        versionInputs.forEach(function(input) {
            input.addEventListener('change', updateSelection);
        });

        sizeInputs.forEach(function(input) {
            input.addEventListener('change', updateSelection);
        });

        quantityInput.addEventListener('change', function() {
            const selectedSize = document.querySelector(
                'input[name="size"]:checked:not(:disabled)'
            );

            if (selectedSize) {
                const stock = parseInt(selectedSize.dataset.stock, 10);
                const value = parseInt(quantityInput.value, 10) || 1;
                quantityInput.value = Math.min(Math.max(value, 1), stock);
            }
        });

        updateSelection();
    });
</script>
