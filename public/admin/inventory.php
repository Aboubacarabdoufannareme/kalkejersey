<?php

require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers.php';
require_once __DIR__ . '/../../app/models/AdminAuth.php';
require_once __DIR__ . '/../../app/models/AdminInventory.php';

no_store_headers();

$database = new Database();
$connection = $database->connect();

$auth = new AdminAuth($connection);
$auth->requireAdmin();
$admin = $auth->user();
$adminId = (int) $admin['id'];

$inventoryModel = new AdminInventory($connection);

// ---------- POST: stock adjustment ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['adjust_stock'])) {
    if (!csrf_verify()) {
        flash_message('error', 'Your session expired. Please try again.');
        header('Location: inventory.php');
        exit;
    }
    $variantId = (int) ($_POST['variant_id'] ?? 0);
    $newQty = filter_var($_POST['new_quantity'] ?? null, FILTER_VALIDATE_INT);
    $reason = (string) ($_POST['reason'] ?? '');

    if ($variantId <= 0 || $newQty === false || $newQty < 0) {
        flash_message('error', 'Invalid stock adjustment.');
    } else {
        $result = $inventoryModel->setStock($variantId, $newQty, $reason, $adminId);
        if ($result['ok']) {
            flash_message('success', sprintf(
                'Stock updated: %d → %d.',
                $result['previous'],
                $result['new']
            ));
        } else {
            flash_message('error', $result['error']);
        }
    }
    header('Location: inventory.php');
    exit;
}

$filters = AdminInventory::sanitizeFilters($_GET);
$perPage = AdminInventory::clampPerPage((int) ($_GET['per_page'] ?? 20));
$totalVariants = $inventoryModel->countVariants($filters);
$totalPages = max(1, (int) ceil($totalVariants / $perPage));
$page = max(1, min((int) ($_GET['page'] ?? 1), $totalPages));

$variants = $inventoryModel->listVariants($filters, $page, $perPage);
$stats = $inventoryModel->stats();
$products = $inventoryModel->products();

$movePage = max(1, (int) ($_GET['movements_page'] ?? 1));
$movementsPerPage = 15;
$movementCount = $inventoryModel->countMovements();
$movementPages = max(1, (int) ceil($movementCount / $movementsPerPage));
$movePage = min($movePage, $movementPages);
$movements = $inventoryModel->listMovements($movePage, $movementsPerPage);

$flashMessages = get_flash_messages();

$pageTitle = 'Inventory | KalkeJersey Admin';
$activeNav = 'inventory';

require __DIR__ . '/../../app/views/admin/partials/header.php';
require __DIR__ . '/../../app/views/admin/inventory.php';
require __DIR__ . '/../../app/views/admin/partials/footer.php';
