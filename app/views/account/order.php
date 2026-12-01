<section class="checkout-section section-container">

    <div class="section-heading">
        <span class="section-label">ORDER DETAILS</span>
        <h2>
            <?php if ($notFound): ?>
                Order Not Found
            <?php else: ?>
                Order <?= htmlspecialchars($order['order_number']) ?>
            <?php endif; ?>
        </h2>
        <p>
            <a href="orders.php">&larr; Back to My Orders</a>
        </p>
    </div>

    <?php foreach ($flashMessages as $flash): ?>
        <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endforeach; ?>

    <?php if ($notFound): ?>

        <div class="empty-products">
            <div class="empty-icon" aria-hidden="true">🔍</div>
            <h3>Order not found</h3>
            <p>The order you requested does not exist or does not
               belong to your account.</p>
            <a href="orders.php" class="btn btn-primary">Back to My Orders</a>
        </div>

    <?php else: ?>

        <!-- ORDER HEADER -->
        <div class="checkout-summary">
            <h3>Order Summary</h3>

            <div class="cart-table">
                <div class="cart-row">
                    <div class="cart-col cart-col-product">Order Number</div>
                    <div class="cart-col cart-col-subtotal">
                        <strong><?= htmlspecialchars($order['order_number']) ?></strong>
                    </div>
                </div>
                <div class="cart-row">
                    <div class="cart-col cart-col-product">Order Date</div>
                    <div class="cart-col cart-col-subtotal">
                        <?= htmlspecialchars($order['created_at']) ?>
                    </div>
                </div>
                <div class="cart-row">
                    <div class="cart-col cart-col-product">Order Status</div>
                    <div class="cart-col cart-col-subtotal">
                        <span class="status-badge status-<?= htmlspecialchars($order['order_status']) ?>">
                            <?= htmlspecialchars(ucfirst($order['order_status'])) ?>
                        </span>
                    </div>
                </div>
                <div class="cart-row">
                    <div class="cart-col cart-col-product">Payment Status</div>
                    <div class="cart-col cart-col-subtotal">
                        <span class="status-badge pay-<?= htmlspecialchars($order['payment_status']) ?>">
                            <?= htmlspecialchars(ucfirst($order['payment_status'])) ?>
                        </span>
                    </div>
                </div>
                <?php if (!empty($payments)): ?>
                    <div class="cart-row">
                        <div class="cart-col cart-col-product">Payment Method</div>
                        <div class="cart-col cart-col-subtotal">
                            <?= htmlspecialchars(implode(', ', array_unique(array_map(
                                static function (array $p): string {
                                    if ($p['payment_method'] === 'paystack'
                                        || $p['payment_provider'] === 'paystack') {
                                        return 'Paystack';
                                    }
                                    return ucfirst(str_replace('_', ' ', $p['payment_method']));
                                },
                                $payments
                            )))) ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($payable): ?>
            <div class="checkout-summary">
                <h3>Payment</h3>
                <p class="checkout-shipping-note">
                    This order can be paid online with Paystack (card or
                    Mobile Money).
                </p>
                <p>
                    <a href="../pay.php?id=<?= (int) $order['id'] ?>" class="btn btn-primary">
                        Complete Payment
                    </a>
                </p>
            </div>
        <?php endif; ?>

        <!-- ITEMS -->
        <div class="checkout-summary">
            <h3>Items Ordered</h3>

            <div class="cart-table">
                <div class="cart-row cart-header">
                    <div class="cart-col cart-col-product">Product</div>
                    <div class="cart-col cart-col-version">Version</div>
                    <div class="cart-col cart-col-size">Size</div>
                    <div class="cart-col cart-col-quantity">Qty</div>
                    <div class="cart-col cart-col-subtotal">Unit Price</div>
                    <div class="cart-col cart-col-subtotal">Line Total</div>
                </div>

                <?php foreach ($orderItems as $item): ?>
                    <div class="cart-row">
                        <div class="cart-col cart-col-product">
                            <span class="cart-product-name">
                                <?= htmlspecialchars($item['product_name']) ?>
                            </span>
                        </div>
                        <div class="cart-col cart-col-version">
                            <?= htmlspecialchars(ucfirst((string) $item['jersey_version'])) ?>
                        </div>
                        <div class="cart-col cart-col-size">
                            <?= htmlspecialchars((string) $item['jersey_size']) ?>
                        </div>
                        <div class="cart-col cart-col-quantity">
                            <?= (int) $item['quantity'] ?>
                        </div>
                        <div class="cart-col cart-col-subtotal">
                            <?= htmlspecialchars($order['currency']) ?>
                            <?= number_format((float) $item['unit_price'], 2) ?>
                        </div>
                        <div class="cart-col cart-col-subtotal">
                            <?= number_format((float) $item['line_total'], 2) ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- TOTALS -->
        <div class="checkout-summary">
            <h3>Totals</h3>

            <div class="cart-table">
                <div class="cart-row">
                    <div class="cart-col cart-col-product">Subtotal</div>
                    <div class="cart-col cart-col-subtotal">
                        <?= htmlspecialchars($order['currency']) ?>
                        <?= number_format((float) $order['subtotal'], 2) ?>
                    </div>
                </div>
                <div class="cart-row">
                    <div class="cart-col cart-col-product">Shipping Fee</div>
                    <div class="cart-col cart-col-subtotal">
                        <?= htmlspecialchars($order['currency']) ?>
                        <?= number_format((float) $order['shipping_fee'], 2) ?>
                    </div>
                </div>
                <div class="cart-row">
                    <div class="cart-col cart-col-product">Customization Fee</div>
                    <div class="cart-col cart-col-subtotal">
                        <?= htmlspecialchars($order['currency']) ?>
                        <?= number_format((float) $order['customization_fee'], 2) ?>
                    </div>
                </div>
                <div class="cart-row cart-total-row">
                    <div class="cart-col cart-col-product"><strong>Total</strong></div>
                    <div class="cart-col cart-col-subtotal">
                        <strong>
                            <?= htmlspecialchars($order['currency']) ?>
                            <?= number_format((float) $order['total_amount'], 2) ?>
                        </strong>
                    </div>
                </div>
            </div>
        </div>

        <!-- DELIVERY & CONTACT -->
        <div class="checkout-summary">
            <h3>Delivery &amp; Contact</h3>

            <div class="cart-table">
                <div class="cart-row">
                    <div class="cart-col cart-col-product">Name</div>
                    <div class="cart-col cart-col-subtotal">
                        <?= htmlspecialchars($order['customer_name']) ?>
                    </div>
                </div>
                <div class="cart-row">
                    <div class="cart-col cart-col-product">Email</div>
                    <div class="cart-col cart-col-subtotal">
                        <?= htmlspecialchars($order['customer_email'] ?? '—') ?>
                    </div>
                </div>
                <div class="cart-row">
                    <div class="cart-col cart-col-product">Phone</div>
                    <div class="cart-col cart-col-subtotal">
                        <?= htmlspecialchars($order['customer_phone']) ?>
                    </div>
                </div>
                <div class="cart-row">
                    <div class="cart-col cart-col-product">Delivery Address</div>
                    <div class="cart-col cart-col-subtotal">
                        <?= htmlspecialchars(
                            trim(
                                ($order['delivery_address'] ?? '')
                                . ', '
                                . ($order['delivery_city'] ?? '')
                                . ', '
                                . ($order['delivery_region'] ? $order['delivery_region'] . ', ' : '')
                                . ($order['delivery_country'] ?? '')
                            )
                        ) ?>
                    </div>
                </div>
                <?php if (!empty($order['delivery_notes'])): ?>
                    <div class="cart-row">
                        <div class="cart-col cart-col-product">Delivery Notes</div>
                        <div class="cart-col cart-col-subtotal">
                            <?= nl2br(htmlspecialchars($order['delivery_notes'])) ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- STATUS HISTORY -->
        <div class="checkout-summary">
            <h3>Order Progress</h3>

            <?php if (empty($history)): ?>
                <p class="checkout-shipping-note">No updates yet.</p>
            <?php else: ?>
                <div class="cart-table">
                    <?php foreach ($history as $entry): ?>
                        <div class="cart-row">
                            <div class="cart-col cart-col-date">
                                <?= htmlspecialchars($entry['created_at']) ?>
                            </div>
                            <div class="cart-col cart-col-product">
                                <?php if ($entry['previous_status'] !== null): ?>
                                    <?= htmlspecialchars(ucfirst($entry['previous_status'])) ?>
                                    &rarr;
                                <?php else: ?>
                                    Order placed &rarr;
                                <?php endif; ?>
                                <strong><?= htmlspecialchars(ucfirst($entry['new_status'])) ?></strong>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

    <?php endif; ?>

</section>
