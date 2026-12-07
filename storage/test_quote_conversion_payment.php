<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

// Regression tests for audit H2: convertToOrder() must create exactly
// one pending kj_payments row inside the same transaction, so converted
// custom-quote orders can use the normal verify/refund workflows.
// CLI only. Cleans up all test data, including any temporary trigger.

require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/helpers.php';
require_once __DIR__ . '/../app/models/CustomRequest.php';
require_once __DIR__ . '/../app/models/AdminOrder.php';

$pdo = (new Database())->connect();
$model = new CustomRequest($pdo);
$orders = new AdminOrder($pdo);

$pass = 0; $fail = 0;
function check(string $label, bool $ok): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS  {$label}\n"; }
    else { $fail++; echo "FAIL  {$label}\n"; }
}

// ---------- fixtures ----------
$custEmail = 'h2-cust@example.com';
$adminEmail = 'h2-admin@example.com';
$pdo->exec("DELETE FROM kj_users WHERE email IN ('{$custEmail}','{$adminEmail}')");
$pdo->prepare("INSERT INTO kj_users (full_name,email,password_hash,role,is_active) VALUES ('H2 Cust','{$custEmail}',:h,'customer',1)")
    ->execute(['h' => password_hash('TestPass123', PASSWORD_DEFAULT)]);
$custId = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO kj_users (full_name,email,password_hash,role,is_active) VALUES ('H2 Admin','{$adminEmail}',:h,'admin',1)")
    ->execute(['h' => password_hash('TestPass123', PASSWORD_DEFAULT)]);
$adminId = (int) $pdo->lastInsertId();
$orderBase = (int) $pdo->query("SELECT COALESCE(MAX(id),0) FROM kj_orders")->fetchColumn();
$payBase = (int) $pdo->query("SELECT COALESCE(MAX(id),0) FROM kj_payments")->fetchColumn();
$notifBase = (int) $pdo->query("SELECT COALESCE(MAX(id),0) FROM kj_notifications")->fetchColumn();

$reqData = [
    'jersey_type' => 'home', 'team_name' => 'H2 FC',
    'player_name' => 'Test', 'jersey_number' => '10',
    'size' => 'L', 'quantity' => '2',
    'full_name' => 'H2 Cust', 'email' => $custEmail, 'phone' => '0244',
    'instructions' => '',
];

// Helper: create a customer-owned request with an accepted quote.
$made = [];
function makeAcceptedRequest(CustomRequest $m, PDO $pdo, int $custId, int $adminId, array $data, array &$made): int
{
    $r = $m->createRequest($custId, $data);
    if (!$r['success']) { return 0; }
    $id = (int) $pdo->query("SELECT id FROM kj_custom_requests WHERE request_number='{$r['request_number']}'")->fetchColumn();
    $made[] = $id;
    [$ok] = $m->sendQuote($id, 150.0, 'H2 quote', $adminId);
    if (!$ok) { return 0; }
    [$ok] = $m->respondToQuote($id, 'accepted', $custId);
    return $ok ? $id : 0;
}

$delivery = [
    'customer_phone' => '0244', 'country' => 'Ghana',
    'region' => 'Greater Accra', 'city' => 'Accra',
    'address' => '1 Test Street', 'notes' => '',
    'shipping_fee' => 50.0,
];

// ---------- A: successful conversion creates exactly one pending payment ----------
$reqA = makeAcceptedRequest($model, $pdo, $custId, $adminId, $reqData, $made);
check('fixture A: accepted-quote request created', $reqA > 0);

[$okA, $msgA, $orderIdA] = $model->convertToOrder($reqA, $delivery, $adminId);
check('conversion A succeeds', $okA === true && $orderIdA > $orderBase);

$orderA = $pdo->query("SELECT * FROM kj_orders WHERE id={$orderIdA}")->fetch(PDO::FETCH_ASSOC);
check('order A total = 2*150 + 50 = 350', $orderA && (float) $orderA['total_amount'] === 350.0);
check('order A currency GHS / unpaid', $orderA['currency'] === 'GHS' && $orderA['payment_status'] === 'unpaid');

$pays = $pdo->query("SELECT * FROM kj_payments WHERE order_id={$orderIdA}")->fetchAll(PDO::FETCH_ASSOC);
check('exactly one payment for order A', count($pays) === 1);
$p = $pays[0] ?? null;
check('payment A: pending status', $p && $p['payment_status'] === 'pending');
check('payment A: amount == order total', $p && Money::compare($p['amount'], $orderA['total_amount']) === 0);
check('payment A: currency GHS', $p && $p['currency'] === 'GHS');
check('payment A: valid method, no fake reference',
    $p && in_array($p['payment_method'], ['momo', 'card', 'bank_transfer', 'cash_on_delivery', 'other'], true)
    && $p['payment_provider'] === null && $p['transaction_reference'] === null && $p['paid_at'] === null);
check('payment A id > baseline', $p && (int) $p['id'] > $payBase);

// The pending payment must flow through the real verification workflow.
$vRef = 'H2-TEST-REF-' . $orderIdA;
$vRes = $orders->verifyPayment($orderIdA, (int) $p['id'], $vRef, 'testprovider', $adminId);
check('converted order payment verifies via AdminOrder', $vRes['success'] === true);
$payAfter = $pdo->query("SELECT payment_status, transaction_reference FROM kj_payments WHERE id={$p['id']}")->fetch(PDO::FETCH_ASSOC);
check('payment now successful with admin-supplied reference',
    $payAfter['payment_status'] === 'successful' && $payAfter['transaction_reference'] === $vRef);
check('order now paid', $pdo->query("SELECT payment_status FROM kj_orders WHERE id={$orderIdA}")->fetchColumn() === 'paid');

// ---------- B: duplicate conversion rejected, no second payment ----------
[$okB2, $msgB2] = $model->convertToOrder($reqA, $delivery, $adminId);
check('duplicate conversion rejected', $okB2 === false);
check('still exactly one order/payment',
    (int) $pdo->query("SELECT COUNT(*) FROM kj_orders WHERE id > {$orderBase}")->fetchColumn() === 1
    && (int) $pdo->query("SELECT COUNT(*) FROM kj_payments WHERE id > {$payBase}")->fetchColumn() === 1);

// ---------- C: atomic rollback on payment-insert failure ----------
$reqC = makeAcceptedRequest($model, $pdo, $custId, $adminId,
    array_merge($reqData, ['team_name' => 'H2 Rollback FC']), $made);
check('fixture C: accepted-quote request created', $reqC > 0);

// Temporary trigger that fails ONLY 'other'-method payment inserts —
// i.e. only converted custom-quote orders; checkout methods unaffected.
// Dropped in finally so it can never persist.
$triggerSql = "CREATE TRIGGER h2_test_block_other_payment
    BEFORE INSERT ON kj_payments FOR EACH ROW
    BEGIN
        IF NEW.payment_method = 'other' THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'h2 test: simulated payment failure';
        END IF;
    END";
$ordersBefore = (int) $pdo->query("SELECT COUNT(*) FROM kj_orders WHERE id > {$orderBase}")->fetchColumn();
$itemsBefore = (int) $pdo->query("SELECT COUNT(*) FROM kj_order_items i JOIN kj_orders o ON o.id=i.order_id WHERE o.id > {$orderBase}")->fetchColumn();
$histBefore = (int) $pdo->query("SELECT COUNT(*) FROM kj_order_status_history h JOIN kj_orders o ON o.id=h.order_id WHERE o.id > {$orderBase}")->fetchColumn();
$reqCBefore = $pdo->query("SELECT status, converted_order_id FROM kj_custom_requests WHERE id={$reqC}")->fetch(PDO::FETCH_ASSOC);

$triggerCreated = false;
try {
    $pdo->exec("DROP TRIGGER IF EXISTS h2_test_block_other_payment");
    $pdo->exec($triggerSql);
    $triggerCreated = true;

    [$okC, $msgC] = $model->convertToOrder($reqC, $delivery, $adminId);
    check('conversion C fails when payment insert fails', $okC === false);

    $ordersAfter = (int) $pdo->query("SELECT COUNT(*) FROM kj_orders WHERE id > {$orderBase}")->fetchColumn();
    $histAfter = (int) $pdo->query("SELECT COUNT(*) FROM kj_order_status_history h JOIN kj_orders o ON o.id=h.order_id WHERE o.id > {$orderBase}")->fetchColumn();
    $reqCAfter = $pdo->query("SELECT status, converted_order_id FROM kj_custom_requests WHERE id={$reqC}")->fetch(PDO::FETCH_ASSOC);

    check('rollback: no order row remains', $ordersAfter === $ordersBefore);
    check('rollback: no order items remain',
        (int) $pdo->query("SELECT COUNT(*) FROM kj_order_items i JOIN kj_orders o ON o.id=i.order_id WHERE o.id > {$orderBase}")->fetchColumn() === $itemsBefore);
    check('rollback: no status history remains', $histAfter === $histBefore);
    check('rollback: request not converted', $reqCAfter['converted_order_id'] === null
        && $reqCAfter['status'] === $reqCBefore['status']);
    check('rollback: no payment row remains',
        (int) $pdo->query("SELECT COUNT(*) FROM kj_payments WHERE id > {$payBase}")->fetchColumn() === 1); // only order A's
} finally {
    if ($triggerCreated) {
        $pdo->exec("DROP TRIGGER IF EXISTS h2_test_block_other_payment");
    }
}
check('temporary trigger dropped',
    (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='kalkejersey_db' AND TRIGGER_NAME='h2_test_block_other_payment'")->fetchColumn() === 0);

// Later valid attempt succeeds after rollback.
[$okC2, $msgC2, $orderIdC] = $model->convertToOrder($reqC, $delivery, $adminId);
check('conversion C succeeds on retry', $okC2 === true && $orderIdC > $orderBase);
$payC = $pdo->query("SELECT * FROM kj_payments WHERE order_id={$orderIdC}")->fetch(PDO::FETCH_ASSOC);
check('retry created exactly one pending payment',
    $payC !== false
    && (int) $pdo->query("SELECT COUNT(*) FROM kj_payments WHERE order_id={$orderIdC}")->fetchColumn() === 1
    && $payC['payment_status'] === 'pending');

// ---------- D: existing checkout-style payment insert unaffected ----------
// A normal (non-'other') pending payment insert must still work while
// converted-order payments use 'other'.
$pdo->prepare("INSERT INTO kj_payments (order_id, payment_method, amount, currency, payment_status)
    VALUES (:oid, 'momo', 1.00, 'GHS', 'pending')")->execute([':oid' => $orderIdC]);
check('checkout-style payment insert unaffected',
    (int) $pdo->query("SELECT COUNT(*) FROM kj_payments WHERE order_id={$orderIdC} AND payment_method='momo'")->fetchColumn() === 1);
// Remove the extra test payment so order C keeps exactly its converted payment.
$pdo->exec("DELETE FROM kj_payments WHERE order_id={$orderIdC} AND payment_method='momo'");

// ---------- cleanup ----------
// Scoped to this suite's fixtures only. Notifications use SET NULL
// order FKs, so remove fixture-linked rows before the orders.
$reqIdsIn = implode(',', array_map('intval', $made));
$reqNums = $pdo->query("SELECT request_number FROM kj_custom_requests WHERE id IN ({$reqIdsIn})")->fetchAll(PDO::FETCH_COLUMN);
$testOrderIds = array_values(array_filter([$orderIdA ?? 0, $orderIdC ?? 0]));
$notifConds = [];
foreach ($reqNums as $rn) { $notifConds[] = "message LIKE '%{$rn}%'"; }
if ($testOrderIds) { $notifConds[] = "order_id IN (" . implode(',', $testOrderIds) . ")"; }
if ($notifConds) {
    $pdo->exec("DELETE FROM kj_notifications WHERE id > {$notifBase} AND (" . implode(' OR ', $notifConds) . ")");
}
if ($testOrderIds) {
    $pdo->exec("DELETE FROM kj_orders WHERE id IN (" . implode(',', $testOrderIds) . ")"); // cascades items/history/payments
}
$pdo->exec("DELETE FROM kj_custom_requests WHERE id IN ({$reqIdsIn})");
$pdo->exec("DELETE FROM kj_users WHERE id IN ({$custId},{$adminId})");

// Residue guard — fixture-scoped, not whole-table.
$inO = $testOrderIds ? implode(',', $testOrderIds) : '0';
check('no test residue: orders', (int) $pdo->query("SELECT COUNT(*) FROM kj_orders WHERE id IN ({$inO})")->fetchColumn() === 0);
check('no test residue: payments', (int) $pdo->query("SELECT COUNT(*) FROM kj_payments WHERE order_id IN ({$inO})")->fetchColumn() === 0);
check('no test residue: users', (int) $pdo->query("SELECT COUNT(*) FROM kj_users WHERE email IN ('{$custEmail}','{$adminEmail}')")->fetchColumn() === 0);

echo "\n=== QUOTE CONVERSION PAYMENT TESTS: {$pass} passed, {$fail} failed ===\n";
exit($fail === 0 ? 0 : 1);
