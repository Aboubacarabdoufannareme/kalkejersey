<section class="checkout-section section-container">

    <div class="section-heading">
        <span class="section-label">CUSTOM JERSEY REQUEST</span>
        <h2>
            <?php if ($notFound): ?>
                Request Not Found
            <?php else: ?>
                <?= htmlspecialchars($request['request_number']) ?>
            <?php endif; ?>
        </h2>
        <p>
            <a href="custom-requests.php">&larr; Back to Custom Requests</a>
        </p>
    </div>

    <?php foreach ($flashMessages as $flash): ?>
        <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endforeach; ?>

    <?php if ($notFound): ?>

        <div class="empty-products">
            <div class="empty-icon">🔍</div>
            <h3>Request not found</h3>
            <p>The request you requested does not exist.</p>
            <a href="custom-requests.php" class="btn btn-primary">Back to Custom Requests</a>
        </div>

    <?php else: ?>

        <!-- REQUEST DETAILS -->
        <div class="checkout-summary">
            <h3>Request Details</h3>

            <div class="cart-table">
                <div class="cart-row">
                    <div class="cart-col cart-col-product">Request Number</div>
                    <div class="cart-col cart-col-subtotal">
                        <strong><?= htmlspecialchars($request['request_number']) ?></strong>
                    </div>
                </div>
                <div class="cart-row">
                    <div class="cart-col cart-col-product">Submitted</div>
                    <div class="cart-col cart-col-subtotal">
                        <?= htmlspecialchars($request['created_at']) ?>
                    </div>
                </div>
                <div class="cart-row">
                    <div class="cart-col cart-col-product">Jersey Type</div>
                    <div class="cart-col cart-col-subtotal">
                        <?= htmlspecialchars(CustomRequest::JERSEY_TYPES[$request['jersey_type']] ?? $request['jersey_type']) ?>
                    </div>
                </div>
                <div class="cart-row">
                    <div class="cart-col cart-col-product">Team / Club</div>
                    <div class="cart-col cart-col-subtotal">
                        <?= htmlspecialchars($request['team_name']) ?>
                    </div>
                </div>
                <div class="cart-row">
                    <div class="cart-col cart-col-product">Name on Jersey</div>
                    <div class="cart-col cart-col-subtotal">
                        <?= $request['player_name'] !== null && $request['player_name'] !== ''
                            ? htmlspecialchars($request['player_name'])
                            : '—' ?>
                        <?= $request['jersey_number'] !== null && $request['jersey_number'] !== ''
                            ? ' (#' . htmlspecialchars($request['jersey_number']) . ')'
                            : '' ?>
                    </div>
                </div>
                <div class="cart-row">
                    <div class="cart-col cart-col-product">Size / Quantity</div>
                    <div class="cart-col cart-col-subtotal">
                        <?= htmlspecialchars($request['size']) ?>
                        × <?= (int) $request['quantity'] ?>
                    </div>
                </div>
                <?php if (!empty($request['instructions'])): ?>
                    <div class="cart-row">
                        <div class="cart-col cart-col-product">Instructions</div>
                        <div class="cart-col cart-col-subtotal">
                            <?= nl2br(htmlspecialchars($request['instructions'])) ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- CUSTOMER CONTACT -->
        <div class="checkout-summary">
            <h3>Customer Contact</h3>

            <div class="cart-table">
                <div class="cart-row">
                    <div class="cart-col cart-col-product">Name</div>
                    <div class="cart-col cart-col-subtotal">
                        <?= htmlspecialchars($request['customer_name']) ?>
                    </div>
                </div>
                <div class="cart-row">
                    <div class="cart-col cart-col-product">Email</div>
                    <div class="cart-col cart-col-subtotal">
                        <?= htmlspecialchars($request['customer_email']) ?>
                    </div>
                </div>
                <div class="cart-row">
                    <div class="cart-col cart-col-product">Phone</div>
                    <div class="cart-col cart-col-subtotal">
                        <?= htmlspecialchars($request['customer_phone']) ?>
                    </div>
                </div>
                <div class="cart-row">
                    <div class="cart-col cart-col-product">Account</div>
                    <div class="cart-col cart-col-subtotal">
                        <?= $request['user_id'] !== null
                            ? 'Registered customer (ID ' . (int) $request['user_id'] . ')'
                            : 'Guest' ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- QUOTATION -->
        <div class="checkout-summary">
            <h3>Quotation</h3>

            <?php if ($request['converted_order_id'] !== null): ?>
                <p class="checkout-shipping-note">
                    Converted to order
                    <a href="order.php?id=<?= (int) $request['converted_order_id'] ?>">
                        #<?= (int) $request['converted_order_id'] ?>
                    </a>
                </p>
            <?php endif; ?>

            <?php if ($quotes !== []): ?>
                <div class="cart-table" style="margin-bottom:15px;">
                    <div class="cart-row cart-header">
                        <div class="cart-col cart-col-order">Date</div>
                        <div class="cart-col cart-col-subtotal">Amount</div>
                        <div class="cart-col cart-col-date">Status</div>
                        <div class="cart-col cart-col-size">By</div>
                    </div>
                    <?php foreach ($quotes as $q): ?>
                        <div class="cart-row">
                            <div class="cart-col cart-col-order"><small><?= htmlspecialchars($q['created_at']) ?></small></div>
                            <div class="cart-col cart-col-subtotal">GHS <?= number_format((float) $q['quoted_price'], 2) ?></div>
                            <div class="cart-col cart-col-date">
                                <span class="status-badge status-<?= $q['status'] === 'accepted' ? 'delivered' : ($q['status'] === 'rejected' || $q['status'] === 'superseded' ? 'cancelled' : 'pending') ?>">
                                    <?= htmlspecialchars(ucfirst($q['status'])) ?>
                                </span>
                                <?php if ($q['responded_at']): ?><br><small>responded <?= htmlspecialchars($q['responded_at']) ?></small><?php endif; ?>
                            </div>
                            <div class="cart-col cart-col-size"><small><?= htmlspecialchars((string) ($q['quoted_by_name'] ?? '—')) ?></small></div>
                        </div>
                        <?php if (!empty($q['description'])): ?>
                            <div class="cart-row">
                                <div class="cart-col cart-col-product" style="flex-basis:100%;">
                                    <small><?= nl2br(htmlspecialchars($q['description'])) ?></small>
                                </div>
                            </div>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <p class="checkout-shipping-note">No quotations sent yet.</p>
            <?php endif; ?>

            <?php
            // Guest requests (no account) answer quotations through a
            // single-use link. Show the generator only while the latest
            // quote is still awaiting a response.
            $latestQuoteStatus = $quotes !== [] ? $quotes[0]['status'] : null;
            $isGuestRequest = $request['user_id'] === null;
            ?>
            <?php if ($isGuestRequest && $latestQuoteStatus === 'sent'
                && $request['converted_order_id'] === null): ?>
                <form method="post" action="custom-request.php?id=<?= (int) $request['id'] ?>" class="checkout-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="guest_link" value="1">
                    <p class="checkout-shipping-note">
                        This is a guest request — the customer has no account.
                        Generate a secure response link and share it with them
                        manually (no email is sent automatically). The link is
                        single-use and expires in <?= (int) CustomRequest::GUEST_TOKEN_TTL_HOURS / 24 ?> days.
                        Generating a new link revokes previous ones.
                    </p>
                    <div class="checkout-actions">
                        <button type="submit" class="btn btn-light">Generate Guest Response Link</button>
                    </div>
                </form>
            <?php elseif ($isGuestRequest && $latestQuoteStatus !== null): ?>
                <p class="checkout-shipping-note">
                    Guest quotation status:
                    <strong><?= htmlspecialchars(ucfirst($latestQuoteStatus)) ?></strong>
                    <?= $latestQuoteStatus === 'sent' ? '(awaiting guest response)' : '' ?>
                </p>
            <?php endif; ?>

            <?php if ($request['status'] !== 'completed' && $request['status'] !== 'rejected'
                && $request['converted_order_id'] === null): ?>
                <form method="post" action="custom-request.php?id=<?= (int) $request['id'] ?>" class="checkout-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="send_quote" value="1">
                    <div class="checkout-field-row">
                        <div class="checkout-field">
                            <label for="quoted_price">Quotation Amount (GHS) *</label>
                            <input type="number" id="quoted_price" name="quoted_price" step="0.01"
                                   min="0.01" max="999999.99" required>
                        </div>
                    </div>
                    <div class="checkout-field">
                        <label for="quoted_description">Quotation Notes (shown to customer)</label>
                        <textarea id="quoted_description" name="quoted_description" rows="3"
                                  maxlength="5000"
                                  placeholder="e.g. Includes printing, name and number"></textarea>
                    </div>
                    <div class="checkout-actions">
                        <button type="submit" class="btn btn-primary">Send Quotation</button>
                    </div>
                </form>
            <?php endif; ?>
        </div>

        <!-- CONVERT TO ORDER -->
        <?php
        $hasAcceptedQuote = false;
        foreach ($quotes as $q) {
            if ($q['status'] === 'accepted') { $hasAcceptedQuote = true; break; }
        }
        ?>
        <?php if ($hasAcceptedQuote && $request['converted_order_id'] === null): ?>
            <div class="checkout-summary">
                <h3>Convert to Order</h3>
                <p class="checkout-shipping-note">
                    The customer accepted a quotation. Enter the delivery details to create
                    an unpaid pending order — payment is collected through the normal order flow.
                </p>
                <form method="post" action="custom-request.php?id=<?= (int) $request['id'] ?>" class="checkout-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="convert_order" value="1">
                    <div class="checkout-field-row">
                        <div class="checkout-field">
                            <label for="delivery_phone">Delivery Phone</label>
                            <input type="text" id="delivery_phone" name="delivery_phone" maxlength="30"
                                   value="<?= htmlspecialchars($request['customer_phone']) ?>">
                        </div>
                        <div class="checkout-field">
                            <label for="delivery_country">Country *</label>
                            <input type="text" id="delivery_country" name="delivery_country" maxlength="100"
                                   value="Ghana" required>
                        </div>
                        <div class="checkout-field">
                            <label for="delivery_region">Region</label>
                            <input type="text" id="delivery_region" name="delivery_region" maxlength="100">
                        </div>
                    </div>
                    <div class="checkout-field-row">
                        <div class="checkout-field">
                            <label for="delivery_city">City *</label>
                            <input type="text" id="delivery_city" name="delivery_city" maxlength="100" required>
                        </div>
                        <div class="checkout-field">
                            <label for="shipping_fee">Shipping Fee (GHS)</label>
                            <input type="number" id="shipping_fee" name="shipping_fee" step="0.01"
                                   min="0" max="999999.99" value="0">
                        </div>
                    </div>
                    <div class="checkout-field">
                        <label for="delivery_address">Delivery Address *</label>
                        <textarea id="delivery_address" name="delivery_address" rows="2"
                                  maxlength="500" required></textarea>
                    </div>
                    <div class="checkout-field">
                        <label for="delivery_notes">Delivery Notes</label>
                        <input type="text" id="delivery_notes" name="delivery_notes" maxlength="1000">
                    </div>
                    <div class="checkout-actions">
                        <button type="submit" class="btn btn-primary"
                                onclick="return confirm('Create an order from this accepted quotation?');">
                            Create Order
                        </button>
                    </div>
                </form>
            </div>
        <?php endif; ?>

        <!-- STATUS & NOTES -->
        <div class="checkout-summary">
            <h3>Status &amp; Internal Notes</h3>

            <form method="post" action="custom-request.php?id=<?= (int) $request['id'] ?>" class="checkout-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="update_request">

                <div class="checkout-field">
                    <label for="status">Request Status</label>
                    <?php if ($request['status'] === 'completed'): ?>
                        <p class="checkout-shipping-note">
                            This request is completed — its status is set automatically
                            when the accepted quotation becomes an order.
                        </p>
                    <?php else: ?>
                        <select id="status" name="status">
                            <?php foreach (CustomRequest::STATUSES as $value => $label): ?>
                                <?php if ($value === 'completed') { continue; } ?>
                                <option
                                    value="<?= htmlspecialchars($value) ?>"
                                    <?= $formOld['status'] === $value ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($label) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    <?php endif; ?>
                </div>

                <div class="checkout-field">
                    <label for="admin_notes">Admin Notes (internal only — never shown to customers)</label>
                    <textarea
                        id="admin_notes"
                        name="admin_notes"
                        rows="5"><?= htmlspecialchars($formOld['admin_notes']) ?></textarea>
                </div>

                <div class="checkout-actions">
                    <button type="submit" class="btn btn-primary">Save Changes</button>
                    <a href="custom-requests.php" class="btn btn-light">Back to List</a>
                </div>
            </form>
        </div>

    <?php endif; ?>

</section>
