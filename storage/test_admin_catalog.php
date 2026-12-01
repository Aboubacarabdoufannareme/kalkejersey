<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

// Tests: AdminProduct, AdminCategory, AdminInventory.
// CLI only; all rows are temporary and deleted at the end.

require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/models/AdminProduct.php';
require_once __DIR__ . '/../app/models/AdminCategory.php';
require_once __DIR__ . '/../app/models/AdminInventory.php';
require_once __DIR__ . '/../app/models/Product.php';

$pdo = (new Database())->connect();
$productModel = new AdminProduct($pdo);
$categoryModel = new AdminCategory($pdo);
$inventoryModel = new AdminInventory($pdo);

$pass = 0;
$fail = 0;
function check(string $label, bool $ok): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS  {$label}\n"; }
    else { $fail++; echo "FAIL  {$label}\n"; }
}

// ---------- setup ----------
$adminEmail = 'cat-admin@test.local';
$catSlug = 'kj-t-cat';
$prodSlugBase = 'KJ Test Catalog Jersey';

$pdo->exec("DELETE FROM kj_users WHERE email = '{$adminEmail}'");
$pdo->exec("DELETE FROM kj_categories WHERE slug LIKE 'kj-t-cat%' OR slug LIKE 'test-cat%'");
$pdo->exec("DELETE FROM kj_products WHERE name LIKE 'KJ Test%'");

$pdo->prepare("INSERT INTO kj_users (full_name, email, password_hash, role, is_active)
    VALUES ('Cat Admin', '{$adminEmail}', :h, 'admin', 1)")
    ->execute(['h' => password_hash('x', PASSWORD_DEFAULT)]);
$adminId = (int) $pdo->lastInsertId();

$productIds = [];

// ---------- category tests ----------
[$clean, $errs] = AdminCategory::validate(['name' => 'Test Cat', 'is_active' => '1']);
check('category validate ok', $errs === [] && $clean['name'] === 'Test Cat');

[$clean2, $errs2] = AdminCategory::validate(['name' => '']);
check('category empty name rejected', $errs2 !== []);

$catId = $categoryModel->create($clean);
$catId2 = $categoryModel->create(['name' => 'Test Cat', 'description' => null, 'is_active' => 1]);
check('category create', $catId > 0);
// Second create with same name gets a suffixed slug (not an error).
$cat2 = $categoryModel->getCategory($catId2);
check('category duplicate name gets unique slug', $cat2 !== null && $cat2['slug'] !== 'test-cat');

$categoryModel->setActive($catId2, false);
check('category deactivate', (int) $categoryModel->getCategory($catId2)['is_active'] === 0);
$categoryModel->setActive($catId2, true);

// L6: category slug is stable across renames — shop.php?category=<slug>
// links must keep working.
$categoryModel->update($catId, ['name' => 'Test Cat Renamed', 'description' => null, 'is_active' => 1]);
check('category slug stable on rename', $categoryModel->getCategory($catId)['slug'] === 'test-cat');

// ---------- product create ----------
[$pClean, $pErrs] = AdminProduct::validateProduct([
    'name' => $prodSlugBase, 'category_id' => (string) $catId,
    'description' => 'Test desc', 'is_active' => '1',
]);
check('product validate ok', $pErrs === []);

$variants = [
    ['version' => 'fan', 'size' => 'M', 'sku' => 'KJ-T-FAN-M', 'price' => 120.00,
     'stock_quantity' => 10, 'is_active' => 1, 'low_stock_threshold' => 3],
    ['version' => 'pro', 'size' => 'L', 'sku' => 'KJ-T-PRO-L', 'price' => 140.00,
     'stock_quantity' => 5, 'is_active' => 1, 'low_stock_threshold' => 2],
];

$pid = $productModel->createProduct($pClean, $variants);
$productIds[] = $pid;
check('product create', $pid > 0);

$prod = $productModel->getProduct($pid);
check('product slug generated', $prod['slug'] === 'kj-test-catalog-jersey');
check('product category assigned', (int) $prod['category_id'] === $catId);

$vs = $productModel->getVariants($pid);
check('variants created', count($vs) === 2);

// SKU duplicate across products rejected by the DB unique key.
$dupRejected = false;
$pid2 = 0;
try {
    $pid2 = $productModel->createProduct(
        ['name' => 'KJ Test Second', 'category_id' => null, 'description' => null, 'is_active' => 1],
        [['version' => 'fan', 'size' => 'S', 'sku' => 'KJ-T-FAN-M', 'price' => 1,
          'stock_quantity' => 1, 'is_active' => 1, 'low_stock_threshold' => 1]]
    );
} catch (PDOException $e) {
    $dupRejected = ($e->errorInfo[1] ?? 0) === 1062;
}
check('duplicate SKU rejected by DB', $dupRejected);
if ($pid2 > 0) { $productIds[] = $pid2; }

// validateVariants catches SKU used by a DIFFERENT product.
[$vv, $vErrs] = $productModel->validateVariants(
    ['fan-S' => ['price' => '10', 'stock' => '1', 'sku' => 'KJ-T-FAN-M', 'is_active' => '1']],
    0, 'whatever'
);
check('validateVariants rejects SKU used by another product', $vErrs !== []);

// Duplicate (version,size) combo via unique index.
$dupCombo = false;
try {
    $pdo->prepare("INSERT INTO kj_product_variants
        (product_id, sku, version, size, price, stock_quantity, is_active)
        VALUES (:p, 'KJ-T-DUP', 'fan', 'M', 1.00, 1, 1)")
        ->execute([':p' => $pid]);
} catch (PDOException $e) {
    $dupCombo = ($e->errorInfo[1] ?? 0) === 1062;
}
check('unique (product,version,size) enforced', $dupCombo);

// ---------- update ----------
$productModel->updateProduct($pid, [
    'name' => 'KJ Test Catalog Jersey Renamed',
    'category_id' => null, 'description' => 'New desc', 'is_active' => 0,
], [
    ['version' => 'fan', 'size' => 'M', 'sku' => 'KJ-T-FAN-M', 'price' => 99.99,
     'stock_quantity' => 20, 'is_active' => 1, 'low_stock_threshold' => 4],
    // pro-L removed -> should be deactivated, not deleted
]);
$prod2 = $productModel->getProduct($pid);
check('product updated inactive', (int) $prod2['is_active'] === 0);
check('product slug stable on rename (old links keep working)', $prod2['slug'] === 'kj-test-catalog-jersey');
$vs2 = $productModel->getVariants($pid);
$proL = null;
foreach ($vs2 as $v) { if ($v['version'] === 'pro') { $proL = $v; } }
check('removed variant deactivated not deleted', $proL !== null && (int) $proL['is_active'] === 0);
$fanM = null;
foreach ($vs2 as $v) { if ($v['version'] === 'fan') { $fanM = $v; } }
check('variant price/stock updated', $fanM !== null && (float) $fanM['price'] === 99.99 && (int) $fanM['stock_quantity'] === 20);

// ---------- toggle ----------
$productModel->setActive($pid, true);
check('product activate', (int) $productModel->getProduct($pid)['is_active'] === 1);

// L6: the ORIGINAL slug must still resolve to this product on the
// storefront, and the name-derived slug must not resolve to it.
$storefront = new Product($pdo);
$byOld = $storefront->getProductBySlug('kj-test-catalog-jersey');
$byNew = $storefront->getProductBySlug('kj-test-catalog-jersey-renamed');
check('old slug resolves after rename', $byOld !== null && (int) $byOld['id'] === $pid);
check('name-derived slug does not hijack the product', $byNew === null);

// ---------- image validation (negative paths work in CLI) ----------
$imgRes = AdminProduct::handleImageUpload(['error' => UPLOAD_ERR_NO_FILE]);
check('image no-file handled', $imgRes['ok'] === false && $imgRes['error'] === 'no_file');
$imgRes2 = AdminProduct::handleImageUpload(['error' => UPLOAD_ERR_OK, 'size' => 99999999, 'tmp_name' => 'x', 'name' => 'x.php']);
check('image oversize rejected', $imgRes2['ok'] === false && $imgRes2['error'] === 'too_large');

// ---------- inventory ----------
$variantId = (int) $fanM['id'];
$res = $inventoryModel->setStock($variantId, 25, 'restock', $adminId);
check('setStock ok', $res['ok'] === true && $res['previous'] === 20 && $res['new'] === 25);

$resNeg = $inventoryModel->setStock($variantId, -5, 'bad', $adminId);
check('negative stock rejected', $resNeg['ok'] === false);

$resNoReason = $inventoryModel->setStock($variantId, 30, '   ', $adminId);
check('empty reason rejected', $resNoReason['ok'] === false);

$res2 = $inventoryModel->setStock($variantId, 30, 'count correction', $adminId);
check('setStock to 30', $res2['ok'] === true && $res2['new'] === 30);

$movements = $inventoryModel->listMovements(1, 50, $variantId);
check('movements recorded', count($movements) >= 2);
$last = $movements[0];
check('movement fields correct', $last['movement_type'] === 'admin_adjust'
    && (int) $last['previous_quantity'] === 25 && (int) $last['new_quantity'] === 30
    && (int) $last['quantity_change'] === 5 && $last['admin_name'] === 'Cat Admin');

$stats = $inventoryModel->stats();
check('inventory stats sane', $stats['total_variants'] >= 10 && $stats['total_units'] >= 0);

$filters = AdminInventory::sanitizeFilters(['stock' => 'low']);
check('stock filter sanitize', $filters['stock'] === 'low');
$list = $inventoryModel->listVariants(['search' => '', 'stock' => 'low', 'product_id' => 0], 1, 50);
check('low stock list runs', is_array($list));

// ---------- cleanup ----------
foreach ($productIds as $id) {
    $pdo->prepare("DELETE FROM kj_product_images WHERE product_id = :p")->execute([':p' => $id]);
    $pdo->prepare("DELETE FROM kj_product_variants WHERE product_id = :p")->execute([':p' => $id]);
    $pdo->prepare("DELETE FROM kj_products WHERE id = :p")->execute([':p' => $id]);
}
$pdo->exec("DELETE FROM kj_stock_movements WHERE variant_id NOT IN (SELECT id FROM kj_product_variants)");
$pdo->prepare("DELETE FROM kj_users WHERE email = :e")->execute([':e' => $adminEmail]);
$pdo->exec("DELETE FROM kj_categories WHERE slug LIKE 'kj-t-cat%' OR slug LIKE 'test-cat%'");

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
