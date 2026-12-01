<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

// Concurrency worker: cancel a single order. Usage: php test_cancel_worker.php <orderId> <adminId>
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/models/AdminOrder.php';

$pdo = (new Database())->connect();
$model = new AdminOrder($pdo);

$result = $model->updateStatus(
    (int) $argv[1],
    'cancelled',
    (int) $argv[2],
    'Concurrent cancel test'
);

echo $result['success'] ? 'WIN' : 'LOSE: ' . $result['message'] . "\n";
