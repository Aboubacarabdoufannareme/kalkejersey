<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

// Focused regression test: verifyPayment amount-vs-total validation.
// CLI only; all rows are temporary and deleted at the end.

require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/models/AdminOrder.php';

$pdo = (new Database())->connect();
$model = new AdminOrder($pdo);

$pass = 0;
$fail = 0;

function check(string $label, bool $ok): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "PASS  {$label}\n";
    } else {
        $fail++;
        echo "FAIL  {$label}\n";
    }
}

// ---------- setup ----------
$email = 'pav-admin@test.local';
$slug = 'kj-t-pav-prod';

$pdo->exec("DELETE FROM kj_users WHERE email = '{$email}'");
$pdo->exec("DELETE FROM kj_products WHERE slug = '{$slug}'");

$pdo->prepare("INSERT INTO kj_users (full_name, email, password_hash, role, is_active)
    VALUES ('PAV Admin', '{$email}', :h, 'admin', 1)")
    ->execute(['h' => password_hash('TestPass123!', PASSWORD_DEFAULT)]);
$adminId = (int) $pdo->lastInsertId();

$pdo->prepare("INSERT INTO kj_products (name, slug, is_active) VALUES ('PAV Jersey', '{$slug}', 1)")
    ->execute();
$productId = (int) $pdo->lastInsertId();

$pdo->prepare("INSERT INTO kj_product_variants (product_id, sku, version, size, price, stock_quantity, is_active)
    VALUES (:p, 'KJ-PAV-SKU', 'fan', 'M', 100.00, 50, 1)")
    ->execute(['p' => $productId]);
$variantId = (int) $pdo->lastInsertId();

$orderIds = [];

function mkOrder(PDO $pdo, string $num, float $total, string $ps, ?int $variantId): int
{
    $pdo->prepare("INSERT INTO kj_orders
        (order_number, customer_name, customer_phone, delivery_country, delivery_city, delivery_address,
         currency, subtotal, shipping_fee, customization_fee, total_amount, order_status, payment_status)
        VALUES (:n, 'PAV Customer', '0240000000', 'Ghana', 'Accra', '1 Test St',
         'GHS', :sub, 0.00, 0.00, :tot, 'pending', :ps)")
        ->execute(['n' => $num, 'sub' => $total, 'tot' => $total, 'ps' => $ps]);
    $oid = (int) $pdo->lastInsertId();

    $pdo->prepare("INSERT INTO kj_order_items
        (order_id, variant_id, product_name, quantity, unit_price, customization_fee, line_total)
        VALUES (:o, :v, 'PAV Jersey', 1, :price, 0.00, :price)")
        ->execute(['o' => $oid, 'v' => $variantId, 'price' => $total]);

    return $oid;
}

function mkPayment(PDO $pdo, int $oid, float $amount, string $status = 'pending'): int
{
    $pdo->prepare("INSERT INTO kj_payments
        (order_id, payment_method, amount, currency, payment_status)
        VALUES (:o, 'momo', :a, 'GHS', :s)")
        ->execute(['o' => $oid, 'a' => $amount, 's' => $status]);
    return (int) $pdo->lastInsertId();
}

function payStatus(PDO $pdo, int $pid): string
{
    return (string) $pdo->query("SELECT payment_status FROM kj_payments WHERE id = {$pid}")->fetchColumn();
}

function orderPs(PDO $pdo, int $oid): string
{
    return (string) $pdo->query("SELECT payment_status FROM kj_orders WHERE id = {$oid}")->fetchColumn();
}

function histCount(PDO $pdo, int $oid): int
{
    return (int) $pdo->query("SELECT COUNT(*) FROM kj_order_status_history WHERE order_id = {$oid}")->fetchColumn();
}

// O1: exact match 100.00 == 100.00
$o1 = mkOrder($pdo, 'KJ-PAV-1', 100.00, 'pending', $variantId);
$p1 = mkPayment($pdo, $o1, 100.00);
$orderIds[] = $o1;

// O2: underpayment 50.00 vs 100.00
$o2 = mkOrder($pdo, 'KJ-PAV-2', 100.00, 'pending', $variantId);
$p2 = mkPayment($pdo, $o2, 50.00);
$orderIds[] = $o2;

// O3: overpayment 150.00 vs 100.00
$o3 = mkOrder($pdo, 'KJ-PAV-3', 100.00, 'pending', $variantId);
$p3 = mkPayment($pdo, $o3, 150.00);
$orderIds[] = $o3;

// O4: decimal-precision match 99.99 vs 100.00 (must fail — not a rounding case)
$o4 = mkOrder($pdo, 'KJ-PAV-4', 100.00, 'pending', $variantId);
$p4 = mkPayment($pdo, $o4, 99.99);
$orderIds[] = $o4;

// O5: paid order protection still applies before amount check
$o5 = mkOrder($pdo, 'KJ-PAV-5', 100.00, 'paid', $variantId);
$p5 = mkPayment($pdo, $o5, 100.00);
$orderIds[] = $o5;

echo "Setup done.\n\n";

// ---------- T1: exact match succeeds ----------
$r = $model->verifyPayment($o1, $p1, 'REF-1', 'mtn', $adminId);
check('T1 exact-match verify succeeds', $r['success'] === true);
check('T1 payment successful', payStatus($pdo, $p1) === 'successful');
check('T1 order payment_status paid', orderPs($pdo, $o1) === 'paid');
check('T1 success history written', histCount($pdo, $o1) === 1);

// ---------- T2: underpayment rejected ----------
$r = $model->verifyPayment($o2, $p2, 'REF-2', 'mtn', $adminId);
check('T2 underpayment rejected', $r['success'] === false);
check('T2 rejection mentions amount', str_contains($r['message'], 'amount'));
check('T2 payment stays pending', payStatus($pdo, $p2) === 'pending');
check('T2 order payment_status unchanged', orderPs($pdo, $o2) === 'pending');
check('T2 no history event', histCount($pdo, $o2) === 0);

// ---------- T3: overpayment rejected ----------
$r = $model->verifyPayment($o3, $p3, 'REF-3', 'mtn', $adminId);
check('T3 overpayment rejected', $r['success'] === false);
check('T3 payment stays pending', payStatus($pdo, $p3) === 'pending');
check('T3 order payment_status unchanged', orderPs($pdo, $o3) === 'pending');
check('T3 no history event', histCount($pdo, $o3) === 0);

// ---------- T4: 99.99 vs 100.00 rejected (no rounding tolerance) ----------
$r = $model->verifyPayment($o4, $p4, null, null, $adminId);
check('T4 penny-mismatch rejected', $r['success'] === false);
check('T4 payment stays pending', payStatus($pdo, $p4) === 'pending');

// ---------- T5: paid-order protection precedes amount check ----------
$r = $model->verifyPayment($o5, $p5, 'REF-5', 'mtn', $adminId);
check('T5 paid order verify rejected', $r['success'] === false);
check('T5 rejection is paid-order message', str_contains($r['message'], 'paid'));
check('T5 payment untouched', payStatus($pdo, $p5) === 'pending');
check('T5 order stays paid', orderPs($pdo, $o5) === 'paid');

// ---------- T6: duplicate verify still rejected after success ----------
$r = $model->verifyPayment($o1, $p1, 'REF-1B', 'mtn', $adminId);
check('T6 duplicate verify rejected', $r['success'] === false);
check('T6 payment stays successful', payStatus($pdo, $p1) === 'successful');
check('T6 history still 1 row', histCount($pdo, $o1) === 1);

echo "\n=== PAYMENT AMOUNT TESTS: {$pass} passed, {$fail} failed ===\n";

// ---------- cleanup ----------
$in = implode(',', $orderIds);
$pdo->exec("DELETE h FROM kj_order_status_history h JOIN kj_orders o ON o.id = h.order_id WHERE o.id IN ({$in})");
$pdo->exec("DELETE i FROM kj_order_items i JOIN kj_orders o ON o.id = i.order_id WHERE o.id IN ({$in})");
$pdo->exec("DELETE FROM kj_payments WHERE order_id IN ({$in})");
$pdo->exec("DELETE FROM kj_orders WHERE id IN ({$in})");
$pdo->exec("DELETE FROM kj_product_variants WHERE id = {$variantId}");
$pdo->exec("DELETE FROM kj_products WHERE id = {$productId}");
$pdo->exec("DELETE FROM kj_users WHERE id = {$adminId}");

echo "Cleanup done.\n";
