<section class="checkout-section section-container">

    <div class="section-heading">
        <span class="section-label">MY ACCOUNT</span>
        <h2>Edit Profile</h2>
        <p>
            <a href="index.php">&larr; Back to Dashboard</a>
        </p>
    </div>

    <?php foreach ($flashMessages as $flash): ?>
        <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endforeach; ?>

    <div class="account-dashboard-grid">

        <!-- PROFILE DETAILS -->
        <div class="checkout-summary">
            <h3>Profile Details</h3>

            <form method="post" action="profile.php" class="checkout-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="update_profile">

                <div class="checkout-field">
                    <label for="full_name">Full Name *</label>
                    <input
                        type="text"
                        id="full_name"
                        name="full_name"
                        maxlength="150"
                        value="<?= htmlspecialchars($profileOld['full_name']) ?>"
                        <?= isset($errors['full_name']) ? 'aria-invalid="true" aria-describedby="err-full_name"' : '' ?>
                        required>
                    <?php if (isset($errors['full_name'])): ?>
                        <span class="field-error" id="err-full_name"><?= htmlspecialchars($errors['full_name']) ?></span>
                    <?php endif; ?>
                </div>

                <div class="checkout-field">
                    <label for="email">Email *</label>
                    <input
                        type="email"
                        id="email"
                        name="email"
                        maxlength="150"
                        value="<?= htmlspecialchars($profileOld['email']) ?>"
                        <?= isset($errors['email']) ? 'aria-invalid="true" aria-describedby="err-email"' : '' ?>
                        required>
                    <?php if (isset($errors['email'])): ?>
                        <span class="field-error" id="err-email"><?= htmlspecialchars($errors['email']) ?></span>
                    <?php endif; ?>
                </div>

                <div class="checkout-field">
                    <label for="phone">Phone Number</label>
                    <input
                        type="tel"
                        id="phone"
                        name="phone"
                        maxlength="30"
                        value="<?= htmlspecialchars($profileOld['phone']) ?>"
                        <?= isset($errors['phone']) ? 'aria-invalid="true" aria-describedby="err-phone"' : '' ?>>
                    <?php if (isset($errors['phone'])): ?>
                        <span class="field-error" id="err-phone"><?= htmlspecialchars($errors['phone']) ?></span>
                    <?php endif; ?>
                </div>

                <div class="checkout-actions">
                    <button type="submit" class="btn btn-primary">
                        Save Profile
                    </button>
                </div>
            </form>
        </div>

        <!-- PASSWORD CHANGE -->
        <div class="checkout-summary" id="password">
            <h3>Change Password</h3>

            <form method="post" action="profile.php" class="checkout-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="change_password">

                <div class="checkout-field">
                    <label for="current_password">Current Password *</label>
                    <input
                        type="password"
                        id="current_password"
                        name="current_password"
                        <?= isset($errors['current_password']) ? 'aria-invalid="true" aria-describedby="err-current_password"' : '' ?>
                        required>
                    <?php if (isset($errors['current_password'])): ?>
                        <span class="field-error" id="err-current_password"><?= htmlspecialchars($errors['current_password']) ?></span>
                    <?php endif; ?>
                </div>

                <div class="checkout-field">
                    <label for="new_password">New Password * (8–72 characters)</label>
                    <input
                        type="password"
                        id="new_password"
                        name="new_password"
                        minlength="8"
                        maxlength="72"
                        <?= isset($errors['new_password']) ? 'aria-invalid="true" aria-describedby="err-new_password"' : '' ?>
                        required>
                    <?php if (isset($errors['new_password'])): ?>
                        <span class="field-error" id="err-new_password"><?= htmlspecialchars($errors['new_password']) ?></span>
                    <?php endif; ?>
                </div>

                <div class="checkout-field">
                    <label for="password_confirm">Confirm New Password *</label>
                    <input
                        type="password"
                        id="password_confirm"
                        name="password_confirm"
                        minlength="8"
                        maxlength="72"
                        <?= isset($errors['password_confirm']) ? 'aria-invalid="true" aria-describedby="err-password_confirm"' : '' ?>
                        required>
                    <?php if (isset($errors['password_confirm'])): ?>
                        <span class="field-error" id="err-password_confirm"><?= htmlspecialchars($errors['password_confirm']) ?></span>
                    <?php endif; ?>
                </div>

                <div class="checkout-actions">
                    <button type="submit" class="btn btn-primary">
                        Change Password
                    </button>
                </div>
            </form>
        </div>

    </div>

</section>
