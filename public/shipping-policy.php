<?php

require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/helpers.php';
require_once __DIR__ . '/../app/models/Cart.php';

$database = new Database();
$connection = $database->connect();

// Cart count for the header (does not create a cart for visitors).
$cartModel = new Cart($connection);
$cartId = $cartModel->findCartId(session_id());
$cartCount = $cartId !== null ? $cartModel->getCartCount($cartId) : 0;

$flashMessages = get_flash_messages();

$pageTitle = 'Shipping & Delivery Policy | KalkeJersey';
$activeNav = 'about';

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
                    ? 'account/index.php'
                    : 'account/login.php' ?>" class="account-link">
                    <?= !empty($_SESSION['customer_id']) ? 'My Account' : 'Account' ?>
                </a>
                <a href="cart.php" class="cart-link">Cart (<?= $cartCount ?>)</a>
            </div>

        </div>
    </header>

    <!-- POLICY CONTENT -->
    <main id="main-content">
        <?php require __DIR__ . '/../app/views/shipping-policy/index.php'; ?>
    </main>

    <!-- FOOTER -->
    <?php require __DIR__ . '/../app/views/layouts/footer.php'; ?>

</body>

</html>
