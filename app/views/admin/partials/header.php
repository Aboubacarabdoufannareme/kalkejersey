<?php
// Shared admin layout: left sidebar + compact top header.
// Expects:
//   $pageTitle  — string, already set by the page
//   $admin      — array with at least 'full_name' (from AdminAuth::user())
//   $activeNav  — 'dashboard' | 'products' | 'categories' | 'inventory'
//               | 'orders' | 'payments' | 'refunds' | 'shipping'
//               | 'customers' | 'custom-requests' | 'notifications'
//               | 'reports' | 'admins'
$activeNav = $activeNav ?? '';

// Unread admin notification count for the badge. Computed lazily
// here so every admin page gets it without per-controller changes.
$unreadNotifications = 0;
if (isset($connection)) {
    require_once __DIR__ . '/../../../models/Notification.php';
    $unreadNotifications = (new Notification($connection))->unreadAdminCount();
}

// Sidebar navigation structure: group label => [key => [url, label, icon]].
$adminNavGroups = [
    'Main' => [
        'dashboard' => ['index.php', 'Dashboard', '📊'],
    ],
    'Store Management' => [
        'products'         => ['products.php', 'Products', '👕'],
        'categories'       => ['categories.php', 'Categories', '🗂️'],
        'inventory'        => ['inventory.php', 'Inventory', '📦'],
        'orders'           => ['orders.php', 'Orders', '🧾'],
        'payments'         => ['orders.php?payment_status=pending', 'Payments', '💳'],
        'refunds'          => ['orders.php?payment_status=refunded', 'Refunds', '↩️'],
        'shipping'         => ['shipping.php', 'Shipping', '🚚'],
    ],
    'People & Services' => [
        'customers'        => ['customers.php', 'Customers', '👥'],
        'custom-requests'  => ['custom-requests.php', 'Custom Requests', '✏️'],
        'notifications'    => ['notifications.php', 'Notifications', '🔔'],
    ],
    'Administration' => [
        'reports'          => ['reports.php', 'Reports', '📈'],
        'admins'           => ['admins.php', 'Administrators', '🛡️'],
    ],
];

// Short heading for the top bar (strip the shared title suffix).
$adminHeading = trim(str_replace('| KalkeJersey Admin', '', (string) $pageTitle));
if ($adminHeading === '') {
    $adminHeading = 'Dashboard';
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title><?= htmlspecialchars($pageTitle) ?></title>

    <link rel="stylesheet" href="../assets/css/style.css">
</head>

<body class="admin-body">

    <a class="skip-link" href="#main-content">Skip to main content</a>

    <div class="admin-layout" id="admin-layout">

        <!-- SIDEBAR -->
        <aside class="admin-sidebar" id="admin-sidebar" aria-label="Admin navigation">
            <div class="sidebar-brand">
                <a href="index.php" class="logo">
                    KALKE<span>JERSEY</span>
                </a>
                <span class="admin-tag">ADMIN</span>
            </div>

            <nav class="sidebar-nav" aria-label="Admin sections">
                <?php foreach ($adminNavGroups as $groupLabel => $items): ?>
                    <div class="nav-group">
                        <p class="nav-group-label"><?= htmlspecialchars($groupLabel) ?></p>
                        <ul>
                            <?php foreach ($items as $key => [$url, $label, $icon]): ?>
                                <li>
                                    <a href="<?= htmlspecialchars($url) ?>"
                                       class="sidebar-link<?= $activeNav === $key ? ' is-active' : '' ?>"
                                       <?= $activeNav === $key ? 'aria-current="page"' : '' ?>
                                       aria-label="<?= htmlspecialchars($label) ?>"
                                       title="<?= htmlspecialchars($label) ?>">
                                        <span class="sidebar-icon" aria-hidden="true"><?= $icon ?></span>
                                        <span class="sidebar-label"><?= htmlspecialchars($label) ?></span>
                                        <?php if ($key === 'notifications' && $unreadNotifications > 0): ?>
                                            <span class="nav-badge" aria-label="<?= (int) $unreadNotifications ?> unread"><?= (int) $unreadNotifications ?></span>
                                        <?php endif; ?>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endforeach; ?>
            </nav>

            <div class="sidebar-footer">
                <button type="button" class="sidebar-collapse-btn" id="sidebar-collapse"
                        aria-expanded="true" aria-controls="admin-sidebar"
                        title="Collapse sidebar">
                    <span aria-hidden="true">⇤</span>
                    <span class="sidebar-label">Collapse</span>
                </button>
            </div>
        </aside>

        <!-- MOBILE DRAWER OVERLAY -->
        <div class="admin-overlay" id="admin-overlay" hidden></div>

        <!-- MAIN COLUMN -->
        <div class="admin-main">

            <!-- TOP HEADER -->
            <header class="admin-topbar">
                <div class="topbar-left">
                    <button type="button" class="nav-toggle" id="nav-toggle"
                            aria-expanded="false" aria-controls="admin-sidebar"
                            aria-label="Open navigation menu">
                        <span class="nav-toggle-bar" aria-hidden="true"></span>
                        <span class="nav-toggle-bar" aria-hidden="true"></span>
                        <span class="nav-toggle-bar" aria-hidden="true"></span>
                    </button>
                    <h1 class="admin-page-title"><?= htmlspecialchars($adminHeading) ?></h1>
                </div>

                <div class="topbar-actions">
                    <a href="notifications.php" class="topbar-icon-link"
                       aria-label="Notifications<?= $unreadNotifications > 0 ? ', ' . (int) $unreadNotifications . ' unread' : '' ?>">
                        🔔
                        <?php if ($unreadNotifications > 0): ?>
                            <span class="nav-badge" aria-hidden="true"><?= (int) $unreadNotifications ?></span>
                        <?php endif; ?>
                    </a>
                    <span class="admin-user"><?= htmlspecialchars($admin['full_name']) ?></span>
                    <a href="../index.php" class="account-link">View Store</a>
                    <form method="post" action="logout.php" class="logout-form">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-light">Log Out</button>
                    </form>
                </div>
            </header>

            <!-- PAGE CONTENT -->
            <main id="main-content" class="admin-content">
