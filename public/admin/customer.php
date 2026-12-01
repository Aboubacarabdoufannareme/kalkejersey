<?php

require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers.php';
require_once __DIR__ . '/../../app/models/AdminAuth.php';
require_once __DIR__ . '/../../app/models/AdminAudit.php';
require_once __DIR__ . '/../../app/models/AdminCustomer.php';

no_store_headers();

$database = new Database();
$connection = $database->connect();

$auth = new AdminAuth($connection);
$auth->requireAdmin();
$admin = $auth->user();
$adminId = (int) $admin['id'];

$customerModel = new AdminCustomer($connection);
$customerId = (int) ($_GET['id'] ?? $_POST['customer_id'] ?? 0);
$customer = $customerId > 0 ? $customerModel->getCustomer($customerId) : null;

// ---------- POST: activate / deactivate ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_active'])) {
    if (!csrf_verify() || $customer === null) {
        flash_message('error', 'Invalid request.');
        header('Location: customers.php');
        exit;
    }
    $activate = (string) ($_POST['toggle_active'] ?? '') === 'activate';
    if ((int) $customer['is_active'] === ($activate ? 1 : 0)) {
        flash_message('error', 'Account is already in that state.');
    } elseif ($customerModel->setActive($customerId, $activate, $adminId)) {
        flash_message('success', $activate
            ? 'Customer account activated.'
            : 'Customer account deactivated. They can no longer log in; order history is preserved.');
    } else {
        flash_message('error', 'Could not update the account.');
    }
    header('Location: customer.php?id=' . $customerId);
    exit;
}

if ($customer === null) {
    flash_message('error', 'Customer not found.');
    header('Location: customers.php');
    exit;
}

$orderPage = max(1, (int) ($_GET['orders_page'] ?? 1));
$ordersPerPage = 15;
$totalOrders = $customerModel->countCustomerOrders($customerId);
$orderPages = max(1, (int) ceil($totalOrders / $ordersPerPage));
$orderPage = min($orderPage, $orderPages);
$orders = $customerModel->getCustomerOrders($customerId, $orderPage, $ordersPerPage);

$flashMessages = get_flash_messages();

$pageTitle = $customer['full_name'] . ' | Customers | KalkeJersey Admin';
$activeNav = 'customers';

require __DIR__ . '/../../app/views/admin/partials/header.php';
require __DIR__ . '/../../app/views/admin/customer.php';
require __DIR__ . '/../../app/views/admin/partials/footer.php';
