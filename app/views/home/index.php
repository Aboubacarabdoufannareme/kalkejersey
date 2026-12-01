<?php
$pageTitle = "KalkeJersey | Your Football, Your Passion";
?>

<section class="hero">
    <div class="hero-content">
        <span class="hero-label">WELCOME TO KALKEJERSEY</span>

        <h1>Wear Your Club.<br>Show Your Passion.</h1>

        <p>
            Discover your favourite football jerseys, from current
            season kits to classic designs. Find the shirt that
            represents your passion.
        </p>

        <a href="#featured-products" class="btn btn-primary">
            Explore Jerseys
        </a>
    </div>
</section>


<section class="categories section-container" id="categories">

    <div class="section-heading">
        <span class="section-label">FIND YOUR STYLE</span>
        <h2>Shop by Category</h2>
        <p>Find the perfect jersey for your football passion.</p>
    </div>

    <div class="category-grid">

        <?php
        $categoryIcons = [
            'club-jerseys' => '⚽',
            'national-teams' => '🌍',
            'retro-jerseys' => '🏆',
            'custom-jerseys' => '👕'
        ];
        ?>

        <?php foreach ($categories as $category): ?>

            <?php
            // The custom-jerseys category is a request service, not a
            // purchasable catalog — send customers to the request form
            // instead of an always-empty shop filter.
            $categoryHref = $category['slug'] === 'custom-jerseys'
                ? 'custom-jersey.php'
                : 'shop.php?category=' . urlencode($category['slug']);
            ?>

            <a href="<?= htmlspecialchars($categoryHref) ?>" class="category-card">

                <div class="category-icon" aria-hidden="true">
                    <?= $categoryIcons[$category['slug']] ?? '👕' ?>
                </div>

                <h3>
                    <?= htmlspecialchars($category['name']) ?>
                </h3>

                <p>
                    <?= htmlspecialchars($category['description'] ?? '') ?>
                </p>

            </a>

        <?php endforeach; ?>

    </div>

</section>


<section class="featured-products section-container" id="featured-products">
    <div class="section-heading">
        <span class="section-label">OUR COLLECTION</span>
        <h2>Featured Jerseys</h2>
        <p>Discover jerseys that let you represent your favourite teams.</p>
        <p>
            <a href="shop.php" class="btn btn-light">View All Jerseys &rarr;</a>
        </p>
    </div>

    <?php if (!empty($products)): ?>
        <div class="product-grid">
            <?php foreach ($products as $product): ?>
                <?php require __DIR__ . '/../products/card.php'; ?>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <div class="empty-products">
            <p>No jerseys available yet. Check back soon!</p>
        </div>
    <?php endif; ?>
</section>

<section class="custom-banner">
    <div>
        <span class="section-label">MAKE IT YOURS</span>
        <h2>Your Name. Your Number. Your Jersey.</h2>
        <p>Personalise your jersey with your preferred name and number.</p>
        <a href="custom-jersey.php" class="btn btn-light">
            Request a Custom Jersey
        </a>
    </div>
</section>