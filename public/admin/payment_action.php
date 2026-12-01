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

// Payment actions are POST-only and CSRF-protected.
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify()) {
    flash_message('error', 'Invalid request. Please try again.');
    header('Location: orders.php');
    exit;
}

$orderId = filter_var($_POST['order_id'] ?? '', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);

$paymentId = filter_var($_POST['payment_id'] ?? '', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);

if ($orderId === false || $paymentId === false) {
    flash_message('error', 'Invalid payment request.');
    header('Location: orders.php');
    exit;
}

$redirect = 'order.php?id=' . $orderId;
$action = (string) ($_POST['action'] ?? '');
$adminId = (int) $auth->user()['id'];

if ($action === 'verify') {
    // The acknowledgement is mandatory: the admin must confirm they
    // manually checked the evidence (MoMo/bank) or received the cash
    // (COD). Missing or invalid values are rejected server-side.
    $acknowledgement = (string) ($_POST['confirm_evidence'] ?? '');

    if (!in_array($acknowledgement, ['1', 'on', 'yes'], true)) {
        flash_message(
            'error',
            'Please confirm that you have verified the payment evidence.'
        );
        header("Location: {$redirect}");
        exit;
    }

    $reference = trim((string) ($_POST['transaction_reference'] ?? ''));
    $provider = trim((string) ($_POST['payment_provider'] ?? ''));

    if (mb_strlen($reference) > 150 || mb_strlen($provider) > 100) {
        flash_message('error', 'Reference or provider is too long.');
        header("Location: {$redirect}");
        exit;
    }

    // The admin's POST is the manual-verification confirmation:
    // for MoMo/bank transfer they checked the evidence; for cash on
    // delivery they confirm the cash was actually collected.
    $result = $orderModel->verifyPayment(
        $orderId,
        $paymentId,
        $reference !== '' ? $reference : null,
        $provider !== '' ? $provider : null,
        $adminId
    );
} elseif ($action === 'fail') {
    $reason = trim((string) ($_POST['reason'] ?? ''));

    if (mb_strlen($reason) > 500) {
        flash_message('error', 'Reason is too long (max 500 characters).');
        header("Location: {$redirect}");
        exit;
    }

    $result = $orderModel->failPayment(
        $orderId,
        $paymentId,
        $reason,
        $adminId
    );
} else {
    flash_message('error', 'Invalid payment action.');
    header("Location: {$redirect}");
    exit;
}

flash_message(
    $result['success'] ? 'success' : 'error',
    $result['message']
);

header("Location: {$redirect}");
exit;
