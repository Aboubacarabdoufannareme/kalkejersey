<?php

require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/helpers.php';
require_once __DIR__ . '/../app/models/Cart.php';
require_once __DIR__ . '/../app/models/CustomerAuth.php';
require_once __DIR__ . '/../app/models/CustomRequest.php';

$database = new Database();
$connection = $database->connect();

$requestModel = new CustomRequest($connection);
$customerAuth = new CustomerAuth($connection);

// Signed-in customers get prefilled contact details; the values
// remain editable. The customer id is only ever taken from the
// validated session — a submitted user_id field is ignored.
$customer = $customerAuth->check() ? $customerAuth->user() : null;
$customerId = $customer !== null ? (int) $customer['id'] : null;

// Cart count for the header (does not create a cart for visitors).
$cartModel = new Cart($connection);
$cartId = $cartModel->findCartId(session_id());
$cartCount = $cartId !== null ? $cartModel->getCartCount($cartId) : 0;

$errors = [];
$requestOld = [
    'jersey_type' => '',
    'team_name' => '',
    'player_name' => '',
    'jersey_number' => '',
    'size' => '',
    'quantity' => '1',
    'full_name' => $customer['full_name'] ?? '',
    'email' => $customer['email'] ?? '',
    'phone' => $customer['phone'] ?? '',
    'instructions' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        flash_message('error', 'Your session expired. Please try again.');
        header('Location: custom-jersey.php');
        exit;
    }

    [$data, $errors] = CustomRequest::validate($_POST);

    // Preserve submitted values on validation failure.
    foreach (array_keys($requestOld) as $field) {
        if (isset($data[$field])) {
            $requestOld[$field] = (string) $data[$field];
        }
    }

    if (empty($errors)) {
        $result = $requestModel->createRequest($customerId, $data);

        if ($result['success']) {
            flash_message(
                'success',
                $result['message']
                . ' Your request reference is '
                . $result['request_number'] . '.'
            );
            header('Location: custom-jersey.php');
            exit;
        }

        flash_message('error', $result['message']);
    }
}

$flashMessages = get_flash_messages();

$pageTitle = 'Custom Jersey Request | KalkeJersey';
$activeNav = 'custom';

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

    <!-- CUSTOM JERSEY REQUEST CONTENT -->
    <main id="main-content">
        <?php require __DIR__ . '/../app/views/custom-jersey/index.php'; ?>
    </main>

    <!-- FOOTER -->
    <?php require __DIR__ . '/../app/views/layouts/footer.php'; ?>

</body>

</html>
