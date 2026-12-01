<section class="checkout-section section-container">

    <div class="section-heading">
        <span class="section-label">SECURE CHECKOUT</span>
        <h2>Checkout</h2>
    </div>

    <?php foreach ($flashMessages as $flash): ?>
        <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endforeach; ?>

    <div class="checkout-grid">

        <!-- ORDER SUMMARY -->
        <div class="checkout-summary">
            <h3>Order Summary</h3>

            <div class="cart-table">
                <div class="cart-row cart-header">
                    <div class="cart-col cart-col-product">Product</div>
                    <div class="cart-col cart-col-version">Version</div>
                    <div class="cart-col cart-col-size">Size</div>
                    <div class="cart-col cart-col-quantity">Qty</div>
                    <div class="cart-col cart-col-subtotal">Subtotal</div>
                </div>

                <?php foreach ($cartItems as $item): ?>
                    <?php
                    $lineTotal = (float) $item['price'] * (int) $item['quantity'];
                    ?>
                    <div class="cart-row">
                        <div class="cart-col cart-col-product">
                            <span class="cart-product-name">
                                <?= htmlspecialchars($item['product_name']) ?>
                            </span>
                        </div>
                        <div class="cart-col cart-col-version">
                            <?= htmlspecialchars(ucfirst($item['version'])) ?>
                        </div>
                        <div class="cart-col cart-col-size">
                            <?= htmlspecialchars($item['size']) ?>
                        </div>
                        <div class="cart-col cart-col-quantity">
                            <?= (int) $item['quantity'] ?>
                        </div>
                        <div class="cart-col cart-col-subtotal">
                            GHS <?= number_format($lineTotal, 2) ?>
                        </div>
                    </div>
                <?php endforeach; ?>

                <div class="cart-row cart-total-row">
                    <div class="cart-col cart-col-product"><strong>Subtotal</strong></div>
                    <div class="cart-col cart-col-version"></div>
                    <div class="cart-col cart-col-size"></div>
                    <div class="cart-col cart-col-quantity"></div>
                    <div class="cart-col cart-col-subtotal">
                        <strong>GHS <?= number_format($cartSubtotal, 2) ?></strong>
                    </div>
                </div>

                <div class="cart-row cart-total-row">
                    <div class="cart-col cart-col-product">Shipping</div>
                    <div class="cart-col cart-col-version"></div>
                    <div class="cart-col cart-col-size"></div>
                    <div class="cart-col cart-col-quantity"></div>
                    <div class="cart-col cart-col-subtotal">
                        <?php if ($shippingConfigured): ?>
                            <em>Calculated at checkout</em>
                        <?php else: ?>
                            <em>Unavailable</em>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <?php if ($shippingConfigured): ?>
                <p class="checkout-shipping-note">
                    The delivery fee is calculated from your delivery
                    location when you place your order.
                </p>
            <?php else: ?>
                <p class="checkout-shipping-note">
                    Online ordering is temporarily unavailable because
                    delivery fees have not been configured.
                </p>
            <?php endif; ?>
        </div>

        <!-- CUSTOMER & DELIVERY FORM -->
        <div class="checkout-form-wrap">
            <h3>Customer &amp; Delivery Information</h3>

            <form method="post" action="checkout.php" class="checkout-form">
                <?= csrf_field() ?>
                <input
                    type="hidden"
                    name="checkout_token"
                    value="<?= htmlspecialchars($checkoutToken) ?>">

                <?php if (!empty($savedAddresses)): ?>
                    <fieldset class="checkout-field saved-address-group">
                        <legend>Delivery Address</legend>
                        <div class="saved-address-options">
                            <label class="payment-option">
                                <input
                                    type="radio"
                                    name="saved_address_id"
                                    value=""
                                    checked>
                                Enter a new address
                            </label>
                            <?php foreach ($savedAddresses as $saved): ?>
                                <label class="payment-option saved-address-option">
                                    <input
                                        type="radio"
                                        name="saved_address_id"
                                        value="<?= (int) $saved['id'] ?>">
                                    <span>
                                        <?= htmlspecialchars($saved['full_name']) ?> —
                                        <?= htmlspecialchars($saved['city']) ?>,
                                        <?= htmlspecialchars($saved['country']) ?>
                                        <?php if ((int) $saved['is_default'] === 1): ?>
                                            (Default)
                                        <?php endif; ?>
                                    </span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <p class="checkout-shipping-note">
                            Selecting a saved address uses its stored
                            delivery details. Shipping is still
                            calculated for that address.
                        </p>
                    </fieldset>
                <?php endif; ?>

                <div class="checkout-field" id="field-full_name">
                    <label for="full_name">Full Name *</label>
                    <input
                        type="text"
                        id="full_name"
                        name="full_name"
                        maxlength="150"
                        value="<?= htmlspecialchars($old['full_name']) ?>"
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
                        value="<?= htmlspecialchars($old['email']) ?>"
                        <?= isset($errors['email']) ? 'aria-invalid="true" aria-describedby="err-email"' : '' ?>
                        required>
                    <?php if (isset($errors['email'])): ?>
                        <span class="field-error" id="err-email"><?= htmlspecialchars($errors['email']) ?></span>
                    <?php endif; ?>
                </div>

                <div class="checkout-field" id="field-phone">
                    <label for="phone">Phone Number *</label>
                    <input
                        type="tel"
                        id="phone"
                        name="phone"
                        maxlength="30"
                        value="<?= htmlspecialchars($old['phone']) ?>"
                        <?= isset($errors['phone']) ? 'aria-invalid="true" aria-describedby="err-phone"' : '' ?>
                        required>
                    <?php if (isset($errors['phone'])): ?>
                        <span class="field-error" id="err-phone"><?= htmlspecialchars($errors['phone']) ?></span>
                    <?php endif; ?>
                </div>

                <div class="checkout-field-row" id="field-location">
                    <div class="checkout-field">
                        <label for="country">Country *</label>
                        <input
                            type="text"
                            id="country"
                            name="country"
                            maxlength="100"
                            value="<?= htmlspecialchars($old['country']) ?>"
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
                            value="<?= htmlspecialchars($old['region']) ?>"
                            <?= isset($errors['region']) ? 'aria-invalid="true" aria-describedby="err-region"' : '' ?>>
                        <?php if (isset($errors['region'])): ?>
                            <span class="field-error" id="err-region"><?= htmlspecialchars($errors['region']) ?></span>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="checkout-field" id="field-city">
                    <label for="city">City *</label>
                    <input
                        type="text"
                        id="city"
                        name="city"
                        maxlength="100"
                        value="<?= htmlspecialchars($old['city']) ?>"
                        <?= isset($errors['city']) ? 'aria-invalid="true" aria-describedby="err-city"' : '' ?>
                        required>
                    <?php if (isset($errors['city'])): ?>
                        <span class="field-error" id="err-city"><?= htmlspecialchars($errors['city']) ?></span>
                    <?php endif; ?>
                </div>

                <div class="checkout-field" id="field-delivery_address">
                    <label for="delivery_address">Delivery Address *</label>
                    <textarea
                        id="delivery_address"
                        name="delivery_address"
                        rows="3"
                        <?= isset($errors['delivery_address']) ? 'aria-invalid="true" aria-describedby="err-delivery_address"' : '' ?>
                        required><?= htmlspecialchars($old['delivery_address']) ?></textarea>
                    <?php if (isset($errors['delivery_address'])): ?>
                        <span class="field-error" id="err-delivery_address"><?= htmlspecialchars($errors['delivery_address']) ?></span>
                    <?php endif; ?>
                </div>

                <div class="checkout-field" id="field-delivery_notes">
                    <label for="delivery_notes">Delivery Notes (optional)</label>
                    <textarea
                        id="delivery_notes"
                        name="delivery_notes"
                        rows="2"><?= htmlspecialchars($old['delivery_notes']) ?></textarea>
                </div>

                <fieldset class="payment-group">
                    <legend>Payment Method</legend>

                    <div class="payment-options">
                        <?php foreach ($paymentMethods as $value => $label): ?>
                            <label class="payment-option">
                                <input
                                    type="radio"
                                    name="payment_method"
                                    value="<?= htmlspecialchars($value) ?>"
                                    <?= $old['payment_method'] === $value ? 'checked' : '' ?>
                                    <?= isset($errors['payment_method']) ? 'aria-invalid="true" aria-describedby="err-payment_method"' : '' ?>>
                                <?= htmlspecialchars($label) ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <?php if (isset($errors['payment_method'])): ?>
                        <span class="field-error" id="err-payment_method"><?= htmlspecialchars($errors['payment_method']) ?></span>
                    <?php endif; ?>
                </fieldset>

                <p class="checkout-manual-note">
                    Paystack lets you pay securely by card or Mobile Money
                    and confirms your payment automatically. Mobile Money
                    and Bank Transfer payments are verified manually by
                    our team before your order is confirmed.
                </p>

                <div class="checkout-actions">
                    <button type="submit" class="btn btn-primary">
                        Proceed
                    </button>
                    <a href="cart.php" class="btn btn-light">
                        Back to Cart
                    </a>
                </div>

            </form>
        </div>

    </div>

    <?php if (!empty($savedAddresses)): ?>
        <script>
            // Hide/disable the manual address fields while a saved
            // address is selected. Server-side resolution is the
            // authoritative check; this is convenience only.
            document.addEventListener('DOMContentLoaded', function () {
                var manualIds = [
                    'field-full_name',
                    'field-phone',
                    'field-location',
                    'field-city',
                    'field-delivery_address',
                    'field-delivery_notes'
                ];

                function applySavedSelection() {
                    var selected = document.querySelector(
                        'input[name="saved_address_id"]:checked'
                    );
                    var usingSaved = selected && selected.value !== '';

                    manualIds.forEach(function (id) {
                        var el = document.getElementById(id);
                        if (!el) {
                            return;
                        }
                        el.style.display = usingSaved ? 'none' : '';
                        el.querySelectorAll('input, textarea').forEach(
                            function (input) {
                                input.disabled = usingSaved;
                            }
                        );
                    });
                }

                document
                    .querySelectorAll('input[name="saved_address_id"]')
                    .forEach(function (radio) {
                        radio.addEventListener('change', applySavedSelection);
                    });

                applySavedSelection();
            });
        </script>
    <?php endif; ?>

</section>
