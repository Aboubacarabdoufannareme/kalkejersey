<?php

require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers.php';
require_once __DIR__ . '/../../app/models/CustomerAuth.php';
require_once __DIR__ . '/../../app/models/CustomerOrder.php';
require_once __DIR__ . '/../../app/models/PaystackSettlement.php';
require_once __DIR__ . '/../../app/services/Paystack.php';

no_store_headers();

$database = new Database();
$connection = $database->connect();

$auth = new CustomerAuth($connection);
$auth->requireCustomer();

$customer = $auth->user();
$customerId = (int) $customer['id'];

$orderModel = new CustomerOrder($connection);

// Validate the order id before touching the database.
$orderId = filter_var($_GET['id'] ?? '', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);

$order = $orderId !== false
    ? $orderModel->getOrder($customerId, $orderId)
    : null;

$notFound = ($orderId === false || $order === null);

$orderItems = [];
$history = [];
$payments = [];
$payable = false;

if (!$notFound) {
    $orderItems = $orderModel->getOrderItems($orderId);
    $history = $orderModel->getOrderHistory($orderId);

    $payStmt = $connection->prepare("
        SELECT payment_method, payment_provider, payment_status,
               amount, currency
        FROM kj_payments
        WHERE order_id = :order_id
        ORDER BY id ASC
    ");
    $payStmt->execute(['order_id' => $orderId]);
    $payments = $payStmt->fetchAll();

    // Payability is display-only here — pay.php re-checks eligibility
    // and ownership before starting a payment.
    try {
        $settlement = new PaystackSettlement($connection, new Paystack());
        $payable = $settlement->getPayableContext($orderId) !== null;
    } catch (Throwable $e) {
        $payable = false;
    }
}

$flashMessages = get_flash_messages();

$pageTitle = $notFound
    ? 'Order Not Found | KalkeJersey'
    : 'Order ' . $order['order_number'] . ' | KalkeJersey';

$activeNav = 'account-orders';
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title><?= htmlspecialchars($pageTitle) ?></title>

    <link rel="stylesheet" href="../assets/css/style.css">
</head>

<body>

    <a class="skip-link" href="#main-content">Skip to main content</a>

    <header class="site-header">
        <div class="header-container">

            <a href="../index.php" class="logo">
                KALKE<span>JERSEY</span>
            </a>

            <nav class="main-nav">
                <a href="index.php"<?= $activeNav === 'account-dashboard' ? ' aria-current="page"' : '' ?>>Dashboard</a>
                <a href="orders.php"<?= $activeNav === 'account-orders' ? ' aria-current="page"' : '' ?>>My Orders</a>
                <a href="requests.php"<?= $activeNav === 'account-requests' ? ' aria-current="page"' : '' ?>>Requests</a>
                <a href="../index.php"<?= $activeNav === 'home' ? ' aria-current="page"' : '' ?>>Home</a>
                <a href="../shop.php" class="nav-shop"<?= $activeNav === 'shop' ? ' aria-current="page"' : '' ?>>Shop</a>
                <a href="../about.php"<?= $activeNav === 'about' ? ' aria-current="page"' : '' ?>>About Us</a>
                <a href="../cart.php"<?= $activeNav === 'cart' ? ' aria-current="page"' : '' ?>>Cart</a>
            </nav>

            <div class="header-actions">
                <span class="admin-user">
                    <?= htmlspecialchars($customer['full_name']) ?>
                </span>
                <a href="../index.php" class="account-link">View Store</a>
                <form method="post" action="logout.php" class="logout-form">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-light">Log Out</button>
                </form>
            </div>

        </div>
    </header>

    <main id="main-content">
        <?php require __DIR__ . '/../../app/views/account/order.php'; ?>
    </main>

    <footer class="site-footer">
        <div class="footer-content">
            <a href="../index.php" class="logo footer-logo">
                KALKE<span>JERSEY</span>
            </a>

            <p>Your football. Your passion. Your jersey.</p>

            <p class="copyright">
                &copy; <?= date('Y') ?> KalkeJersey. All rights reserved.
            </p>
        </div>
    </footer>

</body>

</html>
