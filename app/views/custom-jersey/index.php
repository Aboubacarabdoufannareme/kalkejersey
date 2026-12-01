<section class="checkout-section section-container">

    <div class="section-heading">
        <span class="section-label">CUSTOM JERSEYS</span>
        <h2>Request a Custom Jersey</h2>
        <p>
            Tell us about the jersey you want and our team will contact
            you to discuss pricing, availability, and delivery. This is
            a request — no payment is taken and no order is placed here.
        </p>
    </div>

    <?php foreach ($flashMessages as $flash): ?>
        <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endforeach; ?>

    <form method="post" action="custom-jersey.php" class="checkout-form">
        <?= csrf_field() ?>

        <h3>Jersey Details</h3>

        <div class="checkout-field-row">
            <div class="checkout-field">
                <label for="jersey_type">Jersey Type *</label>
                <select id="jersey_type" name="jersey_type" <?= isset($errors['jersey_type']) ? 'aria-invalid="true" aria-describedby="err-jersey_type"' : '' ?> required>
                    <option value="">Select type</option>
                    <?php foreach (CustomRequest::JERSEY_TYPES as $value => $label): ?>
                        <option
                            value="<?= htmlspecialchars($value) ?>"
                            <?= $requestOld['jersey_type'] === $value ? 'selected' : '' ?>>
                            <?= htmlspecialchars($label) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errors['jersey_type'])): ?>
                    <span class="field-error" id="err-jersey_type"><?= htmlspecialchars($errors['jersey_type']) ?></span>
                <?php endif; ?>
            </div>

            <div class="checkout-field">
                <label for="size">Size *</label>
                <select id="size" name="size" <?= isset($errors['size']) ? 'aria-invalid="true" aria-describedby="err-size"' : '' ?> required>
                    <option value="">Select size</option>
                    <?php foreach (CustomRequest::SIZES as $size): ?>
                        <option
                            value="<?= htmlspecialchars($size) ?>"
                            <?= $requestOld['size'] === $size ? 'selected' : '' ?>>
                            <?= htmlspecialchars($size) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errors['size'])): ?>
                    <span class="field-error" id="err-size"><?= htmlspecialchars($errors['size']) ?></span>
                <?php endif; ?>
            </div>
        </div>

        <div class="checkout-field">
            <label for="team_name">Team or Club Name *</label>
            <input
                type="text"
                id="team_name"
                name="team_name"
                maxlength="150"
                value="<?= htmlspecialchars($requestOld['team_name']) ?>"
                <?= isset($errors['team_name']) ? 'aria-invalid="true" aria-describedby="err-team_name"' : '' ?>
                required>
            <?php if (isset($errors['team_name'])): ?>
                <span class="field-error" id="err-team_name"><?= htmlspecialchars($errors['team_name']) ?></span>
            <?php endif; ?>
        </div>

        <div class="checkout-field-row">
            <div class="checkout-field">
                <label for="player_name">Preferred Name on Jersey</label>
                <input
                    type="text"
                    id="player_name"
                    name="player_name"
                    maxlength="150"
                    value="<?= htmlspecialchars($requestOld['player_name']) ?>"
                    <?= isset($errors['player_name']) ? 'aria-invalid="true" aria-describedby="err-player_name"' : '' ?>>
                <?php if (isset($errors['player_name'])): ?>
                    <span class="field-error" id="err-player_name"><?= htmlspecialchars($errors['player_name']) ?></span>
                <?php endif; ?>
            </div>

            <div class="checkout-field">
                <label for="jersey_number">Jersey Number</label>
                <input
                    type="text"
                    id="jersey_number"
                    name="jersey_number"
                    maxlength="10"
                    inputmode="numeric"
                    value="<?= htmlspecialchars($requestOld['jersey_number']) ?>"
                    <?= isset($errors['jersey_number']) ? 'aria-invalid="true" aria-describedby="err-jersey_number"' : '' ?>>
                <?php if (isset($errors['jersey_number'])): ?>
                    <span class="field-error" id="err-jersey_number"><?= htmlspecialchars($errors['jersey_number']) ?></span>
                <?php endif; ?>
            </div>
        </div>

        <div class="checkout-field">
            <label for="quantity">Quantity *</label>
            <input
                type="number"
                id="quantity"
                name="quantity"
                min="1"
                max="20"
                value="<?= htmlspecialchars($requestOld['quantity']) ?>"
                <?= isset($errors['quantity']) ? 'aria-invalid="true" aria-describedby="err-quantity"' : '' ?>
                required>
            <?php if (isset($errors['quantity'])): ?>
                <span class="field-error" id="err-quantity"><?= htmlspecialchars($errors['quantity']) ?></span>
            <?php endif; ?>
        </div>

        <h3>Your Contact Details</h3>

        <div class="checkout-field">
            <label for="full_name">Full Name *</label>
            <input
                type="text"
                id="full_name"
                name="full_name"
                maxlength="150"
                value="<?= htmlspecialchars($requestOld['full_name']) ?>"
                <?= isset($errors['full_name']) ? 'aria-invalid="true" aria-describedby="err-full_name"' : '' ?>
                required>
            <?php if (isset($errors['full_name'])): ?>
                <span class="field-error" id="err-full_name"><?= htmlspecialchars($errors['full_name']) ?></span>
            <?php endif; ?>
        </div>

        <div class="checkout-field-row">
            <div class="checkout-field">
                <label for="email">Email *</label>
                <input
                    type="email"
                    id="email"
                    name="email"
                    maxlength="150"
                    value="<?= htmlspecialchars($requestOld['email']) ?>"
                    <?= isset($errors['email']) ? 'aria-invalid="true" aria-describedby="err-email"' : '' ?>
                    required>
                <?php if (isset($errors['email'])): ?>
                    <span class="field-error" id="err-email"><?= htmlspecialchars($errors['email']) ?></span>
                <?php endif; ?>
            </div>

            <div class="checkout-field">
                <label for="phone">Phone Number *</label>
                <input
                    type="tel"
                    id="phone"
                    name="phone"
                    maxlength="30"
                    value="<?= htmlspecialchars($requestOld['phone']) ?>"
                    <?= isset($errors['phone']) ? 'aria-invalid="true" aria-describedby="err-phone"' : '' ?>
                    required>
                <?php if (isset($errors['phone'])): ?>
                    <span class="field-error" id="err-phone"><?= htmlspecialchars($errors['phone']) ?></span>
                <?php endif; ?>
            </div>
        </div>

        <div class="checkout-field">
            <label for="instructions">Additional Instructions (optional)</label>
            <textarea
                id="instructions"
                name="instructions"
                rows="4"
                <?= isset($errors['instructions']) ? 'aria-invalid="true" aria-describedby="err-instructions"' : '' ?>><?= htmlspecialchars($requestOld['instructions']) ?></textarea>
            <?php if (isset($errors['instructions'])): ?>
                <span class="field-error" id="err-instructions"><?= htmlspecialchars($errors['instructions']) ?></span>
            <?php endif; ?>
        </div>

        <div class="checkout-actions">
            <button type="submit" class="btn btn-primary">
                Submit Request
            </button>
            <a href="index.php" class="btn btn-light">Back to Shop</a>
        </div>

        <p class="checkout-shipping-note">
            By submitting this form you are requesting a quote — our team
            will contact you to discuss pricing, availability, and
            delivery before anything is confirmed.
        </p>

    </form>

</section>
