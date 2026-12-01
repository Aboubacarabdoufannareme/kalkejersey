<?php

require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers.php';
require_once __DIR__ . '/../../app/models/AdminAuth.php';
require_once __DIR__ . '/../../app/models/AdminAudit.php';
require_once __DIR__ . '/../../app/models/AdminProduct.php';

no_store_headers();

$database = new Database();
$connection = $database->connect();

$auth = new AdminAuth($connection);
$auth->requireAdmin();
$admin = $auth->user();

$productModel = new AdminProduct($connection);
$auditModel = new AdminAudit($connection);

$productId = (int) ($_REQUEST['id'] ?? 0);
$product = $productId > 0 ? $productModel->getProduct($productId) : null;
$isEdit = $product !== null;

$errors = [];
$oldInput = [
    'name' => '',
    'category_id' => 0,
    'description' => '',
    'is_active' => 1,
];

// ---------- POST: save product ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_product'])) {
    if (!csrf_verify()) {
        flash_message('error', 'Your session expired. Please try again.');
        header('Location: ' . ($productId > 0 ? "product-form.php?id={$productId}" : 'product-form.php'));
        exit;
    }

    [$clean, $productErrors] = AdminProduct::validateProduct($_POST);
    $errors = $productErrors;

    // Determine slug base before variant SKU generation.
    $slugBase = AdminProduct::slugify((string) ($clean['name'] ?? 'product'));
    [$variants, $variantErrors] = $productModel->validateVariants(
        $_POST['variants'] ?? [],
        $isEdit ? $productId : 0,
        $slugBase
    );
    $errors = array_merge($errors, $variantErrors);

    if ($errors === []) {
        try {
            if ($isEdit) {
                $productModel->updateProduct($productId, $clean, $variants, (int) $admin['id']);
                $savedId = $productId;
                $auditModel->log((int) $admin['id'], 'product.updated', 'product', $savedId);
                flash_message('success', 'Product updated.');
            } else {
                $savedId = $productModel->createProduct($clean, $variants, (int) $admin['id']);
                $auditModel->log((int) $admin['id'], 'product.created', 'product', $savedId);
                flash_message('success', 'Product created.');
            }

            // ---------- image uploads ----------
            $files = $_FILES['new_images'] ?? null;
            if (is_array($files) && ($files['error'][0] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $hasAnyImage = $productModel->getImages($savedId) !== [];
                $firstAdded = false;
                foreach ($files['name'] as $i => $name) {
                    $file = [
                        'name' => $files['name'][$i],
                        'type' => $files['type'][$i],
                        'tmp_name' => $files['tmp_name'][$i],
                        'error' => $files['error'][$i],
                        'size' => $files['size'][$i],
                    ];
                    $result = AdminProduct::handleImageUpload($file);
                    if (!$result['ok']) {
                        flash_message('error', 'An image upload failed (' . $result['error'] . '). Product was saved without it.');
                        continue;
                    }
                    $isPrimary = !$hasAnyImage && !$firstAdded;
                    $productModel->addImage(
                        $savedId,
                        $result['path'],
                        trim((string) $clean['name']),
                        $isPrimary,
                        $i
                    );
                    $firstAdded = true;
                }
            }

            // Primary image selection.
            $primaryId = (int) ($_POST['primary_image_id'] ?? 0);
            if ($primaryId > 0) {
                $productModel->setPrimaryImage($primaryId, $savedId);
            }

            // Image deletions (only for existing product images).
            foreach ((array) ($_POST['delete_images'] ?? []) as $imgId) {
                $imgId = (int) $imgId;
                if ($imgId > 0) {
                    $productModel->deleteImage($imgId, $savedId);
                }
            }

            header('Location: product-form.php?id=' . $savedId);
            exit;
        } catch (PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                $errors[] = 'A duplicate SKU or variant combination was rejected by the database.';
            } else {
                error_log('Product save failed: ' . $e->getMessage());
                $errors[] = 'Could not save the product. Please try again.';
            }
        } catch (Throwable $e) {
            error_log('Product save failed: ' . $e->getMessage());
            $errors[] = 'Could not save the product. Please try again.';
        }
    }

    // Preserve input on error.
    $oldInput['name'] = (string) ($_POST['name'] ?? '');
    $oldInput['category_id'] = (int) ($_POST['category_id'] ?? 0);
    $oldInput['description'] = (string) ($_POST['description'] ?? '');
    $oldInput['is_active'] = !empty($_POST['is_active']) ? 1 : 0;
    $submittedVariants = $_POST['variants'] ?? [];
} else {
    $submittedVariants = [];
    if ($isEdit) {
        $oldInput = [
            'name' => $product['name'],
            'category_id' => (int) ($product['category_id'] ?? 0),
            'description' => (string) ($product['description'] ?? ''),
            'is_active' => (int) $product['is_active'],
        ];
    }
}

// Load existing data for the form.
$categories = $productModel->getCategories();
$images = $isEdit ? $productModel->getImages($productId) : [];
$variants = $isEdit ? $productModel->getVariants($productId) : [];

// Build variant lookup keyed "version-size".
$variantMap = [];
foreach ($variants as $v) {
    $variantMap[$v['version'] . '-' . $v['size']] = $v;
}

// Merge submitted values over existing for re-render after errors.
$displayVariants = [];
foreach (AdminProduct::VERSIONS as $ver) {
    foreach (AdminProduct::SIZES as $size) {
        $key = $ver . '-' . $size;
        $existing = $variantMap[$key] ?? null;
        $sub = $submittedVariants[$key] ?? null;
        $displayVariants[$key] = [
            'version' => $ver,
            'size' => $size,
            'price' => $sub['price'] ?? ($existing['price'] ?? ($ver === 'fan' ? '120.00' : '140.00')),
            'stock' => $sub['stock'] ?? ($existing['stock_quantity'] ?? '0'),
            'low_stock' => $sub['low_stock'] ?? ($existing['low_stock_threshold'] ?? 5),
            'sku' => $sub['sku'] ?? ($existing['sku'] ?? ''),
            'is_active' => $sub !== null
                ? !empty($sub['is_active'])
                : ($existing !== null ? (int) $existing['is_active'] === 1 : true),
            'exists' => $existing !== null,
        ];
    }
}

$flashMessages = get_flash_messages();

$pageTitle = ($isEdit ? 'Edit Product' : 'Add Product') . ' | KalkeJersey Admin';
$activeNav = 'products';

require __DIR__ . '/../../app/views/admin/partials/header.php';
require __DIR__ . '/../../app/views/admin/product-form.php';
require __DIR__ . '/../../app/views/admin/partials/footer.php';
