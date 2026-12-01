<?php

// Paystack customer return/callback endpoint. The customer lands here
// after hosted checkout (success or abandonment).
//
// The reference query parameter is ONLY used to locate the attempt —
// it is never proof of payment. settleByReference() performs a fresh
// server-to-server verification before anything is marked paid, so
// this endpoint is safe to refresh or revisit.

require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers.php';
require_once __DIR__ . '/../../app/models/PaystackSettlement.php';
require_once __DIR__ . '/../../app/services/Paystack.php';

no_store_headers();

$reference = trim((string) ($_GET['reference'] ?? ''));

if ($reference === ''
    || mb_strlen($reference) > 150
    || preg_match('/[\x00-\x1F\x7F]/', $reference)) {
    flash_message('error', 'This payment link is invalid.');
    header('Location: ../index.php');
    exit;
}

$database = new Database();
$connection = $database->connect();

try {
    $settlement = new PaystackSettlement($connection, new Paystack());
} catch (Throwable $e) {
    flash_message(
        'error',
        'Payment confirmation is temporarily unavailable. '
        . 'If you completed payment, it will be reconciled shortly.'
    );
    header('Location: ../index.php');
    exit;
}

$attempt = $settlement->getAttemptByReference($reference);
$orderId = $attempt !== null ? (int) $attempt['order_id'] : null;

$result = $settlement->settleByReference($reference);

if ($result['success']) {
    flash_message(
        'success',
        'Your payment was successful. Thank you for your order!'
    );
} else {
    // Generic customer-facing message — internal reasons (amount
    // mismatch, closed attempt, API outage) are never disclosed.
    flash_message(
        'error',
        'We could not confirm your payment yet. If you were charged, '
        . 'your payment will be reconciled automatically — please '
        . 'check back shortly or contact us.'
    );
}

if ($orderId !== null) {
    header('Location: ../pay.php?id=' . $orderId);
} else {
    header('Location: ../index.php');
}
exit;
