<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

// Focused regression test: duplicate transaction-reference protection
// in verifyPayment (pre-check + uq_kj_payments_provider_ref index).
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
$email = 'prf-admin@test.local';
$slug = 'kj-t-prf-prod';

$pdo->exec("DELETE FROM kj_users WHERE email = '{$email}'");
$pdo->exec("DELETE FROM kj_products WHERE slug = '{$slug}'");

$pdo->prepare("INSERT INTO kj_users (full_name, email, password_hash, role, is_active)
    VALUES ('PRF Admin', '{$email}', :h, 'admin', 1)")
    ->execute(['h' => password_hash('TestPass123!', PASSWORD_DEFAULT)]);
$adminId = (int) $pdo->lastInsertId();

$pdo->prepare("INSERT INTO kj_products (name, slug, is_active) VALUES ('PRF Jersey', '{$slug}', 1)")
    ->execute();
$productId = (int) $pdo->lastInsertId();

$pdo->prepare("INSERT INTO kj_product_variants (product_id, sku, version, size, price, stock_quantity, is_active)
    VALUES (:p, 'KJ-PRF-SKU', 'fan', 'M', 100.00, 50, 1)")
    ->execute(['p' => $productId]);
$variantId = (int) $pdo->lastInsertId();

$orderIds = [];

function mkOrder(PDO $pdo, string $num, ?int $variantId): int
{
    $pdo->prepare("INSERT INTO kj_orders
        (order_number, customer_name, customer_phone, delivery_country, delivery_city, delivery_address,
         currency, subtotal, shipping_fee, customization_fee, total_amount, order_status, payment_status)
        VALUES (:n, 'PRF Customer', '0240000000', 'Ghana', 'Accra', '1 Test St',
         'GHS', 100.00, 0.00, 0.00, 100.00, 'pending', 'pending')")
        ->execute(['n' => $num]);
    $oid = (int) $pdo->lastInsertId();

    $pdo->prepare("INSERT INTO kj_order_items
        (order_id, variant_id, product_name, quantity, unit_price, customization_fee, line_total)
        VALUES (:o, :v, 'PRF Jersey', 1, 100.00, 0.00, 100.00)")
        ->execute(['o' => $oid, 'v' => $variantId]);

    return $oid;
}

function mkPayment(PDO $pdo, int $oid): int
{
    $pdo->prepare("INSERT INTO kj_payments
        (order_id, payment_method, amount, currency, payment_status)
        VALUES (:o, 'momo', 100.00, 'GHS', 'pending')")
        ->execute(['o' => $oid]);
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

function pairOf(PDO $pdo, int $pid): array
{
    return $pdo->query("SELECT payment_provider, transaction_reference FROM kj_payments WHERE id = {$pid}")->fetch();
}

// O1: first use of provider+ref (will succeed)
$o1 = mkOrder($pdo, 'KJ-PRF-1', $variantId); $p1 = mkPayment($pdo, $o1); $orderIds[] = $o1;
// O2: duplicate of O1's pair on a different order
$o2 = mkOrder($pdo, 'KJ-PRF-2', $variantId); $p2 = mkPayment($pdo, $o2); $orderIds[] = $o2;
// O3: same order, two payments — second must be rejected after first succeeds
$o3 = mkOrder($pdo, 'KJ-PRF-3', $variantId); $p3a = mkPayment($pdo, $o3); $p3b = mkPayment($pdo, $o3); $orderIds[] = $o3;
// O4: same provider, different reference
$o4 = mkOrder($pdo, 'KJ-PRF-4', $variantId); $p4 = mkPayment($pdo, $o4); $orderIds[] = $o4;
// O5: same reference, different provider
$o5 = mkOrder($pdo, 'KJ-PRF-5', $variantId); $p5 = mkPayment($pdo, $o5); $orderIds[] = $o5;
// O6: whitespace/case normalization
$o6 = mkOrder($pdo, 'KJ-PRF-6', $variantId); $p6 = mkPayment($pdo, $o6); $orderIds[] = $o6;
// O7: empty provider/reference -> NULLs preserved
$o7 = mkOrder($pdo, 'KJ-PRF-7', $variantId); $p7 = mkPayment($pdo, $o7); $orderIds[] = $o7;
// O8/O9: concurrency race on the same pair
$o8 = mkOrder($pdo, 'KJ-PRF-8', $variantId); $p8 = mkPayment($pdo, $o8); $orderIds[] = $o8;
$o9 = mkOrder($pdo, 'KJ-PRF-9', $variantId); $p9 = mkPayment($pdo, $o9); $orderIds[] = $o9;

echo "Setup done.\n\n";

// ---------- T1: cross-order duplicate rejected ----------
$r = $model->verifyPayment($o1, $p1, 'REF-100', 'mtn momo', $adminId);
check('T1 first verify succeeds', $r['success'] === true);

$r = $model->verifyPayment($o2, $p2, 'REF-100', 'mtn momo', $adminId);
check('T1 cross-order duplicate rejected', $r['success'] === false);
check('T1 duplicate message', str_contains($r['message'], 'already been used'));
check('T1 payment stays pending', payStatus($pdo, $p2) === 'pending');
check('T1 order payment_status unchanged', orderPs($pdo, $o2) === 'pending');
check('T1 no history event', histCount($pdo, $o2) === 0);

// ---------- T2: same order, second payment same ref rejected ----------
$r = $model->verifyPayment($o3, $p3a, 'REF-300', 'mtn momo', $adminId);
check('T2 first payment on order succeeds', $r['success'] === true);
$r = $model->verifyPayment($o3, $p3b, 'REF-300', 'mtn momo', $adminId);
check('T2 same-order second payment rejected', $r['success'] === false);
check('T2 second payment stays pending', payStatus($pdo, $p3b) === 'pending');

// ---------- T3: same ref, different provider allowed ----------
$r = $model->verifyPayment($o5, $p5, 'REF-100', 'telecel', $adminId);
check('T3 same ref different provider allowed', $r['success'] === true);

// ---------- T4: different ref, same provider allowed ----------
$r = $model->verifyPayment($o4, $p4, 'REF-400', 'mtn momo', $adminId);
check('T4 different ref same provider allowed', $r['success'] === true);

// ---------- T5: empty provider/reference -> NULLs ----------
$r = $model->verifyPayment($o7, $p7, '', '', $adminId);
check('T5 empty pair verify succeeds', $r['success'] === true);
$pair7 = pairOf($pdo, $p7);
check('T5 provider stays NULL', $pair7['payment_provider'] === null);
check('T5 reference stays NULL', $pair7['transaction_reference'] === null);

// ---------- T6: normalization + case-insensitive collation ----------
$r = $model->verifyPayment($o6, $p6, '  Ref-500  ', '  MTN   MOMO ', $adminId);
check('T6 padded/case input verify succeeds', $r['success'] === true);
$pair6 = pairOf($pdo, $p6);
check('T6 provider normalized lowercase+collapsed', $pair6['payment_provider'] === 'mtn momo');
check('T6 reference trimmed', $pair6['transaction_reference'] === 'Ref-500');

// second order tries case-variant of the SAME pair -> collation rejects
$o10 = mkOrder($pdo, 'KJ-PRF-10', $variantId); $p10 = mkPayment($pdo, $o10); $orderIds[] = $o10;
$r = $model->verifyPayment($o10, $p10, 'ref-500', 'MTN Momo', $adminId);
check('T6 case-variant duplicate rejected', $r['success'] === false);
check('T6 case-variant payment stays pending', payStatus($pdo, $p10) === 'pending');

// ---------- T7: concurrency — two orders, same pair ----------
$php = PHP_BINARY;
$worker = __DIR__ . '/test_ref_worker.php';
$cmd1 = escapeshellarg($php) . ' ' . escapeshellarg($worker)
    . ' ' . $o8 . ' ' . $p8 . ' ' . $adminId . ' "race provider" "RACE-REF-1"';
$cmd2 = escapeshellarg($php) . ' ' . escapeshellarg($worker)
    . ' ' . $o9 . ' ' . $p9 . ' ' . $adminId . ' "race provider" "RACE-REF-1"';

$proc1 = proc_open($cmd1, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes1);
$proc2 = proc_open($cmd2, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2);

$out1 = stream_get_contents($pipes1[1]);
$out2 = stream_get_contents($pipes2[1]);
fclose($pipes1[1]); fclose($pipes1[2]);
fclose($pipes2[1]); fclose($pipes2[2]);
proc_close($proc1); proc_close($proc2);

$wins = substr_count($out1 . $out2, 'SUCCESS');
check('T7 exactly one concurrent verify succeeded', $wins === 1);
$statuses = payStatus($pdo, $p8) . '|' . payStatus($pdo, $p9);
check('T7 one successful one pending', in_array('successful', explode('|', $statuses), true)
    && in_array('pending', explode('|', $statuses), true));

echo "\n=== REF-DUPLICATE TESTS: {$pass} passed, {$fail} failed ===\n";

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
