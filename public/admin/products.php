<?php

require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers.php';
require_once __DIR__ . '/../../app/models/AdminAuth.php';
require_once __DIR__ . '/../../app/models/AdminProduct.php';

no_store_headers();

$database = new Database();
$connection = $database->connect();

$auth = new AdminAuth($connection);
$auth->requireAdmin();
$admin = $auth->user();

$productModel = new AdminProduct($connection);

$filters = AdminProduct::sanitizeFilters($_GET);
$perPage = AdminProduct::clampPerPage((int) ($_GET['per_page'] ?? 20));
$totalProducts = $productModel->countProducts($filters);
$totalPages = max(1, (int) ceil($totalProducts / $perPage));

$page = (int) ($_GET['page'] ?? 1);
$page = max(1, min($page, $totalPages));

$products = $productModel->listProducts($filters, $page, $perPage);
$categories = $productModel->getCategories();
$flashMessages = get_flash_messages();

$pageTitle = 'Products | KalkeJersey Admin';
$activeNav = 'products';

require __DIR__ . '/../../app/views/admin/partials/header.php';
require __DIR__ . '/../../app/views/admin/products.php';
require __DIR__ . '/../../app/views/admin/partials/footer.php';
