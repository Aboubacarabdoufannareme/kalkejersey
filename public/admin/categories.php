<?php

require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers.php';
require_once __DIR__ . '/../../app/models/AdminAuth.php';
require_once __DIR__ . '/../../app/models/AdminAudit.php';
require_once __DIR__ . '/../../app/models/AdminCategory.php';

no_store_headers();

$database = new Database();
$connection = $database->connect();

$auth = new AdminAuth($connection);
$auth->requireAdmin();
$admin = $auth->user();

$categoryModel = new AdminCategory($connection);
$auditModel = new AdminAudit($connection);
$adminId = (int) $admin['id'];

$editId = (int) ($_GET['edit'] ?? $_POST['edit_id'] ?? 0);
$editing = $editId > 0 ? $categoryModel->getCategory($editId) : null;

$formValues = ['name' => '', 'description' => '', 'is_active' => 1];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        flash_message('error', 'Your session expired. Please try again.');
        header('Location: categories.php');
        exit;
    }

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'toggle') {
        $id = (int) ($_POST['category_id'] ?? 0);
        $cat = $id > 0 ? $categoryModel->getCategory($id) : null;
        if ($cat !== null) {
            $categoryModel->setActive($id, (int) $cat['is_active'] !== 1);
            $auditModel->log($adminId,
                $cat['is_active'] ? 'category.deactivated' : 'category.activated',
                'category', $id);
            flash_message('success', $cat['is_active'] ? 'Category deactivated.' : 'Category activated.');
        } else {
            flash_message('error', 'Category not found.');
        }
        header('Location: categories.php');
        exit;
    }

    if ($action === 'save') {
        [$clean, $errors] = AdminCategory::validate($_POST);
        if ($errors === []) {
            try {
                $targetId = (int) ($_POST['category_id'] ?? 0);
                if ($targetId > 0 && $categoryModel->getCategory($targetId) !== null) {
                    $categoryModel->update($targetId, $clean);
                    $auditModel->log($adminId, 'category.updated', 'category', $targetId);
                    flash_message('success', 'Category updated.');
                } else {
                    $newCatId = $categoryModel->create($clean);
                    $auditModel->log($adminId, 'category.created', 'category', $newCatId);
                    flash_message('success', 'Category created.');
                }
                header('Location: categories.php');
                exit;
            } catch (PDOException $e) {
                if ((string) $e->getCode() === '23000') {
                    $errors[] = 'A category with that name already exists.';
                } else {
                    error_log('Category save failed: ' . $e->getMessage());
                    $errors[] = 'Could not save the category. Please try again.';
                }
            } catch (Throwable $e) {
                error_log('Category save failed: ' . $e->getMessage());
                $errors[] = 'Could not save the category. Please try again.';
            }
        }
        $formValues = [
            'name' => (string) ($_POST['name'] ?? ''),
            'description' => (string) ($_POST['description'] ?? ''),
            'is_active' => !empty($_POST['is_active']) ? 1 : 0,
        ];
    }
}

if ($editing !== null) {
    $formValues = [
        'name' => $editing['name'],
        'description' => (string) ($editing['description'] ?? ''),
        'is_active' => (int) $editing['is_active'],
    ];
}

$categories = $categoryModel->listCategories();
$flashMessages = get_flash_messages();

$pageTitle = 'Categories | KalkeJersey Admin';
$activeNav = 'categories';

require __DIR__ . '/../../app/views/admin/partials/header.php';
require __DIR__ . '/../../app/views/admin/categories.php';
require __DIR__ . '/../../app/views/admin/partials/footer.php';
