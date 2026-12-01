<?php

// POST-only endpoint: toggle product active status.
// No HTML output — redirects back to the product list.

require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers.php';
require_once __DIR__ . '/../../app/models/AdminAuth.php';
require_once __DIR__ . '/../../app/models/AdminAudit.php';
require_once __DIR__ . '/../../app/models/AdminProduct.php';

no_store_headers();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify()) {
    header('Location: products.php');
    exit;
}

$database = new Database();
$connection = $database->connect();

$auth = new AdminAuth($connection);
$auth->requireAdmin();

$productId = (int) ($_POST['product_id'] ?? 0);
$action = (string) ($_POST['action'] ?? '');

$admin = $auth->user();
$model = new AdminProduct($connection);
$auditModel = new AdminAudit($connection);
$product = $productId > 0 ? $model->getProduct($productId) : null;

if ($product !== null && $action === 'toggle') {
    $model->setActive($productId, (int) $product['is_active'] !== 1);
    $auditModel->log((int) $admin['id'],
        $product['is_active'] ? 'product.deactivated' : 'product.activated',
        'product', $productId);
    flash_message('success', $product['is_active']
        ? 'Product activated.'
        : 'Product deactivated.');
} else {
    flash_message('error', 'Invalid product action.');
}

header('Location: products.php');
exit;
