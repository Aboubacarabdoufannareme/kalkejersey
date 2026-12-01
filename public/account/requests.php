<?php

require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers.php';
require_once __DIR__ . '/../../app/models/CustomerAuth.php';
require_once __DIR__ . '/../../app/models/CustomRequest.php';
require_once __DIR__ . '/../../app/models/Notification.php';

no_store_headers();

$database = new Database();
$connection = $database->connect();

$auth = new CustomerAuth($connection);
$auth->requireCustomer();

$customer = $auth->user();
$customerId = (int) $customer['id'];

$requestModel = new CustomRequest($connection);
$notificationModel = new Notification($connection);

// ---------- POST: respond to a quotation ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['respond_quote'])) {
    if (!csrf_verify()) {
        flash_message('error', 'Your session expired. Please try again.');
        header('Location: requests.php');
        exit;
    }
    $requestId = (int) ($_POST['request_id'] ?? 0);
    $response = (string) ($_POST['response'] ?? '');

    [$ok, $msg] = $requestModel->respondToQuote($requestId, $response, $customerId);
    if ($ok) {
        // Notify admins of the customer's decision. A notification
        // failure must not make the recorded response look failed.
        $req = $requestModel->getRequest($requestId);
        if ($req !== null) {
            try {
                $notificationModel->notifyAdmins(
                    'Quotation ' . $response . ': ' . $req['request_number'],
                    $req['customer_name'] . ' ' . $response
                        . ' the quotation for request ' . $req['request_number'] . '.',
                    null
                );
            } catch (Throwable $e) {
                error_log('Quote-response admin notification failed: ' . $e->getMessage());
            }
        }
        flash_message('success', $msg);
    } else {
        flash_message('error', $msg);
    }
    header('Location: requests.php');
    exit;
}

$requests = $requestModel->getCustomerRequests($customerId);
$pendingQuotes = $requestModel->getPendingQuotesForCustomer($customerId);
$flashMessages = get_flash_messages();

$pageTitle = 'My Custom Requests | KalkeJersey';
$activeNav = 'account-requests';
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
                <a href="addresses.php"<?= $activeNav === 'account-addresses' ? ' aria-current="page"' : '' ?>>Addresses</a>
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
        <?php require __DIR__ . '/../../app/views/account/requests.php'; ?>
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
