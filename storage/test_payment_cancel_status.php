<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

// Focused regression test: order-level payment_status consistency on
// cancellation. CLI only; all rows are temporary and deleted at the end.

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
$email = 'pcs-admin@test.local';
$slug = 'kj-t-pcs-prod';

$pdo->exec("DELETE FROM kj_users WHERE email = '{$email}'");
$pdo->exec("DELETE FROM kj_products WHERE slug = '{$slug}'");

$pdo->prepare("INSERT INTO kj_users (full_name, email, password_hash, role, is_active)
    VALUES ('PCS Admin', '{$email}', :h, 'admin', 1)")
    ->execute(['h' => password_hash('TestPass123!', PASSWORD_DEFAULT)]);
$adminId = (int) $pdo->lastInsertId();

$pdo->prepare("INSERT INTO kj_products (name, slug, is_active) VALUES ('PCS Jersey', '{$slug}', 1)")
    ->execute();
$productId = (int) $pdo->lastInsertId();

$pdo->prepare("INSERT INTO kj_product_variants (product_id, sku, version, size, price, stock_quantity, is_active)
    VALUES (:p, 'KJ-PCS-SKU', 'fan', 'M', 100.00, 50, 1)")
    ->execute(['p' => $productId]);
$variantId = (int) $pdo->lastInsertId();

$orderIds = [];

function mkOrder(PDO $pdo, string $num, string $os, string $ps, int $qty, ?int $variantId): int
{
    $pdo->prepare("INSERT INTO kj_orders
        (order_number, customer_name, customer_phone, delivery_country, delivery_city, delivery_address,
         currency, subtotal, shipping_fee, customization_fee, total_amount, order_status, payment_status)
        VALUES (:n, 'PCS Customer', '0240000000', 'Ghana', 'Accra', '1 Test St',
         'GHS', 100.00, 0.00, 0.00, 100.00, :os, :ps)")
        ->execute(['n' => $num, 'os' => $os, 'ps' => $ps]);
    $oid = (int) $pdo->lastInsertId();

    $pdo->prepare("INSERT INTO kj_order_items
        (order_id, variant_id, product_name, quantity, unit_price, customization_fee, line_total)
        VALUES (:o, :v, 'PCS Jersey', :q, 100.00, 0.00, :t)")
        ->execute(['o' => $oid, 'v' => $variantId, 'q' => $qty, 't' => 100.00 * $qty]);

    return $oid;
}

function mkPayment(PDO $pdo, int $oid, string $method, string $status): int
{
    $pdo->prepare("INSERT INTO kj_payments
        (order_id, payment_method, amount, currency, payment_status)
        VALUES (:o, :m, 100.00, 'GHS', :s)")
        ->execute(['o' => $oid, 'm' => $method, 's' => $status]);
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

function orderRow(PDO $pdo, int $oid): array
{
    return $pdo->query("SELECT order_status, payment_status FROM kj_orders WHERE id = {$oid}")->fetch();
}

$stockStart = stockOf($pdo, $variantId);

// O1: pending order, order ps 'pending', one pending momo payment
$o1 = mkOrder($pdo, 'KJ-PCS-1', 'pending', 'pending', 2, $variantId);
$p1 = mkPayment($pdo, $o1, 'momo', 'pending');
$orderIds[] = $o1;

// O2: confirmed, two open payments (pending + processing)
$o2 = mkOrder($pdo, 'KJ-PCS-2', 'confirmed', 'pending', 1, $variantId);
$p2a = mkPayment($pdo, $o2, 'momo', 'pending');
$p2b = mkPayment($pdo, $o2, 'bank_transfer', 'processing');
$orderIds[] = $o2;

// O3: paid order -> cancel must be rejected
$o3 = mkOrder($pdo, 'KJ-PCS-3', 'confirmed', 'paid', 1, $variantId);
$p3 = mkPayment($pdo, $o3, 'momo', 'successful');
$orderIds[] = $o3;

// O4: refunded order -> payment_status must survive cancellation
$o4 = mkOrder($pdo, 'KJ-PCS-4', 'confirmed', 'refunded', 1, $variantId);
$p4 = mkPayment($pdo, $o4, 'momo', 'refunded');
$orderIds[] = $o4;

// O5: rollback test — bogus admin id fails history FK
$o5 = mkOrder($pdo, 'KJ-PCS-5', 'pending', 'pending', 1, $variantId);
$p5 = mkPayment($pdo, $o5, 'momo', 'pending');
$orderIds[] = $o5;

// O6: processing COD order, order ps 'unpaid', pending COD payment
$o6 = mkOrder($pdo, 'KJ-PCS-6', 'processing', 'unpaid', 1, $variantId);
$p6 = mkPayment($pdo, $o6, 'cash_on_delivery', 'pending');
$orderIds[] = $o6;

// O7: paid order with a second still-pending payment -> failPayment
// must not touch order-level 'paid'
$o7 = mkOrder($pdo, 'KJ-PCS-7', 'processing', 'paid', 1, $variantId);
$p7a = mkPayment($pdo, $o7, 'momo', 'successful');
$p7b = mkPayment($pdo, $o7, 'bank_transfer', 'pending');
$orderIds[] = $o7;

echo "Setup done.\n\n";

// ---------- T1: single pending payment ----------
$r = $model->updateStatus($o1, 'cancelled', $adminId, 'Customer request');
check('T1 cancel succeeds', $r['success'] === true);
$os1 = orderRow($pdo, $o1);
check('T1 order cancelled', $os1['order_status'] === 'cancelled');
check('T1 order payment_status -> failed', $os1['payment_status'] === 'failed');
check('T1 payment -> failed', payStatus($pdo, $p1) === 'failed');
check('T1 stock restored +2', stockOf($pdo, $variantId) === $stockStart + 2);

// ---------- T2: multiple open payments ----------
$r = $model->updateStatus($o2, 'cancelled', $adminId, 'Duplicate');
check('T2 cancel succeeds', $r['success'] === true);
$os2 = orderRow($pdo, $o2);
check('T2 order payment_status -> failed', $os2['payment_status'] === 'failed');
check('T2 pending payment -> failed', payStatus($pdo, $p2a) === 'failed');
check('T2 processing payment -> failed', payStatus($pdo, $p2b) === 'failed');
check('T2 stock +1', stockOf($pdo, $variantId) === $stockStart + 3);

// ---------- T3: paid order cannot be cancelled ----------
$stockBefore = stockOf($pdo, $variantId);
$r = $model->updateStatus($o3, 'cancelled', $adminId, 'Should fail');
check('T3 paid cancel rejected', $r['success'] === false);
check('T3 message points to refund workflow',
    str_contains((string) ($r['message'] ?? ''), 'refund'));
$os3 = orderRow($pdo, $o3);
check('T3 order unchanged', $os3['order_status'] === 'confirmed');
check('T3 payment_status stays paid', $os3['payment_status'] === 'paid');
check('T3 payment stays successful', payStatus($pdo, $p3) === 'successful');
check('T3 stock unchanged', stockOf($pdo, $variantId) === $stockBefore);

// ---------- T4: refunded order keeps refunded ----------
$r = $model->updateStatus($o4, 'cancelled', $adminId, 'Refunded order');
check('T4 refunded-order cancel succeeds', $r['success'] === true);
$os4 = orderRow($pdo, $o4);
check('T4 payment_status stays refunded', $os4['payment_status'] === 'refunded');
check('T4 payment row stays refunded', payStatus($pdo, $p4) === 'refunded');

// ---------- T5: rollback on history failure ----------
$stockBefore = stockOf($pdo, $variantId);
$r = $model->updateStatus($o5, 'cancelled', 999999, 'Rollback');
check('T5 cancel with bogus admin fails', $r['success'] === false);
$os5 = orderRow($pdo, $o5);
check('T5 order still pending', $os5['order_status'] === 'pending');
check('T5 payment_status unchanged', $os5['payment_status'] === 'pending');
check('T5 payment still pending', payStatus($pdo, $p5) === 'pending');
check('T5 stock unchanged', stockOf($pdo, $variantId) === $stockBefore);

// ---------- T6: cancelled-order payment actions rejected ----------
$r = $model->verifyPayment($o1, $p1, 'REF', 'prov', $adminId);
check('T6 verify on cancelled order rejected', $r['success'] === false);
$r = $model->failPayment($o1, $p1, 'late', $adminId);
check('T6 fail on cancelled order rejected', $r['success'] === false);
check('T6 payment stays failed', payStatus($pdo, $p1) === 'failed');

// ---------- T7: unpaid COD order -> failed ----------
$r = $model->updateStatus($o6, 'cancelled', $adminId, 'COD cancel');
check('T7 cancel succeeds', $r['success'] === true);
$os6 = orderRow($pdo, $o6);
check('T7 order payment_status -> failed', $os6['payment_status'] === 'failed');
check('T7 COD payment -> failed', payStatus($pdo, $p6) === 'failed');

// ---------- T8: failPayment on paid order keeps 'paid' ----------
$r = $model->failPayment($o7, $p7b, 'Duplicate attempt', $adminId);
check('T8 fail pending payment succeeds', $r['success'] === true);
$os7 = orderRow($pdo, $o7);
check('T8 order payment_status stays paid', $os7['payment_status'] === 'paid');
check('T8 successful payment untouched', payStatus($pdo, $p7a) === 'successful');
check('T8 pending payment -> failed', payStatus($pdo, $p7b) === 'failed');

echo "\n=== PAYMENT-CANCEL STATUS TESTS: {$pass} passed, {$fail} failed ===\n";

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
