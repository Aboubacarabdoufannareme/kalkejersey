<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

// Regression tests for audit M1: stock changes made through product
// create/edit must write kj_stock_movements rows in the same transaction.
// CLI only. Cleans up all test data (movements cascade with variants).

require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/helpers.php';
require_once __DIR__ . '/../app/models/AdminProduct.php';
require_once __DIR__ . '/../app/models/AdminCategory.php';

$pdo = (new Database())->connect();
$productModel = new AdminProduct($pdo);
$categoryModel = new AdminCategory($pdo);

$pass = 0; $fail = 0;
function check(string $label, bool $ok): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS  {$label}\n"; }
    else { $fail++; echo "FAIL  {$label}\n"; }
}

// ---------- fixtures ----------
$adminEmail = 'm1-admin@example.com';
$pdo->exec("DELETE FROM kj_users WHERE email='{$adminEmail}'");
$pdo->prepare("INSERT INTO kj_users (full_name,email,password_hash,role,is_active) VALUES ('M1 Admin','{$adminEmail}',:h,'admin',1)")
    ->execute(['h' => password_hash('x', PASSWORD_DEFAULT)]);
$adminId = (int) $pdo->lastInsertId();

$catId = $categoryModel->create(['name' => 'M1 Test Cat', 'description' => null, 'is_active' => 1]);
$movBase = (int) $pdo->query("SELECT COALESCE(MAX(id),0) FROM kj_stock_movements")->fetchColumn();
$productIds = [];

function movementsForVariant(PDO $pdo, int $variantId): array
{
    $stmt = $pdo->prepare("SELECT * FROM kj_stock_movements WHERE variant_id = :v ORDER BY id");
    $stmt->execute([':v' => $variantId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
function variantByKey(PDO $pdo, int $pid, string $ver, string $size): ?array
{
    $stmt = $pdo->prepare("SELECT * FROM kj_product_variants WHERE product_id=:p AND version=:v AND size=:s");
    $stmt->execute([':p' => $pid, ':v' => $ver, ':s' => $size]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    return $r === false ? null : $r;
}

// ---------- create: initial stock movements ----------
$pClean = ['name' => 'M1 Movement Jersey', 'category_id' => $catId,
           'description' => null, 'is_active' => 1];
$variants = [
    ['version' => 'fan', 'size' => 'M', 'sku' => 'M1-FAN-M', 'price' => 120.00,
     'stock_quantity' => 10, 'is_active' => 1, 'low_stock_threshold' => 3],
    ['version' => 'fan', 'size' => 'L', 'sku' => 'M1-FAN-L', 'price' => 120.00,
     'stock_quantity' => 0, 'is_active' => 1, 'low_stock_threshold' => 3],
    ['version' => 'pro', 'size' => 'M', 'sku' => 'M1-PRO-M', 'price' => 140.00,
     'stock_quantity' => 5, 'is_active' => 1, 'low_stock_threshold' => 2],
];
$pid = $productModel->createProduct($pClean, $variants, $adminId);
$productIds[] = $pid;
check('product created', $pid > 0);

$fanM = variantByKey($pdo, $pid, 'fan', 'M');
$fanL = variantByKey($pdo, $pid, 'fan', 'L');
$proM = variantByKey($pdo, $pid, 'pro', 'M');
check('variants exist', $fanM && $fanL && $proM);

$m = movementsForVariant($pdo, (int) $fanM['id']);
check('create: initial stock movement recorded',
    count($m) === 1 && $m[0]['movement_type'] === 'admin_adjust'
    && (int) $m[0]['previous_quantity'] === 0 && (int) $m[0]['new_quantity'] === 10
    && (int) $m[0]['quantity_change'] === 10
    && $m[0]['reason'] === 'Initial stock'
    && (int) $m[0]['admin_user_id'] === $adminId);
$mL = movementsForVariant($pdo, (int) $fanL['id']);
check('create: zero initial stock -> no movement', count($mL) === 0);
$mP = movementsForVariant($pdo, (int) $proM['id']);
check('create: second variant initial stock', count($mP) === 1 && (int) $mP[0]['new_quantity'] === 5);

// ---------- update: increase ----------
$productModel->updateProduct($pid, $pClean, [
    ['version' => 'fan', 'size' => 'M', 'sku' => 'M1-FAN-M', 'price' => 120.00,
     'stock_quantity' => 25, 'is_active' => 1, 'low_stock_threshold' => 3],
    ['version' => 'fan', 'size' => 'L', 'sku' => 'M1-FAN-L', 'price' => 120.00,
     'stock_quantity' => 0, 'is_active' => 1, 'low_stock_threshold' => 3],
    ['version' => 'pro', 'size' => 'M', 'sku' => 'M1-PRO-M', 'price' => 140.00,
     'stock_quantity' => 5, 'is_active' => 1, 'low_stock_threshold' => 2],
], $adminId);
$m = movementsForVariant($pdo, (int) $fanM['id']);
check('update: increase adds movement', count($m) === 2
    && (int) $m[1]['quantity_change'] === 15
    && (int) $m[1]['previous_quantity'] === 10 && (int) $m[1]['new_quantity'] === 25
    && $m[1]['movement_type'] === 'admin_adjust'
    && (int) $m[1]['admin_user_id'] === $adminId);

// ---------- update: decrease ----------
$productModel->updateProduct($pid, $pClean, [
    ['version' => 'fan', 'size' => 'M', 'sku' => 'M1-FAN-M', 'price' => 120.00,
     'stock_quantity' => 8, 'is_active' => 1, 'low_stock_threshold' => 3],
    ['version' => 'fan', 'size' => 'L', 'sku' => 'M1-FAN-L', 'price' => 120.00,
     'stock_quantity' => 0, 'is_active' => 1, 'low_stock_threshold' => 3],
    ['version' => 'pro', 'size' => 'M', 'sku' => 'M1-PRO-M', 'price' => 140.00,
     'stock_quantity' => 5, 'is_active' => 1, 'low_stock_threshold' => 2],
], $adminId);
$m = movementsForVariant($pdo, (int) $fanM['id']);
check('update: decrease adds negative movement', count($m) === 3
    && (int) $m[2]['quantity_change'] === -17
    && (int) $m[2]['previous_quantity'] === 25 && (int) $m[2]['new_quantity'] === 8);
check('variant stock matches movement', (int) variantByKey($pdo, $pid, 'fan', 'M')['stock_quantity'] === 8);

// ---------- update: unchanged -> no movement ----------
$productModel->updateProduct($pid, $pClean, [
    ['version' => 'fan', 'size' => 'M', 'sku' => 'M1-FAN-M', 'price' => 120.00,
     'stock_quantity' => 8, 'is_active' => 1, 'low_stock_threshold' => 3],
    ['version' => 'fan', 'size' => 'L', 'sku' => 'M1-FAN-L', 'price' => 120.00,
     'stock_quantity' => 0, 'is_active' => 1, 'low_stock_threshold' => 3],
    ['version' => 'pro', 'size' => 'M', 'sku' => 'M1-PRO-M', 'price' => 140.00,
     'stock_quantity' => 5, 'is_active' => 1, 'low_stock_threshold' => 2],
], $adminId);
$m = movementsForVariant($pdo, (int) $fanM['id']);
check('update: unchanged stock -> no new movement', count($m) === 3);

// ---------- update: new variant with initial stock ----------
$productModel->updateProduct($pid, $pClean, [
    ['version' => 'fan', 'size' => 'M', 'sku' => 'M1-FAN-M', 'price' => 120.00,
     'stock_quantity' => 8, 'is_active' => 1, 'low_stock_threshold' => 3],
    ['version' => 'fan', 'size' => 'L', 'sku' => 'M1-FAN-L', 'price' => 120.00,
     'stock_quantity' => 0, 'is_active' => 1, 'low_stock_threshold' => 3],
    ['version' => 'pro', 'size' => 'M', 'sku' => 'M1-PRO-M', 'price' => 140.00,
     'stock_quantity' => 5, 'is_active' => 1, 'low_stock_threshold' => 2],
    ['version' => 'pro', 'size' => 'L', 'sku' => 'M1-PRO-L', 'price' => 140.00,
     'stock_quantity' => 7, 'is_active' => 1, 'low_stock_threshold' => 2],
], $adminId);
$proL = variantByKey($pdo, $pid, 'pro', 'L');
check('new variant created via update', $proL !== null && (int) $proL['stock_quantity'] === 7);
$mL2 = movementsForVariant($pdo, (int) $proL['id']);
check('new variant initial stock movement', count($mL2) === 1
    && (int) $mL2[0]['previous_quantity'] === 0 && (int) $mL2[0]['new_quantity'] === 7
    && $mL2[0]['reason'] === 'Initial stock');

// ---------- multi-variant atomicity ----------
$movBefore = (int) $pdo->query("SELECT COUNT(*) FROM kj_stock_movements WHERE id > {$movBase}")->fetchColumn();
$productModel->updateProduct($pid, $pClean, [
    ['version' => 'fan', 'size' => 'M', 'sku' => 'M1-FAN-M', 'price' => 120.00,
     'stock_quantity' => 12, 'is_active' => 1, 'low_stock_threshold' => 3],
    ['version' => 'fan', 'size' => 'L', 'sku' => 'M1-FAN-L', 'price' => 120.00,
     'stock_quantity' => 0, 'is_active' => 1, 'low_stock_threshold' => 3],
    ['version' => 'pro', 'size' => 'M', 'sku' => 'M1-PRO-M', 'price' => 140.00,
     'stock_quantity' => 2, 'is_active' => 1, 'low_stock_threshold' => 2],
    ['version' => 'pro', 'size' => 'L', 'sku' => 'M1-PRO-L', 'price' => 140.00,
     'stock_quantity' => 9, 'is_active' => 1, 'low_stock_threshold' => 2],
], $adminId);
$movAfter = (int) $pdo->query("SELECT COUNT(*) FROM kj_stock_movements WHERE id > {$movBase}")->fetchColumn();
check('multi-variant update writes one movement per changed variant', $movAfter - $movBefore === 3);
$mPM = movementsForVariant($pdo, (int) $proM['id']);
check('pro-M decrease recorded', end($mPM)['quantity_change'] == -3);
$mPL = movementsForVariant($pdo, (int) $proL['id']);
check('pro-L increase recorded', end($mPL)['quantity_change'] == 2);

// ---------- negative stock rejected at validation ----------
[$vv, $vErrs] = $productModel->validateVariants(
    ['fan-S' => ['price' => '10', 'stock' => '-5', 'sku' => '', 'is_active' => '1']],
    0, 'm1neg'
);
check('negative stock rejected by validation', $vErrs !== []);

// ---------- movement failure rolls back the stock update ----------
$pdo->exec("DROP TRIGGER IF EXISTS m1_test_block_movements");
$triggerSql = "CREATE TRIGGER m1_test_block_movements
    BEFORE INSERT ON kj_stock_movements FOR EACH ROW
    BEGIN
        IF NEW.reason = 'Product form stock update' THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'm1 test: simulated movement failure';
        END IF;
    END";
$triggerCreated = false;
try {
    $pdo->exec($triggerSql);
    $triggerCreated = true;
    $rolledBack = false;
    try {
        $productModel->updateProduct($pid, $pClean, [
            ['version' => 'fan', 'size' => 'M', 'sku' => 'M1-FAN-M', 'price' => 120.00,
             'stock_quantity' => 99, 'is_active' => 1, 'low_stock_threshold' => 3],
            ['version' => 'fan', 'size' => 'L', 'sku' => 'M1-FAN-L', 'price' => 120.00,
             'stock_quantity' => 0, 'is_active' => 1, 'low_stock_threshold' => 3],
            ['version' => 'pro', 'size' => 'M', 'sku' => 'M1-PRO-M', 'price' => 140.00,
             'stock_quantity' => 2, 'is_active' => 1, 'low_stock_threshold' => 2],
            ['version' => 'pro', 'size' => 'L', 'sku' => 'M1-PRO-L', 'price' => 140.00,
             'stock_quantity' => 9, 'is_active' => 1, 'low_stock_threshold' => 2],
        ], $adminId);
    } catch (Throwable $e) {
        $rolledBack = true;
    }
    check('movement failure propagates as exception', $rolledBack);
    $fanMAfter = variantByKey($pdo, $pid, 'fan', 'M');
    check('rollback: stock unchanged after movement failure', (int) $fanMAfter['stock_quantity'] === 12);
    $movCount = (int) $pdo->query("SELECT COUNT(*) FROM kj_stock_movements WHERE variant_id=" . (int) $fanM['id'])->fetchColumn();
    check('rollback: no partial movement rows', $movCount === 4); // create + inc + dec + unchanged-save(3)... recount below
} finally {
    if ($triggerCreated) {
        $pdo->exec("DROP TRIGGER IF EXISTS m1_test_block_movements");
    }
}

// Recount fan-M movements precisely: expected = create(1) + inc(1) + dec(1) + multi(1) = 4
$mCheck = movementsForVariant($pdo, (int) $fanM['id']);
check('fan-M movement history consistent', count($mCheck) === 4
    && (int) end($mCheck)['new_quantity'] === 12);

// Retry without trigger succeeds.
$productModel->updateProduct($pid, $pClean, [
    ['version' => 'fan', 'size' => 'M', 'sku' => 'M1-FAN-M', 'price' => 120.00,
     'stock_quantity' => 30, 'is_active' => 1, 'low_stock_threshold' => 3],
    ['version' => 'fan', 'size' => 'L', 'sku' => 'M1-FAN-L', 'price' => 120.00,
     'stock_quantity' => 0, 'is_active' => 1, 'low_stock_threshold' => 3],
    ['version' => 'pro', 'size' => 'M', 'sku' => 'M1-PRO-M', 'price' => 140.00,
     'stock_quantity' => 2, 'is_active' => 1, 'low_stock_threshold' => 2],
    ['version' => 'pro', 'size' => 'L', 'sku' => 'M1-PRO-L', 'price' => 140.00,
     'stock_quantity' => 9, 'is_active' => 1, 'low_stock_threshold' => 2],
], $adminId);
$mCheck = movementsForVariant($pdo, (int) $fanM['id']);
check('retry after rollback succeeds', count($mCheck) === 5
    && (int) end($mCheck)['new_quantity'] === 30
    && (int) end($mCheck)['quantity_change'] === 18);

// ---------- cleanup ----------
$pdo->exec("DROP TRIGGER IF EXISTS m1_test_block_movements");
$pdo->exec("DELETE FROM kj_products WHERE id IN (" . implode(',', array_map('intval', $productIds)) . ")");
$pdo->exec("DELETE FROM kj_categories WHERE id={$catId}");
$pdo->exec("DELETE FROM kj_users WHERE id={$adminId}");

check('no orphaned movements',
    (int) $pdo->query("SELECT COUNT(*) FROM kj_stock_movements m LEFT JOIN kj_product_variants v ON v.id=m.variant_id WHERE v.id IS NULL")->fetchColumn() === 0);
check('no test residue: products', (int) $pdo->query("SELECT COUNT(*) FROM kj_products WHERE name='M1 Movement Jersey'")->fetchColumn() === 0);
check('no test residue: admin', (int) $pdo->query("SELECT COUNT(*) FROM kj_users WHERE email='{$adminEmail}'")->fetchColumn() === 0);

echo "\n=== PRODUCT STOCK MOVEMENT TESTS: {$pass} passed, {$fail} failed ===\n";
exit($fail === 0 ? 0 : 1);
