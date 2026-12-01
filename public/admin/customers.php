<?php

require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers.php';
require_once __DIR__ . '/../../app/models/AdminAuth.php';
require_once __DIR__ . '/../../app/models/AdminAudit.php';
require_once __DIR__ . '/../../app/models/AdminCustomer.php';

no_store_headers();

$database = new Database();
$connection = $database->connect();

$auth = new AdminAuth($connection);
$auth->requireAdmin();

$customerModel = new AdminCustomer($connection);
$filters = AdminCustomer::sanitizeFilters($_GET);
$perPage = AdminCustomer::clampPerPage((int) ($_GET['per_page'] ?? 20));
$totalCustomers = $customerModel->countCustomers($filters);
$totalPages = max(1, (int) ceil($totalCustomers / $perPage));
$page = max(1, min((int) ($_GET['page'] ?? 1), $totalPages));

$customers = $customerModel->listCustomers($filters, $page, $perPage);
$flashMessages = get_flash_messages();

$pageTitle = 'Customers | KalkeJersey Admin';
$activeNav = 'customers';

require __DIR__ . '/../../app/views/admin/partials/header.php';
require __DIR__ . '/../../app/views/admin/customers.php';
require __DIR__ . '/../../app/views/admin/partials/footer.php';
