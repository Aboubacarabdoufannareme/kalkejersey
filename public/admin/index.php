<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers.php';
require_once __DIR__ . '/../../app/models/AdminAuth.php';
require_once __DIR__ . '/../../app/models/AdminReport.php';

no_store_headers();

$database = new Database();
$connection = $database->connect();

$auth = new AdminAuth($connection);
$auth->requireAdmin();

$admin = $auth->user();
$reportModel = new AdminReport($connection);

$summary = $reportModel->dashboardSummary();
$todayRange = AdminReport::resolveRange('today');
$todayRevenue = $reportModel->revenueSummary($todayRange);
$lowStock = $reportModel->lowStockVariants(8);
$outOfStock = $reportModel->outOfStockVariants(8);
$pendingPayments = $reportModel->pendingPayments(8);

$flashMessages = get_flash_messages();

$pageTitle = 'Admin Dashboard | KalkeJersey';
$activeNav = 'dashboard';

require __DIR__ . '/../../app/views/admin/partials/header.php';
require __DIR__ . '/../../app/views/admin/index.php';
require __DIR__ . '/../../app/views/admin/partials/footer.php';
