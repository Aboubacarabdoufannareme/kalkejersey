<section class="checkout-section section-container">

    <div class="section-heading">
        <span class="section-label">CUSTOM JERSEYS</span>
        <h1>My Custom Requests</h1>
    </div>

    <?php foreach ($flashMessages as $flash): ?>
        <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endforeach; ?>

    <?php if ($requests === []): ?>
        <div class="empty-products">
            <div class="empty-icon">👕</div>
            <h3>No custom requests yet</h3>
            <p><a href="../custom-jersey.php">Request a custom jersey</a> and it will appear here.</p>
        </div>
    <?php else: ?>
        <?php foreach ($requests as $req): ?>
            <?php $pendingQuote = $pendingQuotes[(int) $req['id']] ?? null; ?>
            <div class="checkout-summary">
                <h3>
                    <?= htmlspecialchars($req['request_number']) ?>
                    <span class="status-badge status-<?= htmlspecialchars($req['status']) ?>">
                        <?= htmlspecialchars(ucfirst($req['status'])) ?>
                    </span>
                </h3>

                <div class="cart-table">
                    <div class="cart-row">
                        <div class="cart-col cart-col-product">Jersey</div>
                        <div class="cart-col cart-col-subtotal">
                            <?= htmlspecialchars(ucfirst($req['jersey_type'])) ?> —
                            <?= htmlspecialchars($req['team_name']) ?>
                            <?= $req['player_name'] ? ' / ' . htmlspecialchars($req['player_name']) : '' ?>
                            <?= $req['jersey_number'] ? ' #' . htmlspecialchars($req['jersey_number']) : '' ?>
                        </div>
                    </div>
                    <div class="cart-row">
                        <div class="cart-col cart-col-product">Size × Qty</div>
                        <div class="cart-col cart-col-subtotal">
                            <?= htmlspecialchars($req['size']) ?> × <?= (int) $req['quantity'] ?>
                        </div>
                    </div>
                    <div class="cart-row">
                        <div class="cart-col cart-col-product">Submitted</div>
                        <div class="cart-col cart-col-subtotal"><?= htmlspecialchars($req['created_at']) ?></div>
                    </div>
                    <?php if ($req['converted_order_id'] !== null): ?>
                        <div class="cart-row">
                            <div class="cart-col cart-col-product">Order</div>
                            <div class="cart-col cart-col-subtotal">
                                <a href="order.php?id=<?= (int) $req['converted_order_id'] ?>">View order</a>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if ($pendingQuote !== null): ?>
                    <div class="flash-message flash-success" role="status" style="margin-top:12px;">
                        <strong>Quotation received:</strong>
                        GHS <?= number_format((float) $pendingQuote['quoted_price'], 2) ?>
                        <?php if (!empty($pendingQuote['description'])): ?>
                            <br><small><?= nl2br(htmlspecialchars($pendingQuote['description'])) ?></small>
                        <?php endif; ?>
                    </div>
                    <form method="post" action="requests.php" class="checkout-actions" style="margin-top:10px;">
                        <?= csrf_field() ?>
                        <input type="hidden" name="respond_quote" value="1">
                        <input type="hidden" name="request_id" value="<?= (int) $req['id'] ?>">
                        <button type="submit" name="response" value="accepted" class="btn btn-primary">
                            Accept Quotation
                        </button>
                        <button type="submit" name="response" value="rejected" class="btn btn-light">
                            Decline
                        </button>
                    </form>
                <?php elseif ($req['quoted_price'] !== null && $pendingQuote === null && $req['status'] === 'quoted'): ?>
                    <p class="checkout-shipping-note" style="margin-top:10px;">
                        Latest quotation: GHS <?= number_format((float) $req['quoted_price'], 2) ?>
                        — awaiting our team.
                    </p>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>

</section>
