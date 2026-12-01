<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

// Paystack Phase 2 tests: kj_paystack_attempts migration, attempt
// creation rules, and PaystackSettlement (shared settlement path).
// CLI only. Paystack verification is fully mocked — no real API
// calls, no real transactions. All fixtures are tagged KJ-P2-* and
// deleted at the end; no real customer data is touched.

require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/services/Paystack.php';
require_once __DIR__ . '/../app/models/AdminOrder.php';
require_once __DIR__ . '/../app/models/PaystackSettlement.php';

$pdo = (new Database())->connect();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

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

// ---------- mock Paystack transport ----------

$verifyMap = [];   // reference => verify data array (or ['__throw'=>true])

$transport = function (string $method, string $url, array $headers, ?string $body) use (&$verifyMap) {
    // Extract reference from /transaction/verify/{ref}
    if (preg_match('#/transaction/verify/(.+)$#', $url, $m)) {
        $ref = rawurldecode($m[1]);
        if (isset($verifyMap[$ref]['__throw'])) {
            throw new PaystackException('cURL error 28');
        }
        $data = $verifyMap[$ref] ?? null;
        if ($data === null) {
            return ['http_code' => 404, 'body' => json_encode([
                'status' => false, 'message' => 'Transaction reference not found',
            ])];
        }
        return ['http_code' => 200, 'body' => json_encode([
            'status' => true, 'message' => 'Verification successful', 'data' => $data,
        ])];
    }
    return ['http_code' => 200, 'body' => '{"status":true,"data":{}}'];
};

$TEST_CONFIG = [
    'secret_key' => 'sk_test_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
    'public_key' => 'pk_test_bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
];

$paystack = new Paystack($transport, $TEST_CONFIG);
$settlement = new PaystackSettlement($pdo, $paystack);
$adminModel = new AdminOrder($pdo);

// ---------- fixtures ----------

$orderIds = [];
$paymentIds = [];

function mkOrderRow(PDO $pdo, string $num, string $payStatus = 'pending'): int
{
    $pdo->prepare("INSERT INTO kj_orders
        (order_number, customer_name, customer_phone, delivery_country,
         delivery_city, delivery_address, currency, subtotal, shipping_fee,
         customization_fee, total_amount, order_status, payment_status)
        VALUES (:n, 'P2 Customer', '0240000000', 'Ghana', 'Accra',
         '1 Test St', 'GHS', 100.00, 0.00, 0.00, 100.00, 'pending', :ps)")
        ->execute(['n' => $num, 'ps' => $payStatus]);
    return (int) $pdo->lastInsertId();
}

function mkPaymentRow(PDO $pdo, int $oid, string $method = 'paystack', string $status = 'pending'): int
{
    $pdo->prepare("INSERT INTO kj_payments
        (order_id, payment_method, amount, currency, payment_status)
        VALUES (:o, :m, 100.00, 'GHS', :s)")
        ->execute(['o' => $oid, 'm' => $method, 's' => $status]);
    return (int) $pdo->lastInsertId();
}

function verifySuccess(string $ref, int $amountPesewas = 10000, string $currency = 'GHS', string $status = 'success'): array
{
    return [
        'id' => 555001,
        'status' => $status,
        'reference' => $ref,
        'amount' => $amountPesewas,
        'currency' => $currency,
        'channel' => 'mobile_money',
        'customer' => ['email' => 'p2@example.com'],
        'paid_at' => '2026-11-30T12:00:00.000Z',
        'gateway_response' => 'Successful',
        'metadata' => [],
    ];
}

function row(PDO $pdo, string $sql): array
{
    return $pdo->query($sql)->fetch() ?: [];
}

function attemptRow(PDO $pdo, int $id): array
{
    return row($pdo, "SELECT * FROM kj_paystack_attempts WHERE id = {$id}");
}
function paymentRow(PDO $pdo, int $id): array
{
    return row($pdo, "SELECT * FROM kj_payments WHERE id = {$id}");
}
function orderRow(PDO $pdo, int $id): array
{
    return row($pdo, "SELECT * FROM kj_orders WHERE id = {$id}");
}
function histCount(PDO $pdo, int $oid): int
{
    return (int) $pdo->query(
        "SELECT COUNT(*) FROM kj_order_status_history WHERE order_id = {$oid}"
    )->fetchColumn();
}

// ---------- 1. migration sanity ----------

$eventsTable = (int) $pdo->query("
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'kj_paystack_attempts'
")->fetchColumn();
check('kj_paystack_attempts exists', $eventsTable === 1);

$uniqRef = (int) $pdo->query("
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'kj_paystack_attempts'
      AND INDEX_NAME = 'uq_kj_paystack_attempts_reference' AND NON_UNIQUE = 0
")->fetchColumn();
check('attempt reference UNIQUE index exists', $uniqRef === 1);

// ---------- 2. createAttempt ----------

$o1 = mkOrderRow($pdo, 'KJ-P2-A1'); $orderIds[] = $o1;
$p1 = mkPaymentRow($pdo, $o1); $paymentIds[] = $p1;

$r = $settlement->createAttempt($p1, 'KJ-P2-REF-1', [
    'access_code' => 'acc_x', 'authorization_url' => 'https://checkout.paystack.com/x',
    'metadata' => ['order_id' => $o1],
]);
check('createAttempt succeeds', $r['success'] === true);
$a1 = (int) $r['attempt_id'];
$att = attemptRow($pdo, $a1);
check('attempt linked to payment+order', (int) $att['payment_id'] === $p1 && (int) $att['order_id'] === $o1);
check('attempt amount derived server-side (100.00 -> 10000)', (int) $att['amount_pesewas'] === 10000);
check('attempt currency GHS', $att['currency'] === 'GHS');
check('attempt starts initialized', $att['status'] === 'initialized');
check('attempt stores access_code', $att['access_code'] === 'acc_x');

// Multiple attempts on one payment.
$r = $settlement->createAttempt($p1, 'KJ-P2-REF-2');
check('second attempt on same payment allowed', $r['success'] === true);
$a2 = (int) $r['attempt_id'];

// Duplicate reference rejected.
$r = $settlement->createAttempt($p1, 'KJ-P2-REF-1');
check('duplicate reference rejected', $r['success'] === false);

// Invalid inputs.
check('empty reference rejected', $settlement->createAttempt($p1, '')['success'] === false);
check('missing payment rejected', $settlement->createAttempt(999999, 'KJ-P2-REF-X')['success'] === false);

// Attempt on already-successful payment rejected.
$oX = mkOrderRow($pdo, 'KJ-P2-A2'); $orderIds[] = $oX;
$pX = mkPaymentRow($pdo, $oX, 'paystack', 'successful'); $paymentIds[] = $pX;
check('attempt on closed payment rejected',
    $settlement->createAttempt($pX, 'KJ-P2-REF-X1')['success'] === false);

// ---------- 3. successful settlement ----------

$o2 = mkOrderRow($pdo, 'KJ-P2-B1'); $orderIds[] = $o2;
$p2 = mkPaymentRow($pdo, $o2); $paymentIds[] = $p2;
$r = $settlement->createAttempt($p2, 'KJ-P2-REF-B1');
$aB = (int) $r['attempt_id'];
$verifyMap['KJ-P2-REF-B1'] = verifySuccess('KJ-P2-REF-B1');

$histBefore = histCount($pdo, $o2);
$r = $settlement->settleByReference('KJ-P2-REF-B1');
check('settle success', $r['success'] === true && $r['already_settled'] === false);
check('settle returns order number', $r['order_number'] === 'KJ-P2-B1');

$att = attemptRow($pdo, $aB);
check('attempt marked successful', $att['status'] === 'successful');
check('attempt provider_reference stored', (string) $att['provider_reference'] === '555001');
check('attempt settled_at set', $att['settled_at'] !== null);

$pay = paymentRow($pdo, $p2);
check('payment marked successful', $pay['payment_status'] === 'successful');
check('payment provider paystack', $pay['payment_provider'] === 'paystack');
check('payment reference stored', $pay['transaction_reference'] === 'KJ-P2-REF-B1');
check('payment paid_at set', $pay['paid_at'] !== null);

$ord = orderRow($pdo, $o2);
check('order payment_status paid', $ord['payment_status'] === 'paid');
check('order status untouched (pending)', $ord['order_status'] === 'pending');
check('history row added', histCount($pdo, $o2) === $histBefore + 1);

// Idempotent replay — no second API write, no extra history.
$verifyMap['KJ-P2-REF-B1'] = ['__throw' => true]; // would fail if called
$r = $settlement->settleByReference('KJ-P2-REF-B1');
check('replay is idempotent success', $r['success'] === true && $r['already_settled'] === true);
check('replay added no history', histCount($pdo, $o2) === $histBefore + 1);

// ---------- 4. non-success verify statuses ----------

// failed
$o3 = mkOrderRow($pdo, 'KJ-P2-C1'); $orderIds[] = $o3;
$p3 = mkPaymentRow($pdo, $o3); $paymentIds[] = $p3;
$r = $settlement->createAttempt($p3, 'KJ-P2-REF-C1'); $aC = (int) $r['attempt_id'];
$verifyMap['KJ-P2-REF-C1'] = verifySuccess('KJ-P2-REF-C1', 10000, 'GHS', 'failed');
$r = $settlement->settleByReference('KJ-P2-REF-C1');
check('failed verify rejected', $r['success'] === false);
check('failed attempt closed', attemptRow($pdo, $aC)['status'] === 'failed');
check('payment still pending after failed verify', paymentRow($pdo, $p3)['payment_status'] === 'pending');
check('order still pending after failed verify', orderRow($pdo, $o3)['payment_status'] === 'pending');

// abandoned
$o4 = mkOrderRow($pdo, 'KJ-P2-C2'); $orderIds[] = $o4;
$p4 = mkPaymentRow($pdo, $o4); $paymentIds[] = $p4;
$r = $settlement->createAttempt($p4, 'KJ-P2-REF-C2'); $aC2 = (int) $r['attempt_id'];
$verifyMap['KJ-P2-REF-C2'] = verifySuccess('KJ-P2-REF-C2', 10000, 'GHS', 'abandoned');
$r = $settlement->settleByReference('KJ-P2-REF-C2');
check('abandoned verify rejected', $r['success'] === false);
check('attempt marked abandoned', attemptRow($pdo, $aC2)['status'] === 'abandoned');
check('payment untouched after abandoned', paymentRow($pdo, $p4)['payment_status'] === 'pending');

// still pending at Paystack — attempt stays open
$o5 = mkOrderRow($pdo, 'KJ-P2-C3'); $orderIds[] = $o5;
$p5 = mkPaymentRow($pdo, $o5); $paymentIds[] = $p5;
$r = $settlement->createAttempt($p5, 'KJ-P2-REF-C3'); $aC3 = (int) $r['attempt_id'];
$verifyMap['KJ-P2-REF-C3'] = verifySuccess('KJ-P2-REF-C3', 10000, 'GHS', 'pending');
$r = $settlement->settleByReference('KJ-P2-REF-C3');
check('pending verify rejected', $r['success'] === false);
check('attempt stays open on pending', attemptRow($pdo, $aC3)['status'] === 'initialized');
check('payment untouched on pending', paymentRow($pdo, $p5)['payment_status'] === 'pending');

// API unreachable — attempt stays open for retry
$o6 = mkOrderRow($pdo, 'KJ-P2-C4'); $orderIds[] = $o6;
$p6 = mkPaymentRow($pdo, $o6); $paymentIds[] = $p6;
$r = $settlement->createAttempt($p6, 'KJ-P2-REF-C4'); $aC4 = (int) $r['attempt_id'];
$verifyMap['KJ-P2-REF-C4'] = ['__throw' => true];
$r = $settlement->settleByReference('KJ-P2-REF-C4');
check('verify API failure handled', $r['success'] === false);
check('attempt stays open on API failure', attemptRow($pdo, $aC4)['status'] === 'initialized');
check('payment untouched on API failure', paymentRow($pdo, $p6)['payment_status'] === 'pending');

// unknown reference
$r = $settlement->settleByReference('KJ-P2-NOPE');
check('unknown reference rejected', $r['success'] === false);

// closed attempt cannot settle again
$r = $settlement->settleByReference('KJ-P2-REF-C1');
check('closed attempt rejected', $r['success'] === false);

// ---------- 5. mismatch rejections ----------

// wrong amount
$o7 = mkOrderRow($pdo, 'KJ-P2-D1'); $orderIds[] = $o7;
$p7 = mkPaymentRow($pdo, $o7); $paymentIds[] = $p7;
$r = $settlement->createAttempt($p7, 'KJ-P2-REF-D1'); $aD = (int) $r['attempt_id'];
$verifyMap['KJ-P2-REF-D1'] = verifySuccess('KJ-P2-REF-D1', 9999); // 99.99 != 100.00
$histB = histCount($pdo, $o7);
$r = $settlement->settleByReference('KJ-P2-REF-D1');
check('wrong amount rejected', $r['success'] === false);
check('wrong-amount payment untouched', paymentRow($pdo, $p7)['payment_status'] === 'pending');
check('wrong-amount order untouched', orderRow($pdo, $o7)['payment_status'] === 'pending');
check('wrong-amount no history', histCount($pdo, $o7) === $histB);

// wrong currency
$o8 = mkOrderRow($pdo, 'KJ-P2-D2'); $orderIds[] = $o8;
$p8 = mkPaymentRow($pdo, $o8); $paymentIds[] = $p8;
$r = $settlement->createAttempt($p8, 'KJ-P2-REF-D2');
$verifyMap['KJ-P2-REF-D2'] = verifySuccess('KJ-P2-REF-D2', 10000, 'USD');
$r = $settlement->settleByReference('KJ-P2-REF-D2');
check('wrong currency rejected', $r['success'] === false);
check('wrong-currency payment untouched', paymentRow($pdo, $p8)['payment_status'] === 'pending');

// wrong reference echoed by Paystack
$o9 = mkOrderRow($pdo, 'KJ-P2-D3'); $orderIds[] = $o9;
$p9 = mkPaymentRow($pdo, $o9); $paymentIds[] = $p9;
$r = $settlement->createAttempt($p9, 'KJ-P2-REF-D3');
$verifyMap['KJ-P2-REF-D3'] = verifySuccess('DIFFERENT-REF', 10000);
$r = $settlement->settleByReference('KJ-P2-REF-D3');
check('reference mismatch rejected', $r['success'] === false);
check('ref-mismatch payment untouched', paymentRow($pdo, $p9)['payment_status'] === 'pending');

// ---------- 6. competing attempts / already-paid ----------

// Two attempts, both "successful" at Paystack — only first settles.
$o10 = mkOrderRow($pdo, 'KJ-P2-E1'); $orderIds[] = $o10;
$p10 = mkPaymentRow($pdo, $o10); $paymentIds[] = $p10;
$r = $settlement->createAttempt($p10, 'KJ-P2-REF-E1'); $aE1 = (int) $r['attempt_id'];
$r = $settlement->createAttempt($p10, 'KJ-P2-REF-E2'); $aE2 = (int) $r['attempt_id'];
$verifyMap['KJ-P2-REF-E1'] = verifySuccess('KJ-P2-REF-E1');
$verifyMap['KJ-P2-REF-E2'] = verifySuccess('KJ-P2-REF-E2');

$r1 = $settlement->settleByReference('KJ-P2-REF-E1');
$r2 = $settlement->settleByReference('KJ-P2-REF-E2');
check('first competing attempt settles', $r1['success'] === true);
check('second competing attempt rejected', $r2['success'] === false);
check('first attempt successful', attemptRow($pdo, $aE1)['status'] === 'successful');
// A verified-successful charge that cannot settle is flagged for
// review — never silently closed as an ordinary failure.
check('second attempt flagged review_required', attemptRow($pdo, $aE2)['status'] === 'review_required');
check('second attempt keeps provider_reference', (string) attemptRow($pdo, $aE2)['provider_reference'] === '555001');
check('payment single successful', paymentRow($pdo, $p10)['payment_status'] === 'successful');
check('order paid once', orderRow($pdo, $o10)['payment_status'] === 'paid');

// Order already paid at order level.
$o11 = mkOrderRow($pdo, 'KJ-P2-E2', 'paid'); $orderIds[] = $o11;
$p11 = mkPaymentRow($pdo, $o11); $paymentIds[] = $p11;
$r = $settlement->createAttempt($p11, 'KJ-P2-REF-E3'); $aE3 = (int) $r['attempt_id'];
$verifyMap['KJ-P2-REF-E3'] = verifySuccess('KJ-P2-REF-E3');
$r = $settlement->settleByReference('KJ-P2-REF-E3');
check('already-paid order rejected', $r['success'] === false);
check('already-paid attempt flagged review_required', attemptRow($pdo, $aE3)['status'] === 'review_required');
check('already-paid payment untouched', paymentRow($pdo, $p11)['payment_status'] === 'pending');

// Cancelled order rejected.
$o12 = mkOrderRow($pdo, 'KJ-P2-E3'); $orderIds[] = $o12;
$pdo->prepare("UPDATE kj_orders SET order_status='cancelled' WHERE id=:i")->execute([':i' => $o12]);
$p12 = mkPaymentRow($pdo, $o12); $paymentIds[] = $p12;
$r = $settlement->createAttempt($p12, 'KJ-P2-REF-E4'); $aE4 = (int) $r['attempt_id'];
$verifyMap['KJ-P2-REF-E4'] = verifySuccess('KJ-P2-REF-E4');
$r = $settlement->settleByReference('KJ-P2-REF-E4');
check('cancelled order rejected', $r['success'] === false);
check('cancelled-order payment untouched', paymentRow($pdo, $p12)['payment_status'] === 'pending');

// Attempt/payment/order association mismatch.
$o13 = mkOrderRow($pdo, 'KJ-P2-E4'); $orderIds[] = $o13;
$p13 = mkPaymentRow($pdo, $o13); $paymentIds[] = $p13;
$o14 = mkOrderRow($pdo, 'KJ-P2-E5'); $orderIds[] = $o14;
$p14 = mkPaymentRow($pdo, $o14); $paymentIds[] = $p14;
$r = $settlement->createAttempt($p13, 'KJ-P2-REF-E5'); $aE5 = (int) $r['attempt_id'];
// Corrupt the association: point the attempt at the other payment.
$pdo->prepare("UPDATE kj_paystack_attempts SET payment_id=:p WHERE id=:a")
    ->execute([':p' => $p14, ':a' => $aE5]);
$verifyMap['KJ-P2-REF-E5'] = verifySuccess('KJ-P2-REF-E5');
$histE = histCount($pdo, $o13) + histCount($pdo, $o14);
$r = $settlement->settleByReference('KJ-P2-REF-E5');
check('association mismatch rejected', $r['success'] === false);
check('mismatch left both payments pending',
    paymentRow($pdo, $p13)['payment_status'] === 'pending'
    && paymentRow($pdo, $p14)['payment_status'] === 'pending');
check('mismatch added no history', histCount($pdo, $o13) + histCount($pdo, $o14) === $histE);

// ---------- 7. transaction rollback ----------

// Force kj_payments UPDATE to fail mid-settlement via a temporary
// trigger; everything must roll back.
$o15 = mkOrderRow($pdo, 'KJ-P2-F1'); $orderIds[] = $o15;
$p15 = mkPaymentRow($pdo, $o15); $paymentIds[] = $p15;
$r = $settlement->createAttempt($p15, 'KJ-P2-REF-F1'); $aF = (int) $r['attempt_id'];
$verifyMap['KJ-P2-REF-F1'] = verifySuccess('KJ-P2-REF-F1');
$histF = histCount($pdo, $o15);

$pdo->exec("
    CREATE TRIGGER trg_p2_fail_payment
    BEFORE UPDATE ON kj_payments
    FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced test failure'
");
$r = $settlement->settleByReference('KJ-P2-REF-F1');
$pdo->exec("DROP TRIGGER IF EXISTS trg_p2_fail_payment");

check('forced failure returns failure', $r['success'] === false);
check('rollback: attempt still initialized', attemptRow($pdo, $aF)['status'] === 'initialized');
check('rollback: payment still pending', paymentRow($pdo, $p15)['payment_status'] === 'pending');
check('rollback: order still pending', orderRow($pdo, $o15)['payment_status'] === 'pending');
check('rollback: no history written', histCount($pdo, $o15) === $histF);

// Settlement succeeds again once the fault is gone (trigger dropped).
$r = $settlement->settleByReference('KJ-P2-REF-F1');
check('settlement recovers after rollback', $r['success'] === true);

// ---------- 8. existing workflows unchanged ----------

// Manual admin verification still works on a non-Paystack payment.
$o16 = mkOrderRow($pdo, 'KJ-P2-G1'); $orderIds[] = $o16;
$p16 = mkPaymentRow($pdo, $o16, 'momo'); $paymentIds[] = $p16;
// Need an admin user for changed_by (FK).
$pdo->prepare("INSERT INTO kj_users (full_name, email, password_hash, role, is_active)
    VALUES ('P2 Admin', 'p2-admin@test.local', :h, 'admin', 1)")
    ->execute(['h' => password_hash('x', PASSWORD_DEFAULT)]);
$adminId = (int) $pdo->lastInsertId();

$r = $adminModel->verifyPayment($o16, $p16, 'MANUAL-REF-1', 'mtn momo', $adminId);
check('manual momo verification still works', $r['success'] === true);
check('manual verification marks order paid', orderRow($pdo, $o16)['payment_status'] === 'paid');

// COD order flow untouched: payment_method enum still accepts it.
$o17 = mkOrderRow($pdo, 'KJ-P2-G2'); $orderIds[] = $o17;
$p17 = mkPaymentRow($pdo, $o17, 'cash_on_delivery'); $paymentIds[] = $p17;
check('COD payment row creatable', paymentRow($pdo, $p17)['payment_method'] === 'cash_on_delivery');

echo "\n=== PAYSTACK PHASE 2 TESTS: {$pass} passed, {$fail} failed ===\n";

// ---------- cleanup (fixture-scoped only) ----------
$inO = implode(',', $orderIds);
$inP = implode(',', $paymentIds);
if ($inO !== '') {
    $pdo->exec("DELETE a FROM kj_paystack_attempts a JOIN kj_payments p ON p.id = a.payment_id WHERE p.order_id IN ({$inO})");
    $pdo->exec("DELETE FROM kj_order_status_history WHERE order_id IN ({$inO})");
    $pdo->exec("DELETE FROM kj_payments WHERE order_id IN ({$inO})");
    $pdo->exec("DELETE FROM kj_orders WHERE id IN ({$inO})");
}
$pdo->exec("DELETE FROM kj_users WHERE email = 'p2-admin@test.local'");

echo "Cleanup done.\n";
exit($fail === 0 ? 0 : 1);
