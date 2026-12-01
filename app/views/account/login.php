<section class="checkout-section section-container">

    <div class="section-heading">
        <span class="section-label">MY ACCOUNT</span>
        <h2>Account Login</h2>
    </div>

    <?php foreach ($flashMessages as $flash): ?>
        <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endforeach; ?>

    <div class="checkout-form-wrap admin-login-wrap">

        <?php if (isset($errors['login'])): ?>
            <div class="flash-message flash-error" role="alert">
                <?= htmlspecialchars($errors['login']) ?>
            </div>
        <?php endif; ?>

        <form method="post" action="login.php" class="checkout-form">
            <?= csrf_field() ?>

            <div class="checkout-field">
                <label for="email">Email</label>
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
                <label for="password">Password</label>
                <input
                    type="password"
                    id="password"
                    name="password"
                    required>
                <?php if (isset($errors['password'])): ?>
                    <span class="field-error"><?= htmlspecialchars($errors['password']) ?></span>
                <?php endif; ?>
            </div>

            <div class="checkout-actions">
                <button type="submit" class="btn btn-primary">
                    Log In
                </button>
                <a href="register.php" class="btn btn-light">
                    Create Account
                </a>
            </div>

        </form>
    </div>

</section>
