<section class="checkout-section section-container">

    <div class="section-heading">
        <span class="section-label">MY ACCOUNT</span>
        <h2>My Addresses</h2>
        <p>
            <a href="index.php">&larr; Back to Dashboard</a>
        </p>
    </div>

    <?php foreach ($flashMessages as $flash): ?>
        <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endforeach; ?>

    <!-- SAVED ADDRESSES -->
    <?php if (empty($addresses)): ?>
        <div class="empty-products">
            <div class="empty-icon" aria-hidden="true">📍</div>
            <h3>No saved addresses</h3>
            <p>Add a delivery address below to use it at checkout.</p>
        </div>
    <?php else: ?>
        <div class="address-list">
            <?php foreach ($addresses as $address): ?>
                <div class="checkout-summary address-card">
                    <div class="address-card-head">
                        <strong><?= htmlspecialchars($address['full_name']) ?></strong>
                        <?php if ((int) $address['is_default'] === 1): ?>
                            <span class="status-badge status-confirmed">Default</span>
                        <?php endif; ?>
                    </div>

                    <p class="address-card-body">
                        <?= htmlspecialchars($address['address_line']) ?><br>
                        <?= htmlspecialchars($address['city']) ?>
                        <?= $address['region'] ? ', ' . htmlspecialchars($address['region']) : '' ?>,
                        <?= htmlspecialchars($address['country']) ?><br>
                        <?= htmlspecialchars($address['phone']) ?>
                        <?php if (!empty($address['delivery_notes'])): ?>
                            <br><em><?= nl2br(htmlspecialchars($address['delivery_notes'])) ?></em>
                        <?php endif; ?>
                    </p>

                    <div class="cart-actions address-card-actions">
                        <?php if ((int) $address['is_default'] !== 1): ?>
                            <form method="post" action="addresses.php">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="set_default">
                                <input type="hidden" name="address_id" value="<?= (int) $address['id'] ?>">
                                <button type="submit" class="btn btn-light btn-small">
                                    Set as Default
                                </button>
                            </form>
                        <?php endif; ?>

                        <a
                            href="addresses.php?edit=<?= (int) $address['id'] ?>"
                            class="btn btn-light btn-small">
                            Edit
                        </a>

                        <form
                            method="post"
                            action="addresses.php"
                            onsubmit="return confirm('Delete this address?');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="address_id" value="<?= (int) $address['id'] ?>">
                            <button type="submit" class="btn btn-light btn-small">
                                Delete
                            </button>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <!-- ADD / EDIT FORM -->
    <div class="checkout-summary">
        <h3><?= $formAction === 'edit' ? 'Edit Address' : 'Add New Address' ?></h3>

        <?php if ($formAction === 'edit'): ?>
            <p>
                <a href="addresses.php">&larr; Cancel editing</a>
            </p>
        <?php endif; ?>

        <form method="post" action="addresses.php" class="checkout-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <?php if ($formAction === 'edit' && $editAddress): ?>
                <input type="hidden" name="address_id" value="<?= (int) $editAddress['id'] ?>">
            <?php endif; ?>

            <div class="checkout-field">
                <label for="full_name">Full Name *</label>
                <input
                    type="text"
                    id="full_name"
                    name="full_name"
                    maxlength="150"
                    value="<?= htmlspecialchars($addressOld['full_name']) ?>"
                    <?= isset($errors['full_name']) ? 'aria-invalid="true" aria-describedby="err-full_name"' : '' ?>
                    required>
                <?php if (isset($errors['full_name'])): ?>
                    <span class="field-error" id="err-full_name"><?= htmlspecialchars($errors['full_name']) ?></span>
                <?php endif; ?>
            </div>

            <div class="checkout-field">
                <label for="phone">Phone Number *</label>
                <input
                    type="tel"
                    id="phone"
                    name="phone"
                    maxlength="30"
                    value="<?= htmlspecialchars($addressOld['phone']) ?>"
                    <?= isset($errors['phone']) ? 'aria-invalid="true" aria-describedby="err-phone"' : '' ?>
                    required>
                <?php if (isset($errors['phone'])): ?>
                    <span class="field-error" id="err-phone"><?= htmlspecialchars($errors['phone']) ?></span>
                <?php endif; ?>
            </div>

            <div class="checkout-field-row">
                <div class="checkout-field">
                    <label for="country">Country *</label>
                    <input
                        type="text"
                        id="country"
                        name="country"
                        maxlength="100"
                        value="<?= htmlspecialchars($addressOld['country']) ?>"
                        <?= isset($errors['country']) ? 'aria-invalid="true" aria-describedby="err-country"' : '' ?>
                        required>
                    <?php if (isset($errors['country'])): ?>
                        <span class="field-error" id="err-country"><?= htmlspecialchars($errors['country']) ?></span>
                    <?php endif; ?>
                </div>

                <div class="checkout-field">
                    <label for="region">Region</label>
                    <input
                        type="text"
                        id="region"
                        name="region"
                        maxlength="100"
                        value="<?= htmlspecialchars($addressOld['region']) ?>"
                        <?= isset($errors['region']) ? 'aria-invalid="true" aria-describedby="err-region"' : '' ?>>
                    <?php if (isset($errors['region'])): ?>
                        <span class="field-error" id="err-region"><?= htmlspecialchars($errors['region']) ?></span>
                    <?php endif; ?>
                </div>
            </div>

            <div class="checkout-field">
                <label for="city">City *</label>
                <input
                    type="text"
                    id="city"
                    name="city"
                    maxlength="100"
                    value="<?= htmlspecialchars($addressOld['city']) ?>"
                    <?= isset($errors['city']) ? 'aria-invalid="true" aria-describedby="err-city"' : '' ?>
                    required>
                <?php if (isset($errors['city'])): ?>
                    <span class="field-error" id="err-city"><?= htmlspecialchars($errors['city']) ?></span>
                <?php endif; ?>
            </div>

            <div class="checkout-field">
                <label for="address_line">Delivery Address *</label>
                <textarea
                    id="address_line"
                    name="address_line"
                    rows="3"
                    <?= isset($errors['address_line']) ? 'aria-invalid="true" aria-describedby="err-address_line"' : '' ?>
                    required><?= htmlspecialchars($addressOld['address_line']) ?></textarea>
                <?php if (isset($errors['address_line'])): ?>
                    <span class="field-error" id="err-address_line"><?= htmlspecialchars($errors['address_line']) ?></span>
                <?php endif; ?>
            </div>

            <div class="checkout-field">
                <label for="delivery_notes">Delivery Notes (optional)</label>
                <textarea
                    id="delivery_notes"
                    name="delivery_notes"
                    rows="2"
                    <?= isset($errors['delivery_notes']) ? 'aria-invalid="true" aria-describedby="err-delivery_notes"' : '' ?>><?= htmlspecialchars($addressOld['delivery_notes']) ?></textarea>
                <?php if (isset($errors['delivery_notes'])): ?>
                    <span class="field-error" id="err-delivery_notes"><?= htmlspecialchars($errors['delivery_notes']) ?></span>
                <?php endif; ?>
            </div>

            <div class="checkout-field">
                <label class="payment-option">
                    <input
                        type="checkbox"
                        name="is_default"
                        value="1"
                        <?= ((int) ($editAddress['is_default'] ?? 0) === 1) ? 'checked' : '' ?>>
                    Set as default delivery address
                </label>
            </div>

            <div class="checkout-actions">
                <button type="submit" class="btn btn-primary">
                    <?= $formAction === 'edit' ? 'Save Changes' : 'Save Address' ?>
                </button>
                <?php if ($formAction === 'edit'): ?>
                    <a href="addresses.php" class="btn btn-light">Cancel</a>
                <?php endif; ?>
            </div>

        </form>
    </div>

</section>
