<section class="checkout-section section-container">

    <div class="section-heading">
        <span class="section-label">ORDER RECEIVED</span>
        <h2>Thank You!</h2>
    </div>

    <?php foreach ($flashMessages as $flash): ?>
        <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endforeach; ?>

    <?php if ($order): ?>

        <div class="order-confirmation">

            <p class="order-confirmation-number">
                Order Number: <strong><?= htmlspecialchars($order['order_number']) ?></strong>
            </p>

            <p>
                Hello <?= htmlspecialchars($order['customer_name']) ?>, your
                order has been received and is awaiting confirmation.
            </p>

            <?php
            $isPaystackOrder = $latestPayment !== null
                && ($latestPayment['payment_method'] === 'paystack'
                    || $latestPayment['payment_provider'] === 'paystack');
            ?>
            <?php if ($order['payment_status'] !== 'paid'): ?>
                <div class="flash-message flash-success" role="status">
                    <?php if ($isPaystackOrder): ?>
                        Your order is reserved. Complete your payment with
                        Paystack (card or Mobile Money) to confirm it.
                    <?php elseif ($order['payment_status'] === 'unpaid'): ?>
                        Payment will be collected on delivery (Cash on Delivery).
                    <?php else: ?>
                        Your payment is pending manual verification. We will
                        contact you once it has been confirmed.
                    <?php endif; ?>
                </div>
                <?php if ($isPaystackOrder): ?>
                    <p>
                        <a href="pay.php?id=<?= (int) $order['id'] ?>" class="btn btn-primary">
                            Complete Payment
                        </a>
                    </p>
                <?php endif; ?>
            <?php endif; ?>

            <h3>Items Ordered</h3>

            <div class="cart-table">
                <div class="cart-row cart-header">
                    <div class="cart-col cart-col-product">Product</div>
                    <div class="cart-col cart-col-version">Version</div>
                    <div class="cart-col cart-col-size">Size</div>
                    <div class="cart-col cart-col-quantity">Qty</div>
                    <div class="cart-col cart-col-subtotal">Total</div>
                </div>

                <?php foreach ($orderItems as $item): ?>
                    <div class="cart-row">
                        <div class="cart-col cart-col-product">
                            <span class="cart-product-name">
                                <?= htmlspecialchars($item['product_name']) ?>
                            </span>
                        </div>
                        <div class="cart-col cart-col-version">
                            <?= htmlspecialchars(ucfirst($item['jersey_version'])) ?>
                        </div>
                        <div class="cart-col cart-col-size">
                            <?= htmlspecialchars($item['jersey_size']) ?>
                        </div>
                        <div class="cart-col cart-col-quantity">
                            <?= (int) $item['quantity'] ?>
                        </div>
                        <div class="cart-col cart-col-subtotal">
                            <?= htmlspecialchars($order['currency']) ?>
                            <?= number_format((float) $item['line_total'], 2) ?>
                        </div>
                    </div>
                <?php endforeach; ?>

                <div class="cart-row cart-total-row">
                    <div class="cart-col cart-col-product">Shipping</div>
                    <div class="cart-col cart-col-version"></div>
                    <div class="cart-col cart-col-size"></div>
                    <div class="cart-col cart-col-quantity"></div>
                    <div class="cart-col cart-col-subtotal">
                        <?= htmlspecialchars($order['currency']) ?>
                        <?= number_format((float) $order['shipping_fee'], 2) ?>
                    </div>
                </div>

                <div class="cart-row cart-total-row">
                    <div class="cart-col cart-col-product"><strong>Total</strong></div>
                    <div class="cart-col cart-col-version"></div>
                    <div class="cart-col cart-col-size"></div>
                    <div class="cart-col cart-col-quantity"></div>
                    <div class="cart-col cart-col-subtotal">
                        <strong>
                            <?= htmlspecialchars($order['currency']) ?>
                            <?= number_format((float) $order['total_amount'], 2) ?>
                        </strong>
                    </div>
                </div>
            </div>

            <p class="checkout-shipping-note">
                Your order has been received. If you need any assistance
                with your order, please contact KalkeJersey by phone or
                email — details are available on our
                <a href="contact.php">Contact page</a>.
            </p>

        </div>

    <?php else: ?>

        <div class="empty-products">
            <div class="empty-icon" aria-hidden="true">✅</div>
            <h3>Order received</h3>
            <p>Thank you for your purchase. If you need order details,
               please contact us with your order number.</p>
            <a href="index.php" class="btn btn-primary">
                Continue Shopping
            </a>
        </div>

    <?php endif; ?>

</section>
