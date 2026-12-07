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
    </div>

    <p>
        <a href="orders.php" class="btn btn-light">&larr; Back to Orders</a>
    </p>

    <?php foreach ($flashMessages as $flash): ?>
        <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endforeach; ?>

    <?php
    $reconcileAlerts = array_values(array_filter(
        $history ?? [],
        static fn (array $h): bool => str_contains(
            (string) ($h['notes'] ?? ''),
            'Paystack reconciliation alert'
        )
    ));
    ?>
    <?php foreach ($reconcileAlerts as $alert): ?>
        <div class="flash-message flash-error" role="alert">
            <strong>Paystack reconciliation required:</strong>
            <?= htmlspecialchars($alert['notes']) ?>
            Recorded <?= htmlspecialchars($alert['created_at'] ?? '') ?>.
            Order and payment status are unchanged — verify in the
            Paystack dashboard and reconcile manually.
        </div>
    <?php endforeach; ?>

    <?php if ($notFound): ?>

        <div class="empty-products">
            <div class="empty-icon">🔍</div>
            <h3>Order not found</h3>
            <p>The order you requested does not exist or the link is invalid.</p>
            <a href="orders.php" class="btn btn-primary">Back to Orders</a>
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
            </div>
        </div>

        <!-- ORDER STATUS MANAGEMENT -->
        <?php if (!empty($allowedTransitions)): ?>
            <div class="checkout-summary">
                <h3>Update Order Status</h3>
                <p class="checkout-shipping-note">
                    Current status:
                    <strong><?= htmlspecialchars(ucfirst($order['order_status'])) ?></strong>
                </p>

                <form
                    method="post"
                    action="order_status.php"
                    class="checkout-form"
                    id="order-status-form">
                    <?= csrf_field() ?>
                    <input
                        type="hidden"
                        name="order_id"
                        value="<?= (int) $order['id'] ?>">

                    <div class="checkout-field">
                        <label for="new_status">New Status</label>
                        <select id="new_status" name="new_status" required>
                            <option value="">Select a status…</option>
                            <?php foreach ($allowedTransitions as $transition): ?>
                                <option value="<?= htmlspecialchars($transition) ?>">
                                    <?= htmlspecialchars(ucfirst($transition)) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="checkout-field">
                        <label for="note">Note (optional)</label>
                        <input
                            type="text"
                            id="note"
                            name="note"
                            maxlength="500">
                    </div>

                    <div class="checkout-field">
                        <label for="cancel_reason">
                            Cancellation Reason (required when cancelling)
                        </label>
                        <input
                            type="text"
                            id="cancel_reason"
                            name="cancel_reason"
                            maxlength="500">
                    </div>

                    <div class="checkout-actions">
                        <button type="submit" class="btn btn-primary">
                            Update Status
                        </button>
                    </div>
                </form>

                <script>
                    document
                        .getElementById('order-status-form')
                        .addEventListener('submit', function (event) {
                            var status = document
                                .getElementById('new_status').value;

                            if (status === 'cancelled'
                                && !window.confirm(
                                    'Cancel this order? Stock will be '
                                    + 'restored to the variants. This '
                                    + 'cannot be undone.'
                                )) {
                                event.preventDefault();
                            }
                        });
                </script>
            </div>
        <?php endif; ?>

        <!-- CUSTOMER & DELIVERY -->
        <div class="checkout-summary">
            <h3>Customer &amp; Delivery Information</h3>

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

        <!-- ORDER ITEMS -->
        <div class="checkout-summary">
            <h3>Items Ordered</h3>

            <div class="cart-table">
                <div class="cart-row cart-header">
                    <div class="cart-col cart-col-product">Product</div>
                    <div class="cart-col cart-col-version">Version</div>
                    <div class="cart-col cart-col-size">Size</div>
                    <div class="cart-col cart-col-quantity">Qty</div>
                    <div class="cart-col cart-col-subtotal">Unit Price</div>
                    <div class="cart-col cart-col-subtotal">Customization</div>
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
                            <?= number_format((float) $item['customization_fee'], 2) ?>
                        </div>
                        <div class="cart-col cart-col-subtotal">
                            <?= number_format((float) $item['line_total'], 2) ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- FINANCIAL TOTALS -->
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

        <!-- PAYMENTS -->
        <div class="checkout-summary">
            <h3>Payments</h3>

            <?php if (empty($payments)): ?>
                <p class="checkout-shipping-note">No payment records.</p>
            <?php else: ?>
                <div class="cart-table">
                    <div class="cart-row cart-header">
                        <div class="cart-col cart-col-version">Method</div>
                        <div class="cart-col cart-col-size">Status</div>
                        <div class="cart-col cart-col-subtotal">Amount</div>
                        <div class="cart-col cart-col-product">Reference</div>
                        <div class="cart-col cart-col-product">Provider</div>
                        <div class="cart-col cart-col-date">Paid At</div>
                        <div class="cart-col cart-col-date">Actions</div>
                    </div>

                    <?php foreach ($payments as $payment): ?>
                        <div class="cart-row">
                            <div class="cart-col cart-col-version">
                                <?= htmlspecialchars(ucfirst(str_replace('_', ' ', $payment['payment_method']))) ?>
                            </div>
                            <div class="cart-col cart-col-size">
                                <span class="status-badge pay-<?= htmlspecialchars($payment['payment_status']) ?>">
                                    <?= htmlspecialchars(ucfirst($payment['payment_status'])) ?>
                                </span>
                            </div>
                            <div class="cart-col cart-col-subtotal">
                                <?= htmlspecialchars($payment['currency']) ?>
                                <?= number_format((float) $payment['amount'], 2) ?>
                            </div>
                            <div class="cart-col cart-col-product">
                                <?= htmlspecialchars($payment['transaction_reference'] ?? '—') ?>
                            </div>
                            <div class="cart-col cart-col-product">
                                <?= htmlspecialchars($payment['payment_provider'] ?? '—') ?>
                            </div>
                            <div class="cart-col cart-col-date">
                                <?= htmlspecialchars($payment['paid_at'] ?? '—') ?>
                            </div>
                            <div class="cart-col cart-col-date">
                                <?php
                                $isPaystack = $payment['payment_method'] === 'paystack'
                                    || $payment['payment_provider'] === 'paystack';
                                ?>
                                <?php if ($isPaystack): ?>
                                    <span class="checkout-shipping-note">
                                        Settled automatically via Paystack —
                                        manual verification is disabled.
                                    </span>
                                <?php elseif ($payment['payment_status'] === 'pending'
                                    && $order['order_status'] !== 'cancelled'): ?>
                                    <form
                                        method="post"
                                        action="payment_action.php"
                                        class="payment-action-form">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="order_id" value="<?= (int) $order['id'] ?>">
                                        <input type="hidden" name="payment_id" value="<?= (int) $payment['id'] ?>">
                                        <input type="hidden" name="action" value="verify">

                                        <input
                                            type="text"
                                            name="transaction_reference"
                                            maxlength="150"
                                            aria-label="Transaction reference (optional)"
                                            placeholder="Reference (optional)">
                                        <input
                                            type="text"
                                            name="payment_provider"
                                            maxlength="100"
                                            aria-label="Payment provider (optional)"
                                            placeholder="Provider (optional)">

                                        <label class="payment-ack">
                                            <input
                                                type="checkbox"
                                                name="confirm_evidence"
                                                value="1"
                                                required>
                                            <?= $payment['payment_method'] === 'cash_on_delivery'
                                                ? 'I confirm the cash was actually received.'
                                                : 'I have manually checked and verified the transaction evidence.' ?>
                                        </label>

                                        <button type="submit" class="btn btn-primary btn-small">
                                            <?= $payment['payment_method'] === 'cash_on_delivery'
                                                ? 'Confirm Cash Received'
                                                : 'Verify Payment' ?>
                                        </button>
                                    </form>

                                    <form
                                        method="post"
                                        action="payment_action.php"
                                        class="payment-action-form"
                                        onsubmit="return confirm('Mark this payment as failed?');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="order_id" value="<?= (int) $order['id'] ?>">
                                        <input type="hidden" name="payment_id" value="<?= (int) $payment['id'] ?>">
                                        <input type="hidden" name="action" value="fail">

                                        <input
                                            type="text"
                                            name="reason"
                                            maxlength="500"
                                            aria-label="Payment failure reason (required)"
                                            placeholder="Failure reason (required)"
                                            required>

                                        <button type="submit" class="btn btn-light btn-small">
                                            Mark Failed
                                        </button>
                                    </form>
                                <?php else: ?>
                                    &mdash;
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- REFUNDS -->
        <div class="checkout-summary">
            <h3>Refunds</h3>

            <?php if (empty($refunds)): ?>
                <p class="checkout-shipping-note">No refunds recorded for this order.</p>
            <?php else: ?>
                <div class="cart-table" style="margin-bottom:15px;">
                    <div class="cart-row cart-header">
                        <div class="cart-col cart-col-order">Date</div>
                        <div class="cart-col cart-col-subtotal">Amount</div>
                        <div class="cart-col cart-col-date">Status</div>
                        <div class="cart-col cart-col-product">Reason</div>
                        <div class="cart-col cart-col-size">Actions</div>
                    </div>
                    <?php foreach ($refunds as $refund): ?>
                        <div class="cart-row">
                            <div class="cart-col cart-col-order"><small><?= htmlspecialchars($refund['created_at']) ?></small></div>
                            <div class="cart-col cart-col-subtotal">GHS <?= number_format((float) $refund['amount'], 2) ?></div>
                            <div class="cart-col cart-col-date">
                                <span class="status-badge status-<?= $refund['status'] === 'completed' ? 'delivered' : ($refund['status'] === 'failed' || $refund['status'] === 'cancelled' ? 'cancelled' : 'pending') ?>">
                                    <?= htmlspecialchars(ucfirst($refund['status'])) ?>
                                </span>
                                <?php if ($refund['provider_reference']): ?><br><small>ref: <?= htmlspecialchars($refund['provider_reference']) ?></small><?php endif; ?>
                            </div>
                            <div class="cart-col cart-col-product"><small><?= htmlspecialchars($refund['reason']) ?></small></div>
                            <div class="cart-col cart-col-size">
                                <?php if (in_array($refund['status'], ['pending', 'processing'], true)): ?>
                                    <form method="post" action="refund_action.php" class="payment-action-form">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="order_id" value="<?= (int) $order['id'] ?>">
                                        <input type="hidden" name="refund_id" value="<?= (int) $refund['id'] ?>">
                                        <input type="hidden" name="refund_action" value="advance">
                                        <?php if ($refund['status'] === 'processing'): ?>
                                            <input type="text" name="provider_reference" maxlength="150"
                                                   placeholder="Provider ref"
                                                   aria-label="Provider reference">
                                            <button type="submit" name="advance" value="completed" class="btn btn-primary btn-small">Confirm Completed</button>
                                            <button type="submit" name="advance" value="failed" class="btn btn-light btn-small">Mark Failed</button>
                                        <?php else: ?>
                                            <button type="submit" name="advance" value="processing" class="btn btn-light btn-small">Mark Processing</button>
                                            <button type="submit" name="advance" value="cancelled" class="btn btn-light btn-small">Cancel</button>
                                        <?php endif; ?>
                                    </form>
                                <?php else: ?>
                                    <small>by <?= htmlspecialchars((string) ($refund['initiated_by_name'] ?? 'admin')) ?></small>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php foreach ($payments as $payment): ?>
                <?php
                $remaining = $refundableByPayment[(int) $payment['id']] ?? null;
                if ($remaining === null || Money::compare($remaining, '0') <= 0) {
                    continue;
                }
                ?>
                <form method="post" action="refund_action.php" class="payment-action-form"
                      onsubmit="return confirm('Initiate a refund of GHS <?= htmlspecialchars($remaining) ?> on payment #<?= (int) $payment['id'] ?>?');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="order_id" value="<?= (int) $order['id'] ?>">
                    <input type="hidden" name="payment_id" value="<?= (int) $payment['id'] ?>">
                    <input type="hidden" name="refund_action" value="create">
                    <input type="number" name="amount" step="0.01" min="0.01"
                           max="<?= htmlspecialchars($remaining) ?>" required
                           value="<?= htmlspecialchars($remaining) ?>"
                           aria-label="Refund amount"
                           style="width:110px;" title="Refundable: GHS <?= htmlspecialchars($remaining) ?>">
                    <input type="text" name="reason" maxlength="255" required
                           placeholder="Refund reason"
                           aria-label="Refund reason"
                           style="width:200px;">
                    <button type="submit" class="btn btn-light btn-small">Initiate Refund</button>
                </form>
            <?php endforeach; ?>
            <p class="checkout-shipping-note">
                Refunds are manual: initiate → mark processing → confirm completed with the
                provider reference. A payment becomes <em>refunded</em> only when completed
                refunds cover its full amount; partial refunds keep it successful.
                <?php if (count(array_filter($payments, static function ($p) {
                    return $p['payment_method'] === 'paystack'
                        || $p['payment_provider'] === 'paystack';
                })) > 0): ?>
                    <br><strong>Note:</strong> these records are internal refund
                    tracking only — completing a refund here does <em>not</em>
                    send money back through Paystack. Return funds via the
                    Paystack dashboard or your usual process, then record the
                    provider reference here.
                <?php endif; ?>
            </p>
        </div>

        <!-- PAYSTACK PAYMENT ATTEMPTS -->
        <?php if (!empty($paystackAttempts)): ?>
            <?php
            $successfulAttempts = array_filter(
                $paystackAttempts,
                static fn (array $a): bool => $a['status'] === 'successful'
            );
            $reviewAttempts = array_filter(
                $paystackAttempts,
                static fn (array $a): bool => $a['status'] === 'review_required'
            );
            $suspicious = count($successfulAttempts) > 1
                || count($reviewAttempts) > 0;
            ?>
            <div class="checkout-summary">
                <h3>Paystack Payment Attempts</h3>
                <?php foreach ($reviewAttempts as $attempt): ?>
                    <div class="flash-message flash-error" role="alert">
                        <strong>Duplicate / unmatched charge requires
                        review:</strong> Paystack verified this charge as
                        <em>successful</em> but it could not be settled
                        against this order.
                        <ul>
                            <li>Attempt reference:
                                <code><?= htmlspecialchars($attempt['reference']) ?></code></li>
                            <li>Paystack provider reference:
                                <code><?= htmlspecialchars($attempt['provider_reference'] ?? '—') ?></code></li>
                            <li>Amount:
                                GH₵<?= number_format(((int) $attempt['amount_pesewas']) / 100, 2) ?></li>
                            <li>Reason:
                                <?= htmlspecialchars($attempt['error_message'] ?? '') ?></li>
                        </ul>
                        The order was <strong>not</strong> paid a second
                        time and the original payment is unchanged. Check
                        the Paystack dashboard for this transaction — if
                        the customer was charged, issue a refund there
                        manually, then record it under Refunds. Do not
                        refund automatically.
                    </div>
                <?php endforeach; ?>
                <?php if ($suspicious && count($reviewAttempts) === 0): ?>
                    <div class="flash-message flash-error" role="alert">
                        <strong>Attention:</strong> more than one Paystack
                        attempt settled successfully for this order. The
                        customer may have been charged twice — investigate
                        and refund the duplicate via Paystack.
                    </div>
                <?php endif; ?>
                <div class="cart-table">
                    <div class="cart-row cart-header">
                        <div class="cart-col cart-col-date">Date</div>
                        <div class="cart-col cart-col-version">Reference</div>
                        <div class="cart-col cart-col-size">Status</div>
                        <div class="cart-col cart-col-product">Provider Ref</div>
                    </div>
                    <?php foreach ($paystackAttempts as $attempt): ?>
                        <div class="cart-row">
                            <div class="cart-col cart-col-date">
                                <?= htmlspecialchars($attempt['created_at']) ?>
                            </div>
                            <div class="cart-col cart-col-version">
                                <?= htmlspecialchars($attempt['reference']) ?>
                            </div>
                            <div class="cart-col cart-col-size">
                                <span class="status-badge pay-<?= htmlspecialchars($attempt['status']) ?>">
                                    <?= htmlspecialchars(ucfirst($attempt['status'])) ?>
                                </span>
                                <?php if (!empty($attempt['error_message'])): ?>
                                    <br><small><?= htmlspecialchars($attempt['error_message']) ?></small>
                                <?php endif; ?>
                            </div>
                            <div class="cart-col cart-col-product">
                                <?= htmlspecialchars($attempt['provider_reference'] ?? '—') ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <p class="checkout-shipping-note">
                    Attempts are created automatically when a customer starts
                    or retries Paystack payment. Only server-verified
                    successful transactions settle the order.
                </p>
            </div>
        <?php endif; ?>

        <!-- STATUS HISTORY -->
        <div class="checkout-summary">
            <h3>Status History</h3>

            <?php if (empty($history)): ?>
                <p class="checkout-shipping-note">No status changes recorded.</p>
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
                                <?php endif; ?>
                                <strong><?= htmlspecialchars(ucfirst($entry['new_status'])) ?></strong>
                                <?php if (!empty($entry['changed_by_name'])): ?>
                                    <br>
                                    <small>by <?= htmlspecialchars($entry['changed_by_name']) ?></small>
                                <?php endif; ?>
                                <?php if (!empty($entry['notes'])): ?>
                                    <br>
                                    <small><?= htmlspecialchars($entry['notes']) ?></small>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

    <?php endif; ?>

</section>
