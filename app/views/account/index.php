<section class="checkout-section section-container">

    <div class="section-heading">
        <span class="section-label">MY ACCOUNT</span>
        <h2>Welcome, <?= htmlspecialchars($customer['full_name']) ?>!</h2>
    </div>

    <?php foreach ($flashMessages as $flash): ?>
        <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endforeach; ?>

    <div class="account-dashboard-grid">

        <!-- PROFILE SUMMARY -->
        <div class="checkout-summary">
            <h3>Profile</h3>

            <div class="cart-table">
                <div class="cart-row">
                    <div class="cart-col cart-col-product">Name</div>
                    <div class="cart-col cart-col-subtotal">
                        <?= htmlspecialchars($profile['full_name'] ?? $customer['full_name']) ?>
                    </div>
                </div>
                <div class="cart-row">
                    <div class="cart-col cart-col-product">Email</div>
                    <div class="cart-col cart-col-subtotal">
                        <?= htmlspecialchars($profile['email'] ?? $customer['email']) ?>
                    </div>
                </div>
                <div class="cart-row">
                    <div class="cart-col cart-col-product">Phone</div>
                    <div class="cart-col cart-col-subtotal">
                        <?= htmlspecialchars($profile['phone'] ?? '—') ?>
                    </div>
                </div>
            </div>

            <div class="cart-actions">
                <a href="profile.php" class="btn btn-primary">Edit Profile</a>
                <a href="profile.php#password" class="btn btn-light">Change Password</a>
                <a href="addresses.php" class="btn btn-light">My Addresses</a>
            </div>
        </div>

        <!-- ORDER HISTORY -->
        <div class="checkout-summary">
            <h3>Order History</h3>
            <p class="checkout-shipping-note">
                Track your orders, deliveries and payment status.
            </p>
            <div class="cart-actions">
                <a href="orders.php" class="btn btn-primary">View My Orders</a>
            </div>
        </div>

    </div>

    <?php if ($notifications !== []): ?>
        <div class="checkout-summary" style="margin-top:25px;">
            <h3>Notifications</h3>
            <div class="cart-table">
                <?php foreach ($notifications as $n): ?>
                    <div class="cart-row">
                        <div class="cart-col cart-col-order"><small><?= htmlspecialchars($n['created_at']) ?></small></div>
                        <div class="cart-col cart-col-product">
                            <strong><?= htmlspecialchars((string) $n['subject']) ?></strong><br>
                            <small><?= htmlspecialchars((string) $n['message']) ?></small>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

</section>
