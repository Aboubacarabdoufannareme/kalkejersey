<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title><?= htmlspecialchars($pageTitle) ?></title>

    <link rel="stylesheet" href="assets/css/style.css">
</head>

<body>

    <a class="skip-link" href="#main-content">Skip to main content</a>

    <header class="site-header">
        <div class="header-container">

            <a href="index.php" class="logo">
                KALKE<span>JERSEY</span>
            </a>

            <nav class="main-nav">
                <a href="index.php"<?= $activeNav === 'home' ? ' aria-current="page"' : '' ?>>Home</a>
                <a href="shop.php" class="nav-shop"<?= $activeNav === 'shop' ? ' aria-current="page"' : '' ?>>Shop</a>
                <a href="custom-jersey.php"<?= $activeNav === 'custom' ? ' aria-current="page"' : '' ?>>Custom Jerseys</a>
                <a href="about.php"<?= $activeNav === 'about' ? ' aria-current="page"' : '' ?>>About Us</a>
                <a href="contact.php"<?= $activeNav === 'contact' ? ' aria-current="page"' : '' ?>>Contact</a>
            </nav>

            <div class="header-actions">
                <a href="cart.php" class="cart-link">Cart</a>
            </div>

        </div>
    </header>

    <main id="main-content">
        <section class="checkout-section section-container">

            <div class="section-heading">
                <span class="section-label">CUSTOM JERSEY QUOTATION</span>
                <h2>Quotation Response</h2>
            </div>

            <?php foreach ($flashMessages as $flash): ?>
                <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
                    <?= htmlspecialchars($flash['message']) ?>
                </div>
            <?php endforeach; ?>

            <?php if ($state['state'] === 'invalid'): ?>

                <div class="empty-products">
                    <div class="empty-icon">🔗</div>
                    <h3>Invalid response link</h3>
                    <p>This quotation response link is invalid. Please contact us if you need assistance.</p>
                    <a href="contact.php" class="btn btn-primary">Contact Us</a>
                </div>

            <?php elseif ($state['state'] === 'expired'): ?>

                <div class="empty-products">
                    <div class="empty-icon">⏱</div>
                    <h3>Link expired or unavailable</h3>
                    <p>
                        This quotation response link has expired or is no longer available.
                        Please contact us and we will send you a new quotation.
                    </p>
                    <a href="contact.php" class="btn btn-primary">Contact Us</a>
                </div>

            <?php elseif ($state['state'] === 'answered'): ?>

                <div class="checkout-summary">
                    <h3>Response recorded</h3>
                    <p class="checkout-shipping-note">
                        Thank you. Your response to quotation
                        <strong><?= htmlspecialchars($state['request']['request_number']) ?></strong>
                        has been recorded:
                        <strong><?= htmlspecialchars(ucfirst($state['response'])) ?></strong>.
                    </p>
                    <p class="checkout-shipping-note">
                        We will be in touch to arrange payment and delivery.
                    </p>
                </div>

            <?php else: /* pending */ ?>

                <?php $req = $state['request']; $quote = $state['quote']; ?>

                <div class="checkout-summary">
                    <h3>Your Quotation</h3>

                    <div class="cart-table">
                        <div class="cart-row">
                            <div class="cart-col cart-col-product">Request</div>
                            <div class="cart-col cart-col-subtotal">
                                <strong><?= htmlspecialchars($req['request_number']) ?></strong>
                            </div>
                        </div>
                        <div class="cart-row">
                            <div class="cart-col cart-col-product">Jersey</div>
                            <div class="cart-col cart-col-subtotal">
                                <?= htmlspecialchars(CustomRequest::JERSEY_TYPES[$req['jersey_type']] ?? $req['jersey_type']) ?>
                                — <?= htmlspecialchars($req['team_name']) ?><br>
                                <small>
                                    <?= htmlspecialchars($req['size']) ?>
                                    × <?= (int) $req['quantity'] ?>
                                    <?= $req['player_name'] ? '· ' . htmlspecialchars($req['player_name']) : '' ?>
                                    <?= $req['jersey_number'] !== null && $req['jersey_number'] !== ''
                                        ? ' #' . htmlspecialchars($req['jersey_number']) : '' ?>
                                </small>
                            </div>
                        </div>
                        <div class="cart-row">
                            <div class="cart-col cart-col-product">Quoted Price</div>
                            <div class="cart-col cart-col-subtotal">
                                <strong>GHS <?= number_format((float) $quote['quoted_price'], 2) ?></strong>
                            </div>
                        </div>
                        <?php if (!empty($quote['description'])): ?>
                            <div class="cart-row">
                                <div class="cart-col cart-col-product">Notes</div>
                                <div class="cart-col cart-col-subtotal">
                                    <?= nl2br(htmlspecialchars($quote['description'])) ?>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="checkout-summary">
                    <h3>Your Response</h3>
                    <p class="checkout-shipping-note">
                        Accepting the quotation does not place an order or take payment —
                        we will contact you to arrange payment and delivery.
                    </p>
                    <form method="post" action="quote-response.php" class="checkout-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">

                        <div class="checkout-actions">
                            <button type="submit" name="response" value="accepted" class="btn btn-primary">
                                Accept Quotation
                            </button>
                            <button type="submit" name="response" value="rejected" class="btn btn-light">
                                Decline
                            </button>
                        </div>
                    </form>
                </div>

            <?php endif; ?>

        </section>
    </main>

    <?php require __DIR__ . '/layouts/footer.php'; ?>

</body>

</html>
