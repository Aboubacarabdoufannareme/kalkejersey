<?php

require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/helpers.php';
require_once __DIR__ . '/../app/models/Category.php';
require_once __DIR__ . '/../app/models/Cart.php';
require_once __DIR__ . '/../app/models/Product.php';

$database = new Database();
$connection = $database->connect();

$categoryModel = new Category($connection);
$categories = $categoryModel->getActiveCategories();

$productModel = new Product($connection);
$filters = Product::sanitizeCatalogFilters($_GET);
$perPage = Product::catalogPerPage();

$totalProducts = $productModel->countCatalog($filters);
$totalPages = max(1, (int) ceil($totalProducts / $perPage));

$page = $filters['page'];
if ($page > $totalPages) {
    $page = $totalPages;
}

$products = $productModel->getCatalog($filters, $page);

// Cart count for the header (does not create a cart for visitors).
$cartModel = new Cart($connection);
$cartId = $cartModel->findCartId(session_id());
$cartCount = $cartId !== null ? $cartModel->getCartCount($cartId) : 0;

$flashMessages = get_flash_messages();

$sortOptions = [
    'newest' => 'Newest',
    'price_asc' => 'Price: Low to High',
    'price_desc' => 'Price: High to Low',
    'name' => 'Name: A–Z',
];

$pageTitle = 'Shop Jerseys | KalkeJersey';
$activeNav = 'shop';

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
                <a href="cart.php" class="cart-link">Cart (<?= $cartCount ?>)</a>
            </div>

        </div>
    </header>

    <!-- CATALOG CONTENT -->
    <main id="main-content">
        <?php require __DIR__ . '/../app/views/shop/index.php'; ?>
    </main>

    <!-- FOOTER -->
    <?php require __DIR__ . '/../app/views/layouts/footer.php'; ?>

</body>

</html>
