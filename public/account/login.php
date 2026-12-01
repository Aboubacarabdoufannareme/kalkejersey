<?php

require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers.php';
require_once __DIR__ . '/../../app/models/CustomerAuth.php';
require_once __DIR__ . '/../../app/models/AdminAuth.php';
require_once __DIR__ . '/../../app/models/LoginThrottle.php';
require_once __DIR__ . '/../../app/models/Cart.php';

no_store_headers();

$database = new Database();
$connection = $database->connect();

$auth = new CustomerAuth($connection);
$adminAuth = new AdminAuth($connection);
$throttle = new LoginThrottle($connection);
$cart = new Cart($connection);

// Client IP comes only from REMOTE_ADDR. Forwarded headers such as
// X-Forwarded-For are ignored because no trusted proxy is configured.
$clientIp = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');

// account/index.php arrives with the dashboard stage; until then
// a successful login lands on the storefront.
$afterLogin = file_exists(__DIR__ . '/index.php') ? 'index.php' : '../index.php';

// Already signed in: customers go to their dashboard, admins to
// the admin area. This is the shared login page for both roles.
if ($auth->check()) {
    header('Location: ' . $afterLogin);
    exit;
}

if ($adminAuth->check()) {
    header('Location: ../admin/index.php');
    exit;
}

$errors = [];
$old = ['email' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        flash_message('error', 'Your session expired. Please try again.');
        header('Location: login.php');
        exit;
    }

    $old['email'] = trim((string) ($_POST['email'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    if ($old['email'] === ''
        || mb_strlen($old['email']) > 150
        || !filter_var($old['email'], FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'A valid email address is required.';
    }

    if ($password === '') {
        $errors['password'] = 'Password is required.';
    }

    if (empty($errors)) {
        if ($throttle->isBlocked($old['email'], $clientIp)) {
            // Checked before password verification so a blocked
            // context reveals nothing and cannot be used as an oracle.
            $errors['login'] = 'Too many login attempts. Please try again later.';
        } else {
            // The PHP session id changes inside attempt() on success;
            // remember the old one so the cart can follow.
            $oldSessionId = session_id();

            if ($auth->attempt($old['email'], $password)) {
                $throttle->clear($old['email'], $clientIp);
                $cart->migrateSession($oldSessionId, session_id());

                header('Location: ' . $afterLogin);
                exit;
            }

            // Customer auth failed — try the admin role before
            // recording a failure. Both paths use the same generic
            // error so the response never reveals the account's role.
            if ($adminAuth->attempt($old['email'], $password)) {
                $throttle->clear($old['email'], $clientIp);
                $cart->migrateSession($oldSessionId, session_id());

                header('Location: ../admin/index.php');
                exit;
            }

            $throttle->recordFailure($old['email'], $clientIp);

            // Generic message: never reveal which part failed.
            $errors['login'] = 'Invalid email or password.';
        }
    }
}

$flashMessages = get_flash_messages();

$pageTitle = 'Account Login | KalkeJersey';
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
                <a href="register.php" class="account-link">Register</a>
            </div>

        </div>
    </header>

    <main id="main-content">
        <?php require __DIR__ . '/../../app/views/account/login.php'; ?>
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
