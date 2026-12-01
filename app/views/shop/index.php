<section class="catalog-section section-container">

    <div class="section-heading">
        <span class="section-label">OUR COLLECTION</span>
        <h2>Shop Jerseys</h2>
        <p>Browse every jersey in the KalkeJersey collection.</p>
    </div>

    <?php foreach ($flashMessages as $flash): ?>
        <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endforeach; ?>

    <!-- FILTERS -->
    <form method="get" action="shop.php" class="catalog-filters">

        <div class="catalog-filter-group catalog-filter-search">
            <label for="q">Search</label>
            <input
                type="search"
                id="q"
                name="q"
                maxlength="100"
                value="<?= htmlspecialchars($filters['q']) ?>"
                placeholder="Search by product name">
        </div>

        <div class="catalog-filter-group">
            <label for="category">Category</label>
            <select id="category" name="category">
                <option value="">All Categories</option>
                <?php foreach ($categories as $category): ?>
                    <option
                        value="<?= htmlspecialchars($category['slug']) ?>"
                        <?= $filters['category'] === $category['slug'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($category['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="catalog-filter-group">
            <label for="sort">Sort By</label>
            <select id="sort" name="sort">
                <?php foreach ($sortOptions as $value => $label): ?>
                    <option
                        value="<?= htmlspecialchars($value) ?>"
                        <?= $filters['sort'] === $value ? 'selected' : '' ?>>
                        <?= htmlspecialchars($label) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="catalog-filter-group catalog-filter-actions">
            <button type="submit" class="btn btn-primary">Filter</button>
            <a href="shop.php" class="btn btn-light">Clear</a>
        </div>

    </form>

    <p class="catalog-results-count">
        <?php if ($totalProducts === 0): ?>
            No products found.
        <?php elseif ($totalPages <= 1): ?>
            <?= (int) $totalProducts ?> product<?= $totalProducts === 1 ? '' : 's' ?> found.
        <?php else: ?>
            Showing <?= (int) (($page - 1) * $perPage + 1) ?>–
            <?= (int) min($page * $perPage, $totalProducts) ?> of
            <?= (int) $totalProducts ?> products.
        <?php endif; ?>
    </p>

    <?php if (empty($products)): ?>

        <div class="empty-products">
            <div class="empty-icon" aria-hidden="true">👕</div>
            <h3>No jerseys match your search</h3>
            <p>Try a different name, category, or clear the filters to
               see the full collection.</p>
            <a href="shop.php" class="btn btn-primary">View All Jerseys</a>
        </div>

    <?php else: ?>

        <div class="product-grid">
            <?php foreach ($products as $product): ?>
                <?php require __DIR__ . '/../products/card.php'; ?>
            <?php endforeach; ?>
        </div>

        <?php if ($totalPages > 1): ?>
            <div class="pagination">
                <?php
                $baseParams = array_filter([
                    'q' => $filters['q'],
                    'category' => $filters['category'],
                    'sort' => $filters['sort'] !== 'newest' ? $filters['sort'] : null,
                ]);
                ?>

                <?php if ($page > 1): ?>
                    <a
                        class="btn btn-light"
                        href="shop.php?<?= htmlspecialchars(http_build_query($baseParams + ['page' => $page - 1])) ?>">
                        &larr; Previous
                    </a>
                <?php endif; ?>

                <?php
                // Page numbers: all pages when few, otherwise a
                // window around the current page with first/last.
                $pageWindow = [];
                if ($totalPages <= 7) {
                    $pageWindow = range(1, $totalPages);
                } else {
                    $pageWindow = array_unique(array_merge(
                        [1],
                        range(max(2, $page - 1), min($totalPages - 1, $page + 1)),
                        [$totalPages]
                    ));
                    sort($pageWindow);
                }
                $prevNum = 0;
                ?>

                <?php foreach ($pageWindow as $num): ?>
                    <?php if ($prevNum !== 0 && $num - $prevNum > 1): ?>
                        <span class="pagination-info">&hellip;</span>
                    <?php endif; ?>
                    <?php $prevNum = $num; ?>

                    <?php if ($num === $page): ?>
                        <span class="pagination-info pagination-current">
                            <?= (int) $num ?>
                        </span>
                    <?php else: ?>
                        <a
                            class="btn btn-light"
                            href="shop.php?<?= htmlspecialchars(http_build_query($baseParams + ['page' => $num])) ?>">
                            <?= (int) $num ?>
                        </a>
                    <?php endif; ?>
                <?php endforeach; ?>

                <?php if ($page < $totalPages): ?>
                    <a
                        class="btn btn-light"
                        href="shop.php?<?= htmlspecialchars(http_build_query($baseParams + ['page' => $page + 1])) ?>">
                        Next &rarr;
                    </a>
                <?php endif; ?>
            </div>
        <?php endif; ?>

    <?php endif; ?>

</section>
