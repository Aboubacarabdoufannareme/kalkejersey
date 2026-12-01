<?php

require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers.php';
require_once __DIR__ . '/../../app/models/CustomerAuth.php';
require_once __DIR__ . '/../../app/models/CustomerAddress.php';

no_store_headers();

$database = new Database();
$connection = $database->connect();

$auth = new CustomerAuth($connection);
$auth->requireCustomer();

$customer = $auth->user();
$customerId = (int) $customer['id'];

$addressModel = new CustomerAddress($connection);

$errors = [];
$editAddress = null;
$addressOld = [
    'full_name' => '',
    'phone' => '',
    'country' => '',
    'region' => '',
    'city' => '',
    'address_line' => '',
    'delivery_notes' => '',
];
$formAction = 'add';

// Optional ?edit=ID loads an owned address into the form.
$editId = filter_var($_GET['edit'] ?? '', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);
if ($editId !== false) {
    $editAddress = $addressModel->getAddress($customerId, $editId);
    if ($editAddress) {
        foreach ($addressOld as $field => $_) {
            $addressOld[$field] = (string) ($editAddress[$field] ?? '');
        }
        $formAction = 'edit';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        flash_message('error', 'Your session expired. Please try again.');
        header('Location: addresses.php');
        exit;
    }

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save') {
        [$data, $errors] = CustomerAddress::validate($_POST);
        $asDefault = isset($_POST['is_default']);

        // Hidden id: only honoured for edits; validated as int.
        $addressId = filter_var($_POST['address_id'] ?? '', FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        $isEdit = $addressId !== false;

        if (empty($errors)) {
            $result = $isEdit
                ? $addressModel->updateAddress($customerId, $addressId, $data, $asDefault)
                : $addressModel->createAddress($customerId, $data, $asDefault);

            if ($result['success']) {
                flash_message('success', $result['message']);
                header('Location: addresses.php');
                exit;
            }

            flash_message('error', $result['message']);
        }

        // Re-render with submitted values preserved.
        $addressOld = $data;
        $formAction = $isEdit ? 'edit' : 'add';
        $editAddress = $isEdit
            ? ['id' => $addressId, 'is_default' => $asDefault ? 1 : 0]
            : null;
    } elseif ($action === 'delete') {
        $addressId = filter_var($_POST['address_id'] ?? '', FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);

        if ($addressId === false) {
            flash_message('error', 'Invalid address.');
        } else {
            $result = $addressModel->deleteAddress($customerId, $addressId);
            flash_message($result['success'] ? 'success' : 'error', $result['message']);
        }

        header('Location: addresses.php');
        exit;
    } elseif ($action === 'set_default') {
        $addressId = filter_var($_POST['address_id'] ?? '', FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);

        if ($addressId === false) {
            flash_message('error', 'Invalid address.');
        } else {
            $result = $addressModel->setDefaultAddress($customerId, $addressId);
            flash_message($result['success'] ? 'success' : 'error', $result['message']);
        }

        header('Location: addresses.php');
        exit;
    } else {
        flash_message('error', 'Invalid request. Please try again.');
        header('Location: addresses.php');
        exit;
    }
}

$addresses = $addressModel->getAddresses($customerId);
$flashMessages = get_flash_messages();

$pageTitle = 'My Addresses | KalkeJersey';
$activeNav = 'account-addresses';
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
        <?php require __DIR__ . '/../../app/views/account/addresses.php'; ?>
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
