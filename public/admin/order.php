<?php

require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers.php';
require_once __DIR__ . '/../../app/models/AdminAuth.php';
require_once __DIR__ . '/../../app/models/AdminOrder.php';
require_once __DIR__ . '/../../app/models/AdminRefund.php';

no_store_headers();

$database = new Database();
$connection = $database->connect();

$auth = new AdminAuth($connection);
$auth->requireAdmin();

$orderModel = new AdminOrder($connection);

// Validate the order id before touching the database.
$orderId = filter_var($_GET['id'] ?? '', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);

$order = $orderId !== false
    ? $orderModel->getOrder($orderId)
    : null;

$notFound = ($orderId === false || $order === null);

$allowedTransitions = [];
$paystackAttempts = [];

if (!$notFound) {
    $allowedTransitions = AdminOrder::allowedTransitions(
        (string) $order['order_status']
    );

    $orderItems = $orderModel->getOrderItems($orderId);
    $payments = $orderModel->getOrderPayments($orderId);
    $history = $orderModel->getOrderHistory($orderId);

    $refundModel = new AdminRefund($connection);
    $refunds = $refundModel->getRefundsForOrder($orderId);

    // Paystack attempt history for this order (empty for orders
    // without Paystack payments).
    $attemptsStmt = $connection->prepare("
        SELECT
            a.id,
            a.payment_id,
            a.reference,
            a.status,
            a.amount_pesewas,
            a.provider_reference,
            a.settled_at,
            a.created_at,
            a.error_message
        FROM kj_paystack_attempts a
        JOIN kj_payments p ON p.id = a.payment_id
        WHERE p.order_id = :order_id
        ORDER BY a.id DESC
    ");
    $attemptsStmt->execute(['order_id' => $orderId]);
    $paystackAttempts = $attemptsStmt->fetchAll();
    $refundableByPayment = [];
    foreach ($payments as $p) {
        if ($p['payment_status'] === 'successful') {
            $refundableByPayment[(int) $p['id']] =
                $refundModel->refundableRemaining((int) $p['id']);
        }
    }
}

$flashMessages = get_flash_messages();

$pageTitle = $notFound
    ? 'Order Not Found | KalkeJersey Admin'
    : 'Order ' . $order['order_number'] . ' | KalkeJersey Admin';

$activeNav = 'orders';

require __DIR__ . '/../../app/views/admin/partials/header.php';
require __DIR__ . '/../../app/views/admin/order.php';
require __DIR__ . '/../../app/views/admin/partials/footer.php';
