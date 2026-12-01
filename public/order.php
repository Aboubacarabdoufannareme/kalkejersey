<?php

require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/helpers.php';

$database = new Database();
$connection = $database->connect();

// The confirmation page only shows details for the order this
// session just placed. A guessed order number reveals nothing.
$orderId = $_SESSION['confirmed_order_id'] ?? null;
$order = null;
$orderItems = [];
$latestPayment = null;

if ($orderId !== null) {
    $orderStatement = $connection->prepare("
        SELECT
            id,
            order_number,
            customer_name,
            customer_email,
            customer_phone,
            delivery_country,
            delivery_region,
            delivery_city,
            delivery_address,
            currency,
            subtotal,
            shipping_fee,
            customization_fee,
            total_amount,
            order_status,
            payment_status,
            created_at
        FROM kj_orders
        WHERE id = :order_id
        LIMIT 1
    ");
    $orderStatement->execute(['order_id' => (int) $orderId]);
    $order = $orderStatement->fetch() ?: null;

    if ($order) {
        $itemsStatement = $connection->prepare("
            SELECT
                product_name,
                jersey_version,
                jersey_size,
                quantity,
                unit_price,
                customization_fee,
                line_total
            FROM kj_order_items
            WHERE order_id = :order_id
            ORDER BY id ASC
        ");
        $itemsStatement->execute(['order_id' => (int) $orderId]);
        $orderItems = $itemsStatement->fetchAll();

        // Latest payment record — used only for display messaging
        // (e.g. Paystack orders get a "complete payment" prompt).
        $payStatement = $connection->prepare("
            SELECT payment_method, payment_provider, payment_status
            FROM kj_payments
            WHERE order_id = :order_id
            ORDER BY id DESC
            LIMIT 1
        ");
        $payStatement->execute(['order_id' => (int) $orderId]);
        $latestPayment = $payStatement->fetch() ?: null;
    }
}

$flashMessages = get_flash_messages();

$pageTitle = 'Order Confirmation | KalkeJersey';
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

    <!-- ORDER CONFIRMATION CONTENT -->
    <main id="main-content">
        <?php require __DIR__ . '/../app/views/order/index.php'; ?>
    </main>

    <!-- FOOTER -->
    <?php require __DIR__ . '/../app/views/layouts/footer.php'; ?>

</body>

</html>
