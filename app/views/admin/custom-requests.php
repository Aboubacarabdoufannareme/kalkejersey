<section class="checkout-section section-container">

    <div class="section-heading">
        <span class="section-label">CUSTOM JERSEYS</span>
        <h2>Custom Requests</h2>
        <p>
            <a href="index.php">&larr; Back to Dashboard</a>
        </p>
    </div>

    <?php foreach ($flashMessages as $flash): ?>
        <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endforeach; ?>

    <!-- FILTERS -->
    <form method="get" action="custom-requests.php" class="checkout-form admin-filters">
        <div class="checkout-field-row">
            <div class="checkout-field">
                <label for="search">Search</label>
                <input
                    type="text"
                    id="search"
                    name="search"
                    maxlength="100"
                    placeholder="Reference, name, email or team"
                    value="<?= htmlspecialchars($filters['search']) ?>">
            </div>

            <div class="checkout-field">
                <label for="status">Status</label>
                <select id="status" name="status">
                    <?php foreach ($statusOptions as $value => $label): ?>
                        <option
                            value="<?= htmlspecialchars($value) ?>"
                            <?= $filters['status'] === $value ? 'selected' : '' ?>>
                            <?= htmlspecialchars($label) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="checkout-actions">
            <button type="submit" class="btn btn-primary">Filter</button>
            <a href="custom-requests.php" class="btn btn-light">Reset</a>
        </div>
    </form>

    <!-- REQUESTS TABLE -->
    <?php if (empty($requests)): ?>
        <div class="empty-products">
            <div class="empty-icon">👕</div>
            <h3>No requests found</h3>
            <p>Custom jersey requests will appear here once customers submit them.</p>
        </div>
    <?php else: ?>
        <div class="cart-table admin-orders-table">
            <div class="cart-row cart-header">
                <div class="cart-col cart-col-order">Request</div>
                <div class="cart-col cart-col-product">Customer</div>
                <div class="cart-col cart-col-version">Jersey</div>
                <div class="cart-col cart-col-date">Date</div>
                <div class="cart-col cart-col-size">Status</div>
            </div>

            <?php foreach ($requests as $request): ?>
                <div class="cart-row">
                    <div class="cart-col cart-col-order">
                        <a href="custom-request.php?id=<?= (int) $request['id'] ?>">
                            <?= htmlspecialchars($request['request_number']) ?>
                        </a>
                    </div>
                    <div class="cart-col cart-col-product">
                        <span class="cart-product-name">
                            <?= htmlspecialchars($request['customer_name']) ?>
                        </span>
                        <br>
                        <small>
                            <?= htmlspecialchars($request['customer_email']) ?><br>
                            <?= htmlspecialchars($request['customer_phone']) ?>
                        </small>
                    </div>
                    <div class="cart-col cart-col-version">
                        <?= htmlspecialchars(CustomRequest::JERSEY_TYPES[$request['jersey_type']] ?? $request['jersey_type']) ?>
                        — <?= htmlspecialchars($request['team_name']) ?><br>
                        <small>
                            <?= htmlspecialchars($request['size']) ?>
                            × <?= (int) $request['quantity'] ?>
                            <?php if ($request['player_name']): ?>
                                · <?= htmlspecialchars($request['player_name']) ?>
                                <?= $request['jersey_number'] !== null
                                    ? '#' . htmlspecialchars($request['jersey_number'])
                                    : '' ?>
                            <?php endif; ?>
                        </small>
                    </div>
                    <div class="cart-col cart-col-date">
                        <?= htmlspecialchars($request['created_at']) ?>
                    </div>
                    <div class="cart-col cart-col-size">
                        <span class="status-badge status-<?= htmlspecialchars($request['status']) ?>">
                            <?= htmlspecialchars(CustomRequest::STATUSES[$request['status']] ?? ucfirst($request['status'])) ?>
                        </span>
                        <br>
                        <a
                            class="btn btn-light btn-small"
                            href="custom-request.php?id=<?= (int) $request['id'] ?>"
                            aria-label="View request <?= htmlspecialchars($request['request_number']) ?>">View</a>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <p class="checkout-shipping-note">
            <?= (int) $totalRequests ?> request<?= $totalRequests === 1 ? '' : 's' ?> found
            — page <?= (int) $page ?> of <?= (int) $totalPages ?>
        </p>

        <!-- PAGINATION -->
        <?php if ($totalPages > 1): ?>
            <div class="pagination">
                <?php
                $baseParams = array_filter([
                    'search' => $filters['search'],
                    'status' => $filters['status'],
                    'per_page' => $perPage !== 20 ? $perPage : null,
                ]);
                ?>

                <?php if ($page > 1): ?>
                    <a
                        class="btn btn-light"
                        href="custom-requests.php?<?= htmlspecialchars(http_build_query($baseParams + ['page' => $page - 1])) ?>">
                        &larr; Previous
                    </a>
                <?php endif; ?>

                <span class="pagination-info">
                    Page <?= (int) $page ?> / <?= (int) $totalPages ?>
                </span>

                <?php if ($page < $totalPages): ?>
                    <a
                        class="btn btn-light"
                        href="custom-requests.php?<?= htmlspecialchars(http_build_query($baseParams + ['page' => $page + 1])) ?>">
                        Next &rarr;
                    </a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>

</section>
