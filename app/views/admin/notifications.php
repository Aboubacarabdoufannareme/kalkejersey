<section class="checkout-section section-container">

    <div class="section-heading">
        <span class="section-label">ALERTS</span>
        <h1>Notifications</h1>
    </div>

    <div class="checkout-actions" style="margin-bottom:15px;">
        <form method="post" action="notifications.php">
            <?= csrf_field() ?>
            <input type="hidden" name="mark_read" value="1">
            <button type="submit" class="btn btn-light">Mark all as read</button>
        </form>
    </div>

    <?php if ($notifications === []): ?>
        <div class="empty-products">
            <div class="empty-icon">🔔</div>
            <h3>No notifications</h3>
            <p>New orders, custom requests and customer responses will appear here.</p>
        </div>
    <?php else: ?>
        <div class="cart-table">
            <div class="cart-row cart-header">
                <div class="cart-col cart-col-order">When</div>
                <div class="cart-col cart-col-product">Notification</div>
                <div class="cart-col cart-col-size">Status</div>
            </div>
            <?php foreach ($notifications as $n): ?>
                <div class="cart-row">
                    <div class="cart-col cart-col-order"><small><?= htmlspecialchars($n['created_at']) ?></small></div>
                    <div class="cart-col cart-col-product">
                        <strong><?= htmlspecialchars((string) $n['subject']) ?></strong><br>
                        <small><?= htmlspecialchars((string) $n['message']) ?></small>
                    </div>
                    <div class="cart-col cart-col-size">
                        <?php if ($n['read_at'] === null): ?>
                            <span class="status-badge status-pending">Unread</span>
                        <?php else: ?>
                            <span class="status-badge status-delivered">Read</span>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

</section>
