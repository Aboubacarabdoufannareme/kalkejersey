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

// Status changes are POST-only and CSRF-protected.
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify()) {
    flash_message('error', 'Invalid request. Please try again.');
    header('Location: orders.php');
    exit;
}

// Validate the order id before doing anything else.
$orderId = filter_var($_POST['order_id'] ?? '', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);

if ($orderId === false) {
    flash_message('error', 'Invalid order.');
    header('Location: orders.php');
    exit;
}

$redirect = 'order.php?id=' . $orderId;

$newStatus = trim((string) ($_POST['new_status'] ?? ''));

if (!AdminOrder::isValidStatus($newStatus)) {
    flash_message('error', 'Invalid order status.');
    header("Location: {$redirect}");
    exit;
}

$note = trim((string) ($_POST['note'] ?? ''));
$cancelReason = trim((string) ($_POST['cancel_reason'] ?? ''));

if (mb_strlen($note) > 500 || mb_strlen($cancelReason) > 500) {
    flash_message('error', 'Notes are too long (max 500 characters).');
    header("Location: {$redirect}");
    exit;
}

// Cancellation requires an explicit reason; it is stored in the
// audit history so every cancellation is explained.
if ($newStatus === 'cancelled' && $cancelReason === '') {
    flash_message('error', 'A cancellation reason is required.');
    header("Location: {$redirect}");
    exit;
}

$notes = $newStatus === 'cancelled'
    ? $cancelReason . ($note !== '' ? ' — ' . $note : '')
    : ($note !== '' ? $note : null);

// The acting administrator comes from the authenticated session —
// never from submitted form data.
$adminId = (int) $auth->user()['id'];

$result = $orderModel->updateStatus($orderId, $newStatus, $adminId, $notes);

flash_message(
    $result['success'] ? 'success' : 'error',
    $result['message']
);

header("Location: {$redirect}");
exit;
