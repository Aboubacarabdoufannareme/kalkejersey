<?php

require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers.php';
require_once __DIR__ . '/../../app/models/CustomerAuth.php';

no_store_headers();

$database = new Database();
$connection = $database->connect();

$auth = new CustomerAuth($connection);

// Already signed in: nothing to register.
if ($auth->check()) {
    header('Location: login.php');
    exit;
}

$errors = [];
$old = [
    'full_name' => '',
    'email' => '',
    'phone' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        flash_message('error', 'Your session expired. Please try again.');
        header('Location: register.php');
        exit;
    }

    foreach (array_keys($old) as $field) {
        $old[$field] = trim((string) ($_POST[$field] ?? ''));
    }

    $password = (string) ($_POST['password'] ?? '');
    $passwordConfirm = (string) ($_POST['password_confirm'] ?? '');

    $result = $auth->register(
        $old['full_name'],
        $old['email'],
        $old['phone'],
        $password,
        $passwordConfirm
    );

    if ($result['success']) {
        flash_message('success', $result['message']);
        header('Location: login.php');
        exit;
    }

    $errors = $result['errors'];
    if ($result['message'] !== '' && empty($errors)) {
        flash_message('error', $result['message']);
    }
}

$flashMessages = get_flash_messages();

$pageTitle = 'Create Account | KalkeJersey';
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
                <a href="../index.php">Home</a>
                <a href="../shop.php" class="nav-shop">Shop</a>
                <a href="../about.php">About Us</a>
                <a href="../cart.php">Cart</a>
            </nav>

            <div class="header-actions">
                <a href="login.php" class="account-link">Log In</a>
            </div>

        </div>
    </header>

    <main id="main-content">
        <?php require __DIR__ . '/../../app/views/account/register.php'; ?>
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
