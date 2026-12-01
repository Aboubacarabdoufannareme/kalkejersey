<?php

require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/helpers.php';
require_once __DIR__ . '/../app/models/CustomerAuth.php';
require_once __DIR__ . '/../app/models/PaystackSettlement.php';
require_once __DIR__ . '/../app/services/Paystack.php';

no_store_headers();

$database = new Database();
$connection = $database->connect();

$customerAuth = new CustomerAuth($connection);
$customerId = $customerAuth->check()
    ? (int) $customerAuth->user()['id']
    : null;

$settlement = null;
try {
    $settlement = new PaystackSettlement($connection, new Paystack());
} catch (Throwable $e) {
    $settlement = null; // Paystack not configured — page still renders status
}

// ---------- order lookup + authorization ----------
// An order may be viewed/paid only by:
//   1. the session that just placed it (guest checkout), or
//   2. the authenticated customer who owns it.
// A guessed order id alone never grants access.

$orderId = filter_var($_GET['id'] ?? $_POST['id'] ?? '', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);
$order = null;
$authorized = false;
$context = null;
$payments = [];
$attempts = [];

if ($orderId !== false) {
    $stmt = $connection->prepare("
        SELECT
            id, order_number, user_id, customer_name, customer_email,
            currency, total_amount, order_status, payment_status
        FROM kj_orders
        WHERE id = :id
        LIMIT 1
    ");
    $stmt->execute(['id' => $orderId]);
    $order = $stmt->fetch() ?: null;

    if ($order) {
        $sessionOrderId = isset($_SESSION['confirmed_order_id'])
            ? (int) $_SESSION['confirmed_order_id']
            : null;

        $authorized = ($sessionOrderId === (int) $order['id'])
            || ($customerId !== null
                && (int) $order['user_id'] === $customerId);

        if ($authorized && $settlement !== null) {
            $context = $settlement->getPayableContext((int) $order['id']);

            $payStmt = $connection->prepare("
                SELECT id, payment_method, payment_status, amount,
                       currency, transaction_reference, payment_provider,
                       paid_at
                FROM kj_payments
                WHERE order_id = :oid
                ORDER BY id ASC
            ");
            $payStmt->execute(['oid' => (int) $order['id']]);
            $payments = $payStmt->fetchAll();

            $attStmt = $connection->prepare("
                SELECT a.id, a.reference, a.status, a.settled_at,
                       a.created_at, p.payment_method
                FROM kj_paystack_attempts a
                JOIN kj_payments p ON p.id = a.payment_id
                WHERE p.order_id = :oid
                ORDER BY a.id DESC
            ");
            $attStmt->execute(['oid' => (int) $order['id']]);
            $attempts = $attStmt->fetchAll();
        }
    }
}

// ---------- POST: start / retry payment ----------

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $authorized && $context !== null) {
    if (!csrf_verify() || $settlement === null) {
        flash_message('error', 'Your session expired. Please try again.');
        header('Location: pay.php?id=' . (int) $orderId);
        exit;
    }

    $start = $settlement->startAttempt((int) $order['id']);

    if ($start['success']) {
        header('Location: ' . $start['authorization_url']);
        exit;
    }

    flash_message('error', $start['message']);
    header('Location: pay.php?id=' . (int) $orderId);
    exit;
}

$flashMessages = get_flash_messages();

$pageTitle = 'Payment | KalkeJersey';
$activeNav = 'cart';
?>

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

    <!-- HEADER -->
    <header class="site-header">
        <div class="header-container">

            <a href="index.php" class="logo">
                KALKE<span>JERSEY</span>
            </a>

            <nav class="main-nav">
                <a href="index.php"<?= $activeNav === 'home' ? ' aria-current="page"' : '' ?>>Home</a>
                <a href="index.php#categories">Categories</a>
                <a href="shop.php" class="nav-shop"<?= $activeNav === 'shop' ? ' aria-current="page"' : '' ?>>Shop</a>
                <a href="custom-jersey.php"<?= $activeNav === 'custom' ? ' aria-current="page"' : '' ?>>Custom Jerseys</a>
                <a href="about.php"<?= $activeNav === 'about' ? ' aria-current="page"' : '' ?>>About Us</a>
                <a href="contact.php"<?= $activeNav === 'contact' ? ' aria-current="page"' : '' ?>>Contact</a>
            </nav>

            <div class="header-actions">
                <a href="<?= !empty($_SESSION['customer_id'])
                    ? (file_exists(__DIR__ . '/account/index.php') ? 'account/index.php' : 'account/login.php')
                    : 'account/login.php' ?>" class="account-link">
                    <?= !empty($_SESSION['customer_id']) ? 'My Account' : 'Account' ?>
                </a>
                <a href="cart.php" class="cart-link"<?= $activeNav === 'cart' ? ' aria-current="page"' : '' ?>>Cart</a>
            </div>

        </div>
    </header>

    <!-- PAYMENT CONTENT -->
    <main id="main-content">

        <section class="checkout-section section-container">

            <div class="section-heading">
                <span class="section-label">PAYSTACK PAYMENT</span>
                <h2>Complete Your Payment</h2>
            </div>

            <?php foreach ($flashMessages as $flash): ?>
                <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
                    <?= htmlspecialchars($flash['message']) ?>
                </div>
            <?php endforeach; ?>

            <?php if (!$order): ?>
                <div class="empty-products">
                    <h3>Order not found</h3>
                    <p>If you believe this is a mistake, please contact us.</p>
                    <a href="index.php" class="btn btn-primary">Continue Shopping</a>
                </div>
            <?php elseif (!$authorized): ?>
                <div class="empty-products">
                    <h3>Order details are private</h3>
                    <p>Please sign in to your account to view this order,
                       or use the link from your order confirmation.</p>
                    <a href="account/login.php" class="btn btn-primary">Sign In</a>
                </div>
            <?php else: ?>

                <div class="order-confirmation">

                    <p class="order-confirmation-number">
                        Order Number: <strong><?= htmlspecialchars($order['order_number']) ?></strong>
                    </p>

                    <p>
                        Amount due:
                        <strong>
                            <?= htmlspecialchars($order['currency']) ?>
                            <?= number_format((float) $order['total_amount'], 2) ?>
                        </strong>
                    </p>

                    <p>
                        Payment status:
                        <strong><?= htmlspecialchars(ucfirst(str_replace('_', ' ', $order['payment_status']))) ?></strong>
                        &nbsp;·&nbsp;
                        Order status:
                        <strong><?= htmlspecialchars(ucfirst($order['order_status'])) ?></strong>
                    </p>

                    <?php if ($order['payment_status'] === 'paid'): ?>
                        <div class="flash-message flash-success" role="status">
                            This order has been paid. Thank you!
                        </div>
                    <?php elseif ($context !== null): ?>
                        <p>
                            You can pay securely with Paystack using a
                            supported card or mobile money. You will be
                            redirected to Paystack to complete the payment.
                        </p>

                        <form method="post" action="pay.php">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= (int) $order['id'] ?>">
                            <button type="submit" class="btn btn-primary">
                                Pay with Paystack
                            </button>
                        </form>
                    <?php else: ?>
                        <div class="flash-message flash-error" role="alert">
                            This order is not eligible for online payment.
                            Please contact us if you need assistance.
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($attempts)): ?>
                        <h3>Payment Attempts</h3>
                        <div class="cart-table">
                            <div class="cart-row cart-header">
                                <div class="cart-col cart-col-date">Date</div>
                                <div class="cart-col cart-col-version">Reference</div>
                                <div class="cart-col cart-col-size">Status</div>
                            </div>
                            <?php foreach ($attempts as $attempt): ?>
                                <div class="cart-row">
                                    <div class="cart-col cart-col-date">
                                        <?= htmlspecialchars($attempt['created_at']) ?>
                                    </div>
                                    <div class="cart-col cart-col-version">
                                        <?= htmlspecialchars($attempt['reference']) ?>
                                    </div>
                                    <div class="cart-col cart-col-size">
                                        <?= htmlspecialchars(ucfirst($attempt['status'])) ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <p class="checkout-shipping-note">
                        <a href="order.php">Back to order confirmation</a>
                        &nbsp;·&nbsp;
                        <a href="index.php">Continue shopping</a>
                    </p>

                </div>

            <?php endif; ?>

        </section>

    </main>

    <!-- FOOTER -->
    <?php require __DIR__ . '/../app/views/layouts/footer.php'; ?>

</body>
</html>
