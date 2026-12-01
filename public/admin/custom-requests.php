<?php

require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers.php';
require_once __DIR__ . '/../../app/models/AdminAuth.php';
require_once __DIR__ . '/../../app/models/CustomRequest.php';

no_store_headers();

$database = new Database();
$connection = $database->connect();

$auth = new AdminAuth($connection);
$auth->requireAdmin();

$requestModel = new CustomRequest($connection);

$filters = CustomRequest::sanitizeAdminFilters($_GET);

$perPage = CustomRequest::clampPerPage((int) ($_GET['per_page'] ?? 20));
$totalRequests = $requestModel->countRequests($filters);
$totalPages = max(1, (int) ceil($totalRequests / $perPage));

$page = (int) ($_GET['page'] ?? 1);
if ($page < 1) {
    $page = 1;
}
if ($page > $totalPages) {
    $page = $totalPages;
}

$requests = $requestModel->listRequests($filters, $page, $perPage);

$flashMessages = get_flash_messages();

$statusOptions = ['' => 'All Statuses'] + CustomRequest::STATUSES;

$pageTitle = 'Custom Requests | KalkeJersey Admin';
$activeNav = 'custom-requests';

require __DIR__ . '/../../app/views/admin/partials/header.php';
require __DIR__ . '/../../app/views/admin/custom-requests.php';
require __DIR__ . '/../../app/views/admin/partials/footer.php';
