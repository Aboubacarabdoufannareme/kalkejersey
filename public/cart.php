<?php

require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/helpers.php';
require_once __DIR__ . '/../app/models/Cart.php';
require_once __DIR__ . '/../app/models/Product.php';

$database = new Database();
$connection = $database->connect();

$cartModel = new Cart($connection);
$productModel = new Product($connection);

$sessionId = session_id();
$action = $_GET['action'] ?? 'view';

// All cart-changing operations must use POST with a valid CSRF token.
// The method and token are validated before any cart row is created,
// so a rejected GET request cannot write to the database.
$isMutation = in_array($action, ['add', 'update', 'remove'], true);

if ($isMutation) {
    $isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
    $csrfOk = $isPost && csrf_verify();

    if (!$csrfOk) {
        flash_message('error', 'Your session expired. Please try again.');
        header('Location: cart.php');
        exit;
    }

    // Only create a cart row once the mutation is authorized.
    // A RuntimeException here means the session's cart exists but
    // is no longer active (converted/abandoned); show a friendly
    // message instead of letting it escape as an application error.
    try {
        $cartId = $cartModel->getOrCreateCart($sessionId);
    } catch (RuntimeException $error) {
        flash_message('error', 'Your cart is currently unavailable. Please start a new session or contact support.');
        header('Location: cart.php');
        exit;
    }

    if ($action === 'add') {
        $variantId = (int) ($_POST['variant_id'] ?? 0);
        $quantity = (int) ($_POST['quantity'] ?? 1);
        $productSlug = trim($_POST['product_slug'] ?? '');

        // The variant must belong to the active product identified
        // by the submitted slug. Never trust client-supplied ids.
        $product = $productSlug !== ''
            ? $productModel->getProductBySlug($productSlug)
            : null;

        if (!$product) {
            flash_message('error', 'This product is no longer available.');
            header('Location: cart.php');
            exit;
        }

        $result = $cartModel->addItem(
            $cartId,
            $variantId,
            $quantity,
            (int) $product['id']
        );

        flash_message(
            $result['success'] ? 'success' : 'error',
            $result['message']
        );

        // Return the customer to the product page they came from.
        $redirect = 'index.php';

        if ($productSlug !== '') {
            $redirect .= '?product=' . urlencode($productSlug);
        }

        header('Location: ' . $redirect);
        exit;
    }

    if ($action === 'update') {
        $cartItemId = (int) ($_POST['cart_item_id'] ?? 0);
        $rawQuantity = $_POST['quantity'] ?? null;

        // Accept only valid positive whole numbers. Anything else is
        // rejected without touching the cart — removal is handled
        // exclusively by the Remove action.
        if (!is_string($rawQuantity)
            || !preg_match('/^\d+$/', $rawQuantity)
            || (int) $rawQuantity < 1) {
            flash_message('error', 'Please enter a valid quantity of at least 1.');
            header('Location: cart.php');
            exit;
        }

        $quantity = (int) $rawQuantity;

        $result = $cartModel->updateQuantity($cartId, $cartItemId, $quantity);

        flash_message(
            $result['success'] ? 'success' : 'error',
            $result['message']
        );

        header('Location: cart.php');
        exit;
    }

    if ($action === 'remove') {
        $cartItemId = (int) ($_POST['cart_item_id'] ?? 0);

        $result = $cartModel->removeItem($cartId, $cartItemId);

        flash_message(
            $result['success'] ? 'success' : 'error',
            $result['message']
        );

        header('Location: cart.php');
        exit;
    }
}

// View the cart. Mutations always redirect and exit above,
// so this only runs for regular page views.
$cartId = $cartModel->findCartId($sessionId);
$cartItems = $cartId !== null ? $cartModel->getCartItems($cartId) : [];
$cartCount = $cartId !== null ? $cartModel->getCartCount($cartId) : 0;
$cartTotal = $cartId !== null ? $cartModel->getCartTotal($cartId) : 0.0;
$flashMessages = get_flash_messages();

$pageTitle = 'Your Cart | KalkeJersey';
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
                <a href="cart.php" class="cart-link"<?= $activeNav === 'cart' ? ' aria-current="page"' : '' ?>>Cart (<?= $cartCount ?>)</a>
            </div>

        </div>
    </header>

    <!-- CART CONTENT -->
    <main id="main-content">
        <?php require __DIR__ . '/../app/views/cart/index.php'; ?>
    </main>

    <!-- FOOTER -->
    <?php require __DIR__ . '/../app/views/layouts/footer.php'; ?>

</body>

</html>
