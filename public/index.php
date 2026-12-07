<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/helpers.php';

// Establish database connection
$database = new Database();
$connection = $database->connect();

require_once __DIR__ . '/../app/models/Category.php';
require_once __DIR__ . '/../app/models/Cart.php';

$categoryModel = new Category($connection);
$categories = $categoryModel->getActiveCategories();
require_once __DIR__ . '/../app/models/Product.php';

$productModel = new Product($connection);

// Homepage shows only the latest few products; the full catalog
// lives on shop.php.
$products = array_slice($productModel->getActiveProducts(), 0, 8);
$productDetails = null;
$productVariants = [];

if (isset($_GET['product'])) {
    $slug = trim($_GET['product']);

    $productDetails = $productModel->getProductBySlug($slug);

    if ($productDetails) {
        $productVariants = $productModel->getProductVariants(
            (int) $productDetails['id']
        );
    }
}

// Cart count for the header (does not create a cart for visitors).
$cartModel = new Cart($connection);
$cartId = $cartModel->findCartId(session_id());
$cartCount = $cartId !== null ? $cartModel->getCartCount($cartId) : 0;

$flashMessages = get_flash_messages();

// Product detail views (index.php?product=slug) belong to the Shop
// section; the plain homepage belongs to Home.
$activeNav = $productDetails !== null ? 'shop' : 'home';

$pageTitle = "KalkeJersey | Your Football, Your Passion";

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
                <a href="#categories">Categories</a>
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
                <a href="cart.php" class="cart-link">Cart (<?= $cartCount ?>)</a>
            </div>

        </div>
    </header>

    <!-- HOMEPAGE CONTENT -->
    <main id="main-content">
        <?php foreach ($flashMessages as $flash): ?>
            <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?> section-container" style="padding-bottom: 0;" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
                <?= htmlspecialchars($flash['message']) ?>
            </div>
        <?php endforeach; ?>

        <?php if (isset($_GET['product'])): ?>

            <?php if ($productDetails): ?>
                <?php require __DIR__ . '/../app/views/products/show.php'; ?>
            <?php else: ?>
                <div class="section-container">
                    <h2>Product not found</h2>
                    <p>Sorry, this jersey is unavailable.</p>
                    <a href="index.php">Return to shop</a>
                </div>
            <?php endif; ?>

        <?php else: ?>

            <?php require __DIR__ . '/../app/views/home/index.php'; ?>

        <?php endif; ?>
    </main>

    <!-- FOOTER -->
    <?php require __DIR__ . '/../app/views/layouts/footer.php'; ?>

</body>

</html>
