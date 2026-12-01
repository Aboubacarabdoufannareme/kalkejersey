<section class="cart-section section-container">

    <div class="section-heading">
        <span class="section-label">YOUR SELECTION</span>
        <h2>Your Cart</h2>
    </div>

    <?php foreach ($flashMessages as $flash): ?>
        <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endforeach; ?>

    <?php if (empty($cartItems)): ?>

        <div class="empty-products">
            <div class="empty-icon" aria-hidden="true">🛒</div>
            <h3>Your cart is empty</h3>
            <p>Looks like you haven't added any jerseys yet.</p>
            <a href="index.php#featured-products" class="btn btn-primary">
                Continue Shopping
            </a>
        </div>

    <?php else: ?>

        <div class="cart-table">

            <div class="cart-row cart-header">
                <div class="cart-col cart-col-product">Product</div>
                <div class="cart-col cart-col-version">Version</div>
                <div class="cart-col cart-col-size">Size</div>
                <div class="cart-col cart-col-price">Price</div>
                <div class="cart-col cart-col-quantity">Quantity</div>
                <div class="cart-col cart-col-subtotal">Subtotal</div>
                <div class="cart-col cart-col-actions"></div>
            </div>

            <?php foreach ($cartItems as $item): ?>
                <?php
                $lineTotal = (float) $item['price'] * (int) $item['quantity'];
                ?>
                <div class="cart-row">

                    <div class="cart-col cart-col-product">
                        <div class="cart-product">
                            <?php if (!empty($item['image_path'])): ?>
                                <img
                                    class="cart-product-image"
                                    src="<?= htmlspecialchars($item['image_path']) ?>"
                                    alt="<?= htmlspecialchars($item['product_name']) ?>">
                            <?php else: ?>
                                <div class="cart-product-image cart-product-placeholder">
                                    <span aria-hidden="true">👕</span>
                                </div>
                            <?php endif; ?>

                            <span class="cart-product-name">
                                <?= htmlspecialchars($item['product_name']) ?>
                            </span>
                        </div>
                    </div>

                    <div class="cart-col cart-col-version">
                        <?= htmlspecialchars(ucfirst($item['version'])) ?>
                    </div>

                    <div class="cart-col cart-col-size">
                        <?= htmlspecialchars($item['size']) ?>
                    </div>

                    <div class="cart-col cart-col-price">
                        GHS <?= number_format((float) $item['price'], 2) ?>
                    </div>

                    <div class="cart-col cart-col-quantity">
                        <form
                            method="post"
                            action="cart.php?action=update"
                            class="cart-quantity-form">
                            <?= csrf_field() ?>
                            <input
                                type="hidden"
                                name="cart_item_id"
                                value="<?= (int) $item['cart_item_id'] ?>">

                            <input
                                type="number"
                                name="quantity"
                                value="<?= (int) $item['quantity'] ?>"
                                min="1"
                                aria-label="Quantity for <?= htmlspecialchars($item['product_name']) ?>"
                                class="cart-quantity-input">

                            <button type="submit" class="cart-update-btn">
                                Update
                            </button>
                        </form>
                    </div>

                    <div class="cart-col cart-col-subtotal">
                        GHS <?= number_format($lineTotal, 2) ?>
                    </div>

                    <div class="cart-col cart-col-actions">
                        <form
                            method="post"
                            action="cart.php?action=remove"
                            onsubmit="return confirm('Remove this item from your cart?');">
                            <?= csrf_field() ?>
                            <input
                                type="hidden"
                                name="cart_item_id"
                                value="<?= (int) $item['cart_item_id'] ?>">

                            <button type="submit" class="cart-remove-btn">
                                Remove
                            </button>
                        </form>
                    </div>

                </div>
            <?php endforeach; ?>

            <div class="cart-row cart-total-row">
                <div class="cart-col cart-col-product"><strong>Total</strong></div>
                <div class="cart-col cart-col-version"></div>
                <div class="cart-col cart-col-size"></div>
                <div class="cart-col cart-col-price"></div>
                <div class="cart-col cart-col-quantity"></div>
                <div class="cart-col cart-col-subtotal">
                    <strong>GHS <?= number_format($cartTotal, 2) ?></strong>
                </div>
                <div class="cart-col cart-col-actions"></div>
            </div>

        </div>

        <div class="cart-actions">
            <a href="checkout.php" class="btn btn-primary">
                Proceed to Checkout
            </a>
            <a href="index.php#featured-products" class="btn btn-light">
                Continue Shopping
            </a>
        </div>

    <?php endif; ?>

</section>
