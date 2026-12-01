<?php

require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers.php';
require_once __DIR__ . '/../../app/models/CustomerAuth.php';
require_once __DIR__ . '/../../app/models/Customer.php';

no_store_headers();

$database = new Database();
$connection = $database->connect();

$auth = new CustomerAuth($connection);
$auth->requireCustomer();

$customerModel = new Customer($connection);
$customer = $auth->user();
$customerId = (int) $customer['id'];

$profile = $customerModel->getProfile($customerId);

$errors = [];
$profileOld = [
    'full_name' => $profile['full_name'] ?? '',
    'email' => $profile['email'] ?? '',
    'phone' => $profile['phone'] ?? '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        flash_message('error', 'Your session expired. Please try again.');
        header('Location: profile.php');
        exit;
    }

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'update_profile') {
        foreach (array_keys($profileOld) as $field) {
            $profileOld[$field] = trim((string) ($_POST[$field] ?? ''));
        }

        $result = $customerModel->updateProfile(
            $customerId,
            $profileOld['full_name'],
            $profileOld['email'],
            $profileOld['phone']
        );

        if ($result['success']) {
            // Keep the session identity in sync so the header and
            // dashboard reflect the new name/email immediately.
            $_SESSION['customer_name'] = trim($profileOld['full_name']);
            $_SESSION['customer_email'] = mb_strtolower(trim($profileOld['email']));

            flash_message('success', $result['message']);
            header('Location: profile.php');
            exit;
        }

        $errors = $result['errors'];
        if (empty($errors)) {
            flash_message('error', $result['message']);
        }
    } elseif ($action === 'change_password') {
        $result = $customerModel->changePassword(
            $customerId,
            (string) ($_POST['current_password'] ?? ''),
            (string) ($_POST['new_password'] ?? ''),
            (string) ($_POST['password_confirm'] ?? '')
        );

        if ($result['success']) {
            flash_message('success', $result['message']);
            header('Location: profile.php#password');
            exit;
        }

        $errors = $result['errors'];
        if (empty($errors)) {
            flash_message('error', $result['message']);
        }
    } else {
        flash_message('error', 'Invalid request. Please try again.');
        header('Location: profile.php');
        exit;
    }
}

$flashMessages = get_flash_messages();

$pageTitle = 'Edit Profile | KalkeJersey';
$activeNav = 'account-dashboard';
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
        <?php require __DIR__ . '/../../app/views/account/profile.php'; ?>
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
