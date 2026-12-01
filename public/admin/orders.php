<?php

require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers.php';
require_once __DIR__ . '/../../app/models/AdminAuth.php';
require_once __DIR__ . '/../../app/models/AdminOrder.php';

no_store_headers();

$database = new Database();
$connection = $database->connect();

$auth = new AdminAuth($connection);
$auth->requireAdmin();

$orderModel = new AdminOrder($connection);

$filters = AdminOrder::sanitizeFilters($_GET);

$perPage = AdminOrder::clampPerPage((int) ($_GET['per_page'] ?? 20));
$totalOrders = $orderModel->countOrders($filters);
$totalPages = max(1, (int) ceil($totalOrders / $perPage));

$page = (int) ($_GET['page'] ?? 1);
if ($page < 1) {
    $page = 1;
}
if ($page > $totalPages) {
    $page = $totalPages;
}

$orders = $orderModel->listOrders($filters, $page, $perPage);

$flashMessages = get_flash_messages();

$orderStatusOptions = [
    '' => 'All Order Statuses',
    'pending' => 'Pending',
    'confirmed' => 'Confirmed',
    'processing' => 'Processing',
    'shipped' => 'Shipped',
    'delivered' => 'Delivered',
    'cancelled' => 'Cancelled',
];

$paymentStatusOptions = [
    '' => 'All Payment Statuses',
    'unpaid' => 'Unpaid',
    'pending' => 'Pending',
    'paid' => 'Paid',
    'failed' => 'Failed',
    'refunded' => 'Refunded',
];

$pageTitle = 'Orders | KalkeJersey Admin';
$activeNav = 'orders';
// Sidebar deep-links: ?payment_status=refunded -> Refunds, other payment
// filters -> Payments, plain list -> Orders.
$navPaymentStatus = (string) ($_GET['payment_status'] ?? '');
if ($navPaymentStatus === 'refunded') {
    $activeNav = 'refunds';
} elseif ($navPaymentStatus !== '') {
    $activeNav = 'payments';
}

require __DIR__ . '/../../app/views/admin/partials/header.php';
require __DIR__ . '/../../app/views/admin/orders.php';
require __DIR__ . '/../../app/views/admin/partials/footer.php';
