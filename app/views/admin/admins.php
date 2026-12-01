<section class="checkout-section section-container">

    <div class="section-heading">
        <span class="section-label">ACCESS</span>
        <h1>Administrators</h1>
    </div>

    <?php foreach ($flashMessages as $flash): ?>
        <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>"
             role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endforeach; ?>

    <form method="post" action="admins.php" class="checkout-form" style="max-width:640px;margin-bottom:30px;">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="create">
        <h2 style="margin:0 0 12px;font-size:20px;">Add Administrator</h2>

        <?php if ($createErrors !== []): ?>
            <div class="flash-message flash-error" role="alert">
                <ul><?php foreach ($createErrors as $e): ?><li><?= htmlspecialchars($e) ?></li><?php endforeach; ?></ul>
            </div>
        <?php endif; ?>

        <div class="checkout-field-row">
            <div class="checkout-field">
                <label for="full_name">Full Name *</label>
                <input type="text" id="full_name" name="full_name" maxlength="150" required
                       value="<?= htmlspecialchars($createValues['full_name']) ?>">
            </div>
            <div class="checkout-field">
                <label for="email">Email *</label>
                <input type="email" id="email" name="email" maxlength="150" required
                       value="<?= htmlspecialchars($createValues['email']) ?>">
            </div>
        </div>
        <div class="checkout-field-row">
            <div class="checkout-field">
                <label for="phone">Phone</label>
                <input type="text" id="phone" name="phone" maxlength="30"
                       value="<?= htmlspecialchars($createValues['phone']) ?>">
            </div>
            <div class="checkout-field">
                <label for="password">Password *</label>
                <input type="password" id="password" name="password" minlength="8" maxlength="72" required
                       autocomplete="new-password">
            </div>
        </div>
        <div class="checkout-actions">
            <button type="submit" class="btn btn-primary">Create Admin</button>
        </div>
    </form>

    <h2 style="margin: 10px 0;">Admin Accounts</h2>
    <?php if ($admins === []): ?>
        <p class="checkout-shipping-note">No administrators found.</p>
    <?php else: ?>
        <div class="cart-table">
            <div class="cart-row cart-header">
                <div class="cart-col cart-col-order">Admin</div>
                <div class="cart-col cart-col-product">Contact</div>
                <div class="cart-col cart-col-date">Created</div>
                <div class="cart-col cart-col-version">Last Login</div>
                <div class="cart-col cart-col-size">Status</div>
                <div class="cart-col cart-col-order">Actions</div>
            </div>
            <?php foreach ($admins as $a): ?>
                <div class="cart-row">
                    <div class="cart-col cart-col-order">
                        <?= htmlspecialchars($a['full_name']) ?>
                        <?php if ((int) $a['id'] === (int) $admin['id']): ?>
                            <span class="status-badge status-pending">You</span>
                        <?php endif; ?>
                    </div>
                    <div class="cart-col cart-col-product">
                        <?= htmlspecialchars($a['email']) ?><br>
                        <small><?= htmlspecialchars((string) ($a['phone'] ?? '')) ?></small>
                    </div>
                    <div class="cart-col cart-col-date"><?= htmlspecialchars(substr((string) $a['created_at'], 0, 10)) ?></div>
                    <div class="cart-col cart-col-version">
                        <?= $a['last_login_at'] ? htmlspecialchars($a['last_login_at']) : 'Never' ?>
                    </div>
                    <div class="cart-col cart-col-size">
                        <span class="status-badge status-<?= $a['is_active'] ? 'delivered' : 'cancelled' ?>">
                            <?= $a['is_active'] ? 'Active' : 'Inactive' ?>
                        </span>
                    </div>
                    <div class="cart-col cart-col-order">
                        <?php if ((int) $a['is_active'] === 1): ?>
                            <form method="post" action="admins.php" style="display:inline;"
                                  onsubmit="return confirm('Deactivate this administrator? They will lose admin access immediately.');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="toggle">
                                <input type="hidden" name="admin_id" value="<?= (int) $a['id'] ?>">
                                <button type="submit" class="btn btn-light btn-small">Deactivate</button>
                            </form>
                        <?php else: ?>
                            <form method="post" action="admins.php" style="display:inline;">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="toggle">
                                <input type="hidden" name="admin_id" value="<?= (int) $a['id'] ?>">
                                <button type="submit" class="btn btn-primary btn-small">Reactivate</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <p class="checkout-shipping-note">
            The last active administrator and your own account cannot be deactivated.
        </p>
    <?php endif; ?>

    <h2 style="margin: 35px 0 10px;">Recent Admin Activity</h2>
    <?php if ($activity === []): ?>
        <p class="checkout-shipping-note">No admin activity recorded yet.</p>
    <?php else: ?>
        <div class="cart-table">
            <div class="cart-row cart-header">
                <div class="cart-col cart-col-order">When</div>
                <div class="cart-col cart-col-product">Admin</div>
                <div class="cart-col cart-col-date">Action</div>
                <div class="cart-col cart-col-size">Details</div>
            </div>
            <?php foreach ($activity as $act): ?>
                <div class="cart-row">
                    <div class="cart-col cart-col-order"><small><?= htmlspecialchars($act['created_at']) ?></small></div>
                    <div class="cart-col cart-col-product"><?= htmlspecialchars($act['admin_name'] ?? '—') ?></div>
                    <div class="cart-col cart-col-date"><?= htmlspecialchars($act['action']) ?></div>
                    <div class="cart-col cart-col-size"><small><?= htmlspecialchars((string) ($act['details'] ?? '')) ?></small></div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

</section>
