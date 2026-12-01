<section class="checkout-section section-container">

    <div class="section-heading">
        <span class="section-label">SHIPPING</span>
        <h1>Shipping Zones &amp; Rates</h1>
    </div>

    <?php foreach ($flashMessages as $flash): ?>
        <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>"
             role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endforeach; ?>

    <p class="checkout-shipping-note">
        <strong>Approved rates:</strong> Accra GHS 50.00 · Other Ghana destinations GHS 100.00.
        Changes here affect checkout immediately — the most specific matching zone wins.
    </p>

    <h2 style="margin: 20px 0 10px;">Zones</h2>
    <?php if ($zones === []): ?>
        <p class="checkout-shipping-note">No shipping zones configured.</p>
    <?php else: ?>
        <div class="cart-table">
            <div class="cart-row cart-header">
                <div class="cart-col cart-col-order">Zone</div>
                <div class="cart-col cart-col-product">Coverage</div>
                <div class="cart-col cart-col-date">Rates</div>
                <div class="cart-col cart-col-version">Status</div>
                <div class="cart-col cart-col-size">Actions</div>
            </div>
            <?php foreach ($zones as $z): ?>
                <div class="cart-row">
                    <div class="cart-col cart-col-order">
                        <?= htmlspecialchars($z['zone_name']) ?><br>
                        <small><?= htmlspecialchars($z['country']) ?><?= $z['country_code'] ? ' (' . htmlspecialchars($z['country_code']) . ')' : '' ?></small>
                    </div>
                    <div class="cart-col cart-col-product">
                        <?php
                        $parts = array_filter([$z['region'], $z['city']]);
                        echo $parts === [] ? '<em>Nationwide</em>' : htmlspecialchars(implode(' / ', $parts));
                        ?>
                    </div>
                    <div class="cart-col cart-col-date"><?= (int) $z['rate_count'] ?></div>
                    <div class="cart-col cart-col-version">
                        <span class="status-badge status-<?= $z['is_active'] ? 'delivered' : 'cancelled' ?>">
                            <?= $z['is_active'] ? 'Active' : 'Inactive' ?>
                        </span>
                    </div>
                    <div class="cart-col cart-col-size">
                        <a class="btn btn-light btn-small" href="shipping.php?edit_zone=<?= (int) $z['id'] ?>#zone-form">Edit</a>
                        <form method="post" action="shipping.php" style="display:inline;"
                              onsubmit="return confirm('<?= $z['is_active'] ? 'Deactivate' : 'Activate' ?> this zone? <?= $z['is_active'] ? 'Orders can no longer match it for shipping.' : '' ?>');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="toggle_zone">
                            <input type="hidden" name="zone_id" value="<?= (int) $z['id'] ?>">
                            <button type="submit" class="btn btn-light btn-small">
                                <?= $z['is_active'] ? 'Deactivate' : 'Activate' ?>
                            </button>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <h2 id="zone-form" style="margin: 30px 0 10px;">
        <?= $editZoneId > 0 ? 'Edit Zone' : 'Add Zone' ?>
    </h2>
    <form method="post" action="shipping.php" class="checkout-form" style="max-width:720px;">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_zone">
        <?php if ($editZoneId > 0): ?>
            <input type="hidden" name="zone_id" value="<?= $editZoneId ?>">
        <?php endif; ?>

        <?php if ($zoneErrors !== []): ?>
            <div class="flash-message flash-error" role="alert">
                <ul><?php foreach ($zoneErrors as $e): ?><li><?= htmlspecialchars($e) ?></li><?php endforeach; ?></ul>
            </div>
        <?php endif; ?>

        <div class="checkout-field-row">
            <div class="checkout-field">
                <label for="zone_name">Zone Name *</label>
                <input type="text" id="zone_name" name="zone_name" maxlength="150" required
                       value="<?= htmlspecialchars($zoneForm['zone_name']) ?>">
            </div>
            <div class="checkout-field">
                <label for="country">Country *</label>
                <input type="text" id="country" name="country" maxlength="100" required
                       value="<?= htmlspecialchars($zoneForm['country']) ?>">
            </div>
            <div class="checkout-field">
                <label for="country_code">Country Code</label>
                <input type="text" id="country_code" name="country_code" maxlength="2"
                       placeholder="GH" value="<?= htmlspecialchars($zoneForm['country_code']) ?>">
            </div>
        </div>

        <div class="checkout-field-row">
            <div class="checkout-field">
                <label for="region">Region <small>(blank = all regions)</small></label>
                <input type="text" id="region" name="region" maxlength="100"
                       value="<?= htmlspecialchars($zoneForm['region']) ?>">
            </div>
            <div class="checkout-field">
                <label for="city">City <small>(blank = all cities)</small></label>
                <input type="text" id="city" name="city" maxlength="100"
                       value="<?= htmlspecialchars($zoneForm['city']) ?>">
            </div>
            <div class="checkout-field">
                <label for="currency">Currency</label>
                <input type="text" id="currency" name="currency" maxlength="3"
                       value="<?= htmlspecialchars($zoneForm['currency']) ?>">
            </div>
        </div>

        <div class="checkout-field">
            <label class="payment-ack">
                <input type="checkbox" name="is_active" value="1"
                       <?= $zoneForm['is_active'] ? 'checked' : '' ?>>
                Zone is active
            </label>
        </div>

        <div class="checkout-actions">
            <button type="submit" class="btn btn-primary">
                <?= $editZoneId > 0 ? 'Save Zone' : 'Create Zone' ?>
            </button>
            <?php if ($editZoneId > 0): ?>
                <a href="shipping.php" class="btn btn-light">Cancel</a>
            <?php endif; ?>
        </div>
    </form>

    <h2 style="margin: 35px 0 10px;">Rates</h2>
    <?php if ($rates === []): ?>
        <p class="checkout-shipping-note">No shipping rates configured.</p>
    <?php else: ?>
        <div class="cart-table">
            <div class="cart-row cart-header">
                <div class="cart-col cart-col-order">Zone</div>
                <div class="cart-col cart-col-product">Method</div>
                <div class="cart-col cart-col-date">Fee</div>
                <div class="cart-col cart-col-version">ETA</div>
                <div class="cart-col cart-col-size">Status</div>
                <div class="cart-col cart-col-order">Actions</div>
            </div>
            <?php foreach ($rates as $r): ?>
                <div class="cart-row">
                    <div class="cart-col cart-col-order"><?= htmlspecialchars($r['zone_name']) ?></div>
                    <div class="cart-col cart-col-product">
                        <?= htmlspecialchars(ucfirst(str_replace('_', ' ', $r['delivery_method']))) ?>
                        <?= $r['delivery_provider'] ? '<br><small>' . htmlspecialchars($r['delivery_provider']) . '</small>' : '' ?>
                    </div>
                    <div class="cart-col cart-col-date">
                        <?= htmlspecialchars($r['currency']) ?> <?= number_format((float) $r['shipping_fee'], 2) ?>
                    </div>
                    <div class="cart-col cart-col-version">
                        <?php if ($r['estimated_min_days'] !== null || $r['estimated_max_days'] !== null): ?>
                            <?= (int) ($r['estimated_min_days'] ?? 0) ?>–<?= (int) ($r['estimated_max_days'] ?? 0) ?> days
                        <?php else: ?>—<?php endif; ?>
                    </div>
                    <div class="cart-col cart-col-size">
                        <span class="status-badge status-<?= $r['is_active'] ? 'delivered' : 'cancelled' ?>">
                            <?= $r['is_active'] ? 'Active' : 'Inactive' ?>
                        </span>
                    </div>
                    <div class="cart-col cart-col-order">
                        <a class="btn btn-light btn-small" href="shipping.php?edit_rate=<?= (int) $r['id'] ?>#rate-form">Edit</a>
                        <form method="post" action="shipping.php" style="display:inline;"
                              onsubmit="return confirm('<?= $r['is_active'] ? 'Deactivate' : 'Activate' ?> this rate?');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="toggle_rate">
                            <input type="hidden" name="rate_id" value="<?= (int) $r['id'] ?>">
                            <button type="submit" class="btn btn-light btn-small">
                                <?= $r['is_active'] ? 'Deactivate' : 'Activate' ?>
                            </button>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <h2 id="rate-form" style="margin: 30px 0 10px;">
        <?= $editRateId > 0 ? 'Edit Rate' : 'Add Rate' ?>
    </h2>
    <form method="post" action="shipping.php" class="checkout-form" style="max-width:720px;">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_rate">
        <?php if ($editRateId > 0): ?>
            <input type="hidden" name="rate_id" value="<?= $editRateId ?>">
        <?php endif; ?>

        <?php if ($rateErrors !== []): ?>
            <div class="flash-message flash-error" role="alert">
                <ul><?php foreach ($rateErrors as $e): ?><li><?= htmlspecialchars($e) ?></li><?php endforeach; ?></ul>
            </div>
        <?php endif; ?>

        <div class="checkout-field-row">
            <div class="checkout-field">
                <label for="rate_zone">Zone *</label>
                <select id="rate_zone" name="zone_id" required>
                    <option value="0">— Select zone —</option>
                    <?php foreach ($zones as $z): ?>
                        <option value="<?= (int) $z['id'] ?>"
                            <?= (int) $rateForm['zone_id'] === (int) $z['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($z['zone_name']) ?><?= $z['is_active'] ? '' : ' (inactive)' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="checkout-field">
                <label for="delivery_method">Delivery Method *</label>
                <input type="text" id="delivery_method" name="delivery_method" maxlength="100" required
                       value="<?= htmlspecialchars($rateForm['delivery_method']) ?>">
            </div>
            <div class="checkout-field">
                <label for="delivery_provider">Provider</label>
                <input type="text" id="delivery_provider" name="delivery_provider" maxlength="100"
                       value="<?= htmlspecialchars($rateForm['delivery_provider']) ?>">
            </div>
        </div>

        <div class="checkout-field-row">
            <div class="checkout-field">
                <label for="shipping_fee">Shipping Fee *</label>
                <input type="number" id="shipping_fee" name="shipping_fee" step="0.01" min="0"
                       max="999999.99" required value="<?= htmlspecialchars($rateForm['shipping_fee']) ?>">
            </div>
            <div class="checkout-field">
                <label for="currency">Currency</label>
                <input type="text" id="currency" name="currency" maxlength="3"
                       value="<?= htmlspecialchars($rateForm['currency']) ?>">
            </div>
            <div class="checkout-field">
                <label for="estimated_min_days">Min Days</label>
                <input type="number" id="estimated_min_days" name="estimated_min_days" min="0" max="365"
                       value="<?= htmlspecialchars($rateForm['estimated_min_days']) ?>">
            </div>
            <div class="checkout-field">
                <label for="estimated_max_days">Max Days</label>
                <input type="number" id="estimated_max_days" name="estimated_max_days" min="0" max="365"
                       value="<?= htmlspecialchars($rateForm['estimated_max_days']) ?>">
            </div>
        </div>

        <div class="checkout-field">
            <label class="payment-ack">
                <input type="checkbox" name="is_active" value="1"
                       <?= $rateForm['is_active'] ? 'checked' : '' ?>>
                Rate is active
            </label>
        </div>

        <div class="checkout-actions">
            <button type="submit" class="btn btn-primary">
                <?= $editRateId > 0 ? 'Save Rate' : 'Create Rate' ?>
            </button>
            <?php if ($editRateId > 0): ?>
                <a href="shipping.php" class="btn btn-light">Cancel</a>
            <?php endif; ?>
        </div>
    </form>

</section>
