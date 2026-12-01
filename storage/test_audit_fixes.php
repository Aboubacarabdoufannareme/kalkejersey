<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

// Temporary test for post-audit fixes: payment resolution on
// cancellation + cancelled-order payment guards. CLI only.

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
$pdo->exec("DELETE FROM kj_users WHERE email = 'af-admin@test.local'");
$pdo->exec("DELETE FROM kj_products WHERE slug = 'kj-t-af-prod'");

$pdo->prepare("INSERT INTO kj_users (full_name, email, password_hash, role, is_active)
    VALUES ('AF Admin', 'af-admin@test.local', :h, 'admin', 1)")
    ->execute(['h' => password_hash('TestPass123!', PASSWORD_DEFAULT)]);
$adminId = (int) $pdo->lastInsertId();

$pdo->prepare("INSERT INTO kj_products (name, slug, is_active) VALUES ('AF Jersey', 'kj-t-af-prod', 1)")
    ->execute();
$productId = (int) $pdo->lastInsertId();

$pdo->prepare("INSERT INTO kj_product_variants (product_id, sku, version, size, price, stock_quantity, is_active)
    VALUES (:p, 'KJ-AF-SKU', 'fan', 'M', 100.00, 10, 1)")
    ->execute(['p' => $productId]);
$variantId = (int) $pdo->lastInsertId();

$orderIds = [];

function mkOrder(PDO $pdo, string $num, string $os, string $ps, int $qty, ?int $variantId): int
{
    $pdo->prepare("INSERT INTO kj_orders
        (order_number, customer_name, customer_phone, delivery_country, delivery_city, delivery_address,
         currency, subtotal, shipping_fee, customization_fee, total_amount, order_status, payment_status)
        VALUES (:n, 'AF Customer', '0240000000', 'Ghana', 'Accra', '1 Test St',
         'GHS', 100.00, 0.00, 0.00, 100.00, :os, :ps)")
        ->execute(['n' => $num, 'os' => $os, 'ps' => $ps]);
    $oid = (int) $pdo->lastInsertId();

    $pdo->prepare("INSERT INTO kj_order_items
        (order_id, variant_id, product_name, quantity, unit_price, customization_fee, line_total)
        VALUES (:o, :v, 'AF Jersey', :q, 100.00, 0.00, :t)")
        ->execute(['o' => $oid, 'v' => $variantId, 'q' => $qty, 't' => 100.00 * $qty]);

    return $oid;
}

function mkPayment(PDO $pdo, int $oid, string $method, string $status, float $amount = 100.00): int
{
    $pdo->prepare("INSERT INTO kj_payments
        (order_id, payment_method, amount, currency, payment_status)
        VALUES (:o, :m, :a, 'GHS', :s)")
        ->execute(['o' => $oid, 'm' => $method, 'a' => $amount, 's' => $status]);
    return (int) $pdo->lastInsertId();
}

function stockOf(PDO $pdo, int $vid): int
{
    return (int) $pdo->query("SELECT stock_quantity FROM kj_product_variants WHERE id = {$vid}")->fetchColumn();
}

function payStatus(PDO $pdo, int $pid): string
{
    return (string) $pdo->query("SELECT payment_status FROM kj_payments WHERE id = {$pid}")->fetchColumn();
}

function orderStatus(PDO $pdo, int $oid): array
{
    return $pdo->query("SELECT order_status, payment_status FROM kj_orders WHERE id = {$oid}")->fetch();
}

function histCount(PDO $pdo, int $oid): int
{
    return (int) $pdo->query("SELECT COUNT(*) FROM kj_order_status_history WHERE order_id = {$oid}")->fetchColumn();
}

// O1: pending order, pending momo payment, qty 2
$o1 = mkOrder($pdo, 'KJ-AF-1', 'pending', 'pending', 2, $variantId);
$p1 = mkPayment($pdo, $o1, 'momo', 'pending');
$orderIds[] = $o1;

// O2: confirmed, processing bank_transfer payment, qty 1
$o2 = mkOrder($pdo, 'KJ-AF-2', 'confirmed', 'pending', 1, $variantId);
$p2 = mkPayment($pdo, $o2, 'bank_transfer', 'processing');
$orderIds[] = $o2;

// O3: processing, pending momo + processing bank_transfer + failed card, qty 1
$o3 = mkOrder($pdo, 'KJ-AF-3', 'processing', 'pending', 1, $variantId);
$p3a = mkPayment($pdo, $o3, 'momo', 'pending');
$p3b = mkPayment($pdo, $o3, 'bank_transfer', 'processing');
$p3c = mkPayment($pdo, $o3, 'card', 'failed');
$orderIds[] = $o3;

// O4: confirmed, paid order + successful payment -> cancel blocked
$o4 = mkOrder($pdo, 'KJ-AF-4', 'confirmed', 'paid', 1, $variantId);
$p4 = mkPayment($pdo, $o4, 'momo', 'successful');
$orderIds[] = $o4;

// O5: confirmed, payment_status pending but payment successful (inconsistent) -> blocked
$o5 = mkOrder($pdo, 'KJ-AF-5', 'confirmed', 'pending', 1, $variantId);
$p5 = mkPayment($pdo, $o5, 'momo', 'successful');
$orderIds[] = $o5;

// O6: delivered COD, unpaid, pending payment -> verify must still work
$o6 = mkOrder($pdo, 'KJ-AF-6', 'delivered', 'unpaid', 1, $variantId);
$p6 = mkPayment($pdo, $o6, 'cash_on_delivery', 'pending');
$orderIds[] = $o6;

// O7: cancelled order with orphan pending payment -> verify/fail rejected
$o7 = mkOrder($pdo, 'KJ-AF-7', 'cancelled', 'pending', 1, $variantId);
$p7 = mkPayment($pdo, $o7, 'momo', 'pending');
$orderIds[] = $o7;

// O8: pending order for rollback test (bogus admin id -> history FK fails)
$o8 = mkOrder($pdo, 'KJ-AF-8', 'pending', 'pending', 1, $variantId);
$p8 = mkPayment($pdo, $o8, 'momo', 'pending');
$orderIds[] = $o8;

// O9: pending order for concurrency test (two parallel cancels)
$o9 = mkOrder($pdo, 'KJ-AF-9', 'pending', 'pending', 1, $variantId);
$p9 = mkPayment($pdo, $o9, 'momo', 'pending');
$orderIds[] = $o9;

$stockStart = stockOf($pdo, $variantId);
echo "Setup done. Orders: " . implode(',', $orderIds) . " | stock={$stockStart}\n\n";

// ---------- T1: cancel pending order with pending payment ----------
$r = $model->updateStatus($o1, 'cancelled', $adminId, 'Customer request');
check('T1 cancel pending+pending-payment succeeds', $r['success'] === true);
$os1 = orderStatus($pdo, $o1);
check('T1 order cancelled', $os1['order_status'] === 'cancelled');
check('T1 payment pending -> failed', payStatus($pdo, $p1) === 'failed');
check('T1 stock restored +2', stockOf($pdo, $variantId) === $stockStart + 2);
check('T1 two history rows (status + payment)', histCount($pdo, $o1) === 2);
$note = $pdo->query("SELECT notes FROM kj_order_status_history WHERE order_id={$o1} AND new_status='cancelled' AND previous_status='cancelled'")->fetchColumn();
check('T1 payment history names method+reason', str_contains((string) $note, 'momo') && str_contains((string) $note, 'Customer request'));

// ---------- T2: cancel confirmed order with processing payment ----------
$r = $model->updateStatus($o2, 'cancelled', $adminId, 'Duplicate order');
check('T2 cancel confirmed+processing-payment succeeds', $r['success'] === true);
check('T2 processing payment -> failed', payStatus($pdo, $p2) === 'failed');
check('T2 stock +1', stockOf($pdo, $variantId) === $stockStart + 3);

// ---------- T3: cancel with mixed payments ----------
$r = $model->updateStatus($o3, 'cancelled', $adminId, 'Out of stock');
check('T3 cancel multi-payment order succeeds', $r['success'] === true);
check('T3 pending momo -> failed', payStatus($pdo, $p3a) === 'failed');
check('T3 processing bank -> failed', payStatus($pdo, $p3b) === 'failed');
check('T3 already-failed card untouched', payStatus($pdo, $p3c) === 'failed');
$note3 = (string) $pdo->query("SELECT notes FROM kj_order_status_history WHERE order_id={$o3} AND previous_status='cancelled'")->fetchColumn();
check('T3 payment history lists both methods', str_contains($note3, 'momo') && str_contains($note3, 'bank transfer'));
check('T3 stock +1', stockOf($pdo, $variantId) === $stockStart + 4);

// ---------- T4/T5: paid-order cancellation still blocked ----------
$stockBefore = stockOf($pdo, $variantId);
$r = $model->updateStatus($o4, 'cancelled', $adminId, 'Should fail');
check('T4 paid order cancel rejected', $r['success'] === false);
check('T4 order unchanged', orderStatus($pdo, $o4)['order_status'] === 'confirmed');
check('T4 payment stays successful', payStatus($pdo, $p4) === 'successful');
check('T4 stock unchanged', stockOf($pdo, $variantId) === $stockBefore);

$r = $model->updateStatus($o5, 'cancelled', $adminId, 'Should fail');
check('T5 inconsistent-successful cancel rejected', $r['success'] === false);
check('T5 order unchanged', orderStatus($pdo, $o5)['order_status'] === 'confirmed');

// ---------- T6: delivered COD verification still works ----------
$r = $model->verifyPayment($o6, $p6, null, null, $adminId);
check('T6 delivered COD verify succeeds', $r['success'] === true);
$os6 = orderStatus($pdo, $o6);
check('T6 order payment_status paid', $os6['payment_status'] === 'paid');
check('T6 order_status stays delivered', $os6['order_status'] === 'delivered');
check('T6 payment successful', payStatus($pdo, $p6) === 'successful');

// ---------- T7: cancelled order rejects verify + fail ----------
$r = $model->verifyPayment($o7, $p7, 'REF', 'prov', $adminId);
check('T7 verify on cancelled order rejected', $r['success'] === false);
check('T7 payment stays pending', payStatus($pdo, $p7) === 'pending');
$r = $model->failPayment($o7, $p7, 'late failure', $adminId);
check('T7 fail on cancelled order rejected', $r['success'] === false);
check('T7 payment still pending after fail attempt', payStatus($pdo, $p7) === 'pending');

// ---------- T8: rollback — bogus admin id fails history FK ----------
$stockBefore = stockOf($pdo, $variantId);
$r = $model->updateStatus($o8, 'cancelled', 999999, 'Rollback test');
check('T8 cancel with bogus admin fails', $r['success'] === false);
$os8 = orderStatus($pdo, $o8);
check('T8 order still pending', $os8['order_status'] === 'pending');
check('T8 payment still pending (rollback)', payStatus($pdo, $p8) === 'pending');
check('T8 stock unchanged (rollback)', stockOf($pdo, $variantId) === $stockBefore);
check('T8 no history rows', histCount($pdo, $o8) === 0);

// ---------- T9: sequential double-cancel rejected ----------
$r1 = $model->updateStatus($o9, 'cancelled', $adminId, 'First cancel');
$r2 = $model->updateStatus($o9, 'cancelled', $adminId, 'Second cancel');
check('T9 first cancel ok', $r1['success'] === true);
check('T9 second cancel rejected', $r2['success'] === false);
check('T9 payment failed once', payStatus($pdo, $p9) === 'failed');
check('T9 stock restored exactly once', stockOf($pdo, $variantId) === $stockStart + 5);
check('T9 history = 2 rows', histCount($pdo, $o9) === 2);

echo "\n=== MODEL TESTS: {$pass} passed, {$fail} failed ===\n";

// leave ids for worker/HTTP phase
file_put_contents(__DIR__ . '/af_ids.json', json_encode([
    'adminId' => $adminId,
    'orderIds' => $orderIds,
    'o9' => $o9,
    'variantId' => $variantId,
    'stockStart' => $stockStart,
]));

// ---------- cleanup: remove all fixture rows ----------
$afOrders = $pdo->query("SELECT id FROM kj_orders WHERE order_number LIKE 'KJ-AF-%'")->fetchAll(PDO::FETCH_COLUMN);
if ($afOrders) {
    $in = implode(',', array_map('intval', $afOrders));
    $pdo->exec("DELETE FROM kj_order_status_history WHERE order_id IN ({$in})");
    $pdo->exec("DELETE FROM kj_payments WHERE order_id IN ({$in})");
    $pdo->exec("DELETE FROM kj_order_items WHERE order_id IN ({$in})");
    $pdo->exec("DELETE FROM kj_orders WHERE id IN ({$in})");
}
$pdo->exec("DELETE FROM kj_users WHERE email = 'af-admin@test.local'");
$pdo->exec("DELETE FROM kj_products WHERE slug = 'kj-t-af-prod'");
@unlink(__DIR__ . '/af_ids.json');
