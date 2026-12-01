<?php

require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers.php';
require_once __DIR__ . '/../../app/models/AdminAuth.php';
require_once __DIR__ . '/../../app/models/Notification.php';

no_store_headers();

$database = new Database();
$connection = $database->connect();

$auth = new AdminAuth($connection);
$auth->requireAdmin();

$notificationModel = new Notification($connection);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_read']) && csrf_verify()) {
    $notificationModel->markAdminRead();
    header('Location: notifications.php');
    exit;
}

$notifications = $notificationModel->listAdminNotifications(100);
$flashMessages = get_flash_messages();

$pageTitle = 'Notifications | KalkeJersey Admin';
$activeNav = 'notifications';

require __DIR__ . '/../../app/views/admin/partials/header.php';
require __DIR__ . '/../../app/views/admin/notifications.php';
require __DIR__ . '/../../app/views/admin/partials/footer.php';
