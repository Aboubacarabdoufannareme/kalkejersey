<?php

// POST-only endpoint: refund lifecycle actions.
// Actions: create | advance (processing/completed/failed/cancelled)
// No HTML output — redirects back to the order page.

require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers.php';
require_once __DIR__ . '/../../app/models/AdminAuth.php';
require_once __DIR__ . '/../../app/models/AdminAudit.php';
require_once __DIR__ . '/../../app/models/AdminRefund.php';
require_once __DIR__ . '/../../app/models/Notification.php';

no_store_headers();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify()) {
    header('Location: orders.php');
    exit;
}

$database = new Database();
$connection = $database->connect();

$auth = new AdminAuth($connection);
$auth->requireAdmin();
$admin = $auth->user();
$adminId = (int) $admin['id'];

$refundModel = new AdminRefund($connection);
$audit = new AdminAudit($connection);
$notifications = new Notification($connection);

$orderId = (int) ($_POST['order_id'] ?? 0);
$back = 'order.php?id=' . $orderId;

$action = (string) ($_POST['refund_action'] ?? '');

if ($action === 'create') {
    $paymentId = (int) ($_POST['payment_id'] ?? 0);
    $amount = (string) ($_POST['amount'] ?? '');
    $reason = (string) ($_POST['reason'] ?? '');

    [$ok, $msg, $refundId] = $refundModel->createRefund($paymentId, $amount, $reason, $adminId);
    if ($ok) {
        $audit->log($adminId, 'refund.created', 'refund', $refundId,
            'payment_id=' . $paymentId . ' amount=' . $amount);
        flash_message('success', $msg . ' Mark it processing, then completed once the refund is sent.');
    } else {
        flash_message('error', $msg);
    }
} elseif ($action === 'advance') {
    $refundId = (int) ($_POST['refund_id'] ?? 0);
    $advance = (string) ($_POST['advance'] ?? '');
    $providerRef = isset($_POST['provider_reference'])
        ? (string) $_POST['provider_reference'] : null;

    [$ok, $msg] = $refundModel->advanceRefund($refundId, $advance, $providerRef, $adminId);
    if ($ok) {
        $audit->log($adminId, 'refund.' . $advance, 'refund', $refundId);
        if ($advance === 'completed') {
            // Notify the customer their refund completed. A
            // notification failure must not fail the completed
            // refund or trigger a duplicate operation.
            $refund = $refundModel->getRefund($refundId);
            if ($refund !== null) {
                $order = $connection->prepare(
                    "SELECT user_id, customer_email, order_number FROM kj_orders WHERE id = :id"
                );
                $order->execute([':id' => (int) $refund['order_id']]);
                $o = $order->fetch(PDO::FETCH_ASSOC);
                if ($o !== false && $o['user_id'] !== null) {
                    try {
                        $notifications->notifyCustomer(
                            (int) $o['user_id'],
                            $o['customer_email'],
                            'Refund completed — ' . $o['order_number'],
                            'A refund of GHS ' . number_format((float) $refund['amount'], 2)
                                . ' for order ' . $o['order_number'] . ' has been completed.',
                            (int) $refund['order_id']
                        );
                    } catch (Throwable $e) {
                        error_log('Refund-completed notification failed: ' . $e->getMessage());
                    }
                }
            }
        }
        flash_message('success', $msg);
    } else {
        flash_message('error', $msg);
    }
} else {
    flash_message('error', 'Unknown refund action.');
}

header('Location: ' . $back);
exit;
