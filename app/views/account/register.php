<section class="checkout-section section-container">

    <div class="section-heading">
        <span class="section-label">MY ACCOUNT</span>
        <h2>Create Account</h2>
    </div>

    <?php foreach ($flashMessages as $flash): ?>
        <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endforeach; ?>

    <div class="checkout-form-wrap admin-login-wrap">

        <form method="post" action="register.php" class="checkout-form">
            <?= csrf_field() ?>

            <div class="checkout-field">
                <label for="full_name">Full Name *</label>
                <input
                    type="text"
                    id="full_name"
                    name="full_name"
                    maxlength="150"
                    value="<?= htmlspecialchars($old['full_name']) ?>"
                    required>
                <?php if (isset($errors['full_name'])): ?>
                    <span class="field-error"><?= htmlspecialchars($errors['full_name']) ?></span>
                <?php endif; ?>
            </div>

            <div class="checkout-field">
                <label for="email">Email *</label>
                <input
                    type="email"
                    id="email"
                    name="email"
                    maxlength="150"
                    value="<?= htmlspecialchars($old['email']) ?>"
                    required>
                <?php if (isset($errors['email'])): ?>
                    <span class="field-error"><?= htmlspecialchars($errors['email']) ?></span>
                <?php endif; ?>
            </div>

            <div class="checkout-field">
                <label for="phone">Phone Number</label>
                <input
                    type="tel"
                    id="phone"
                    name="phone"
                    maxlength="30"
                    value="<?= htmlspecialchars($old['phone']) ?>">
                <?php if (isset($errors['phone'])): ?>
                    <span class="field-error"><?= htmlspecialchars($errors['phone']) ?></span>
                <?php endif; ?>
            </div>

            <div class="checkout-field">
                <label for="password">Password * (min. 8 characters)</label>
                <input
                    type="password"
                    id="password"
                    name="password"
                    minlength="8"
                    maxlength="72"
                    required>
                <?php if (isset($errors['password'])): ?>
                    <span class="field-error"><?= htmlspecialchars($errors['password']) ?></span>
                <?php endif; ?>
            </div>

            <div class="checkout-field">
                <label for="password_confirm">Confirm Password *</label>
                <input
                    type="password"
                    id="password_confirm"
                    name="password_confirm"
                    minlength="8"
                    maxlength="72"
                    required>
                <?php if (isset($errors['password_confirm'])): ?>
                    <span class="field-error"><?= htmlspecialchars($errors['password_confirm']) ?></span>
                <?php endif; ?>
            </div>

            <div class="checkout-actions">
                <button type="submit" class="btn btn-primary">
                    Create Account
                </button>
                <a href="login.php" class="btn btn-light">
                    Already have an account? Log In
                </a>
            </div>

        </form>
    </div>

</section>
