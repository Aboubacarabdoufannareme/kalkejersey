<?php

require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers.php';
require_once __DIR__ . '/../../app/models/AdminAuth.php';
require_once __DIR__ . '/../../app/models/AdminAudit.php';
require_once __DIR__ . '/../../app/models/AdminManager.php';

no_store_headers();

$database = new Database();
$connection = $database->connect();

$auth = new AdminAuth($connection);
$auth->requireAdmin();
$admin = $auth->user();
$adminId = (int) $admin['id'];

$manager = new AdminManager($connection);
$audit = new AdminAudit($connection);

$createErrors = [];
$createValues = ['full_name' => '', 'email' => '', 'phone' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        flash_message('error', 'Your session expired. Please try again.');
        header('Location: admins.php');
        exit;
    }
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'toggle') {
        $targetId = (int) ($_POST['admin_id'] ?? 0);
        $target = $targetId > 0 ? $manager->getAdmin($targetId) : null;
        if ($target !== null) {
            [$ok, $err] = $manager->setActive($targetId, (int) $target['is_active'] !== 1, $adminId);
            if ($ok) {
                $audit->log($adminId,
                    (int) $target['is_active'] === 1 ? 'admin.deactivated' : 'admin.activated',
                    'admin', $targetId, $target['email']);
                flash_message('success', 'Admin account updated.');
            } else {
                flash_message('error', $err);
            }
        } else {
            flash_message('error', 'Admin account not found.');
        }
        header('Location: admins.php');
        exit;
    }

    if ($action === 'create') {
        [$newId, $createErrors] = $manager->createAdmin(
            (string) ($_POST['full_name'] ?? ''),
            (string) ($_POST['email'] ?? ''),
            (string) ($_POST['phone'] ?? ''),
            (string) ($_POST['password'] ?? '')
        );
        if ($newId !== null) {
            $audit->log($adminId, 'admin.created', 'admin', $newId,
                (string) ($_POST['email'] ?? ''));
            flash_message('success', 'Administrator account created.');
            header('Location: admins.php');
            exit;
        }
        $createValues = [
            'full_name' => (string) ($_POST['full_name'] ?? ''),
            'email' => (string) ($_POST['email'] ?? ''),
            'phone' => (string) ($_POST['phone'] ?? ''),
        ];
    }
}

$admins = $manager->listAdmins();
$activity = $audit->recent(20);
$flashMessages = get_flash_messages();

$pageTitle = 'Administrators | KalkeJersey Admin';
$activeNav = 'admins';

require __DIR__ . '/../../app/views/admin/partials/header.php';
require __DIR__ . '/../../app/views/admin/admins.php';
require __DIR__ . '/../../app/views/admin/partials/footer.php';
