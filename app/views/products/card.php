<?php
// Reusable product card. Expects $product with keys:
// id, name, slug, description, category_name, starting_price, image_path.
?>
<article class="product-card">

    <div class="product-image">
        <?php if (!empty($product['image_path'])): ?>
            <img
                src="<?= htmlspecialchars($product['image_path']) ?>"
                alt="<?= htmlspecialchars($product['name']) ?>">
        <?php else: ?>
            <div class="product-image-placeholder">
                <span aria-hidden="true">👕</span>
            </div>
        <?php endif; ?>
    </div>

    <div class="product-info">
        <span class="product-category">
            <?= htmlspecialchars($product['category_name'] ?? 'Jersey') ?>
        </span>

        <h3><?= htmlspecialchars($product['name']) ?></h3>

        <p>
            <?= htmlspecialchars($product['description'] ?? '') ?>
        </p>

        <?php if ($product['starting_price'] !== null): ?>
            <div class="product-price">
                From GHS <?= number_format((float) $product['starting_price'], 2) ?>
            </div>
        <?php else: ?>
            <div class="product-price">Price unavailable</div>
        <?php endif; ?>

        <a
            href="index.php?product=<?= urlencode($product['slug']) ?>"
            class="product-button">
            View Product
        </a>
    </div>

</article>
