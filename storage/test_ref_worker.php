<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

// Concurrency worker: verify one payment. Usage:
// php test_ref_worker.php <orderId> <paymentId> <adminId> <provider> <reference>
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/models/AdminOrder.php';

$pdo = (new Database())->connect();
$model = new AdminOrder($pdo);

$result = $model->verifyPayment(
    (int) $argv[1],
    (int) $argv[2],
    $argv[5],
    $argv[4],
    (int) $argv[3]
);

echo $result['success'] ? 'SUCCESS' : 'FAIL:' . $result['message'];
echo "\n";
