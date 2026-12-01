<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

// Paystack audit-remediation tests: server-side manual-verify
// protection, duplicate-success review flagging, and post-settlement
// reconciliation events (disputes / external refunds).
// CLI only. Paystack verification is fully mocked — no real API
// calls, no real transactions. Fixtures are tagged KJ-AF-* and
// deleted at the end; no real customer data is touched.

require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/services/Paystack.php';
require_once __DIR__ . '/../app/models/AdminOrder.php';
require_once __DIR__ . '/../app/models/AdminRefund.php';
require_once __DIR__ . '/../app/models/PaystackSettlement.php';
require_once __DIR__ . '/../app/models/PaystackWebhook.php';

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
$webhook = new PaystackWebhook($pdo, $settlement);
$adminModel = new AdminOrder($pdo);
$refundModel = new AdminRefund($pdo);

// ---------- fixtures ----------

$orderIds = [];
$paymentIds = [];
$eventKeys = [];

function mkOrderRow(PDO $pdo, string $num, string $payStatus = 'pending'): int
{
    $pdo->prepare("INSERT INTO kj_orders
        (order_number, customer_name, customer_phone, delivery_country,
         delivery_city, delivery_address, currency, subtotal, shipping_fee,
         customization_fee, total_amount, order_status, payment_status)
        VALUES (:n, 'AF Customer', '0240000000', 'Ghana', 'Accra',
         '1 Test St', 'GHS', 100.00, 0.00, 0.00, 100.00, 'pending', :ps)")
        ->execute(['n' => $num, 'ps' => $payStatus]);
    return (int) $pdo->lastInsertId();
}

function mkPaymentRow(PDO $pdo, int $oid, string $method = 'paystack', string $status = 'pending', ?string $provider = null): int
{
    $pdo->prepare("INSERT INTO kj_payments
        (order_id, payment_method, amount, currency, payment_status, payment_provider)
        VALUES (:o, :m, 100.00, 'GHS', :s, :pv)")
        ->execute(['o' => $oid, 'm' => $method, 's' => $status, 'pv' => $provider]);
    return (int) $pdo->lastInsertId();
}

function verifySuccess(string $ref, int $id = 777001, int $amountPesewas = 10000, string $currency = 'GHS', string $status = 'success'): array
{
    return [
        'id' => $id,
        'status' => $status,
        'reference' => $ref,
        'amount' => $amountPesewas,
        'currency' => $currency,
        'channel' => 'mobile_money',
        'customer' => ['email' => 'af@example.com'],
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
function histNotes(PDO $pdo, int $oid): array
{
    return $pdo->query(
        "SELECT notes FROM kj_order_status_history WHERE order_id = {$oid}"
    )->fetchAll(PDO::FETCH_COLUMN);
}

// Admin user (changed_by FK).
$pdo->prepare("INSERT INTO kj_users (full_name, email, password_hash, role, is_active)
    VALUES ('AF Admin', 'af-admin@test.local', :h, 'admin', 1)")
    ->execute(['h' => password_hash('x', PASSWORD_DEFAULT)]);
$adminId = (int) $pdo->lastInsertId();

// =====================================================================
// 1. Server-side manual verification protection
//    (crafted-POST equivalent: payment_action.php delegates to these
//     model methods — the enforcement must live here, not the UI)
// =====================================================================

// 1a. Paystack payment cannot be manually verified.
$o1 = mkOrderRow($pdo, 'KJ-AF-M1'); $orderIds[] = $o1;
$p1 = mkPaymentRow($pdo, $o1, 'paystack'); $paymentIds[] = $p1;
$r = $adminModel->verifyPayment($o1, $p1, 'FORGED-REF', 'paystack', $adminId);
check('manual verify of paystack payment rejected', $r['success'] === false);
check('verify rejection message is clear',
    str_contains($r['message'], 'Paystack'));
check('paystack payment still pending after forged verify',
    paymentRow($pdo, $p1)['payment_status'] === 'pending');
check('order still pending after forged verify',
    orderRow($pdo, $o1)['payment_status'] === 'pending');

// 1b. Paystack payment cannot be manually failed either.
$r = $adminModel->failPayment($o1, $p1, 'forged fail', $adminId);
check('manual fail of paystack payment rejected', $r['success'] === false);
check('fail rejection message mentions Paystack',
    str_contains($r['message'], 'Paystack'));
check('paystack payment unchanged after forged fail',
    paymentRow($pdo, $p1)['payment_status'] === 'pending');

// 1c. Provider flag alone also blocks (method not 'paystack').
$o2 = mkOrderRow($pdo, 'KJ-AF-M2'); $orderIds[] = $o2;
$p2 = mkPaymentRow($pdo, $o2, 'other', 'pending', 'paystack'); $paymentIds[] = $p2;
$r = $adminModel->verifyPayment($o2, $p2, null, null, $adminId);
check('provider=paystack blocks verify even with other method', $r['success'] === false);
check('provider-blocked payment still pending',
    paymentRow($pdo, $p2)['payment_status'] === 'pending');

// 1d. Non-Paystack methods still work.
$o3 = mkOrderRow($pdo, 'KJ-AF-M3'); $orderIds[] = $o3;
$p3 = mkPaymentRow($pdo, $o3, 'cash_on_delivery'); $paymentIds[] = $p3;
$r = $adminModel->verifyPayment($o3, $p3, null, 'cash', $adminId);
check('COD manual verification still works', $r['success'] === true);
check('COD order marked paid', orderRow($pdo, $o3)['payment_status'] === 'paid');

$o4 = mkOrderRow($pdo, 'KJ-AF-M4'); $orderIds[] = $o4;
$p4 = mkPaymentRow($pdo, $o4, 'momo'); $paymentIds[] = $p4;
$r = $adminModel->verifyPayment($o4, $p4, 'MM-REF-1', 'mtn momo', $adminId);
check('MoMo manual verification still works', $r['success'] === true);
check('MoMo payment successful', paymentRow($pdo, $p4)['payment_status'] === 'successful');

$o5 = mkOrderRow($pdo, 'KJ-AF-M5'); $orderIds[] = $o5;
$p5 = mkPaymentRow($pdo, $o5, 'bank_transfer'); $paymentIds[] = $p5;
$r = $adminModel->verifyPayment($o5, $p5, 'BT-REF-1', 'ecobank', $adminId);
check('bank-transfer manual verification still works', $r['success'] === true);

// Non-Paystack manual fail still works.
$o6 = mkOrderRow($pdo, 'KJ-AF-M6'); $orderIds[] = $o6;
$p6 = mkPaymentRow($pdo, $o6, 'bank_transfer'); $paymentIds[] = $p6;
$r = $adminModel->failPayment($o6, $p6, 'evidence missing', $adminId);
check('manual fail still works for bank_transfer', $r['success'] === true);
check('failed payment marked failed', paymentRow($pdo, $p6)['payment_status'] === 'failed');

// =====================================================================
// 2. Duplicate successful charges -> review_required
// =====================================================================

$o7 = mkOrderRow($pdo, 'KJ-AF-D1'); $orderIds[] = $o7;
$p7 = mkPaymentRow($pdo, $o7, 'paystack'); $paymentIds[] = $p7;
$r = $settlement->createAttempt($p7, 'KJ-AF-REF-D1'); $aD1 = (int) $r['attempt_id'];
$r = $settlement->createAttempt($p7, 'KJ-AF-REF-D2'); $aD2 = (int) $r['attempt_id'];
$verifyMap['KJ-AF-REF-D1'] = verifySuccess('KJ-AF-REF-D1', 888001);
$verifyMap['KJ-AF-REF-D2'] = verifySuccess('KJ-AF-REF-D2', 888002);

$r1 = $settlement->settleByReference('KJ-AF-REF-D1');
check('first attempt settles normally', $r1['success'] === true);
check('first attempt successful', attemptRow($pdo, $aD1)['status'] === 'successful');
check('order paid once', orderRow($pdo, $o7)['payment_status'] === 'paid');

$histD = histCount($pdo, $o7);
$r2 = $settlement->settleByReference('KJ-AF-REF-D2');
check('second verified-successful attempt rejected', $r2['success'] === false);

$attD2 = attemptRow($pdo, $aD2);
check('second attempt status is review_required', $attD2['status'] === 'review_required');
check('second attempt preserves provider_reference',
    (string) $attD2['provider_reference'] === '888002');
check('second attempt keeps amount_pesewas',
    (int) $attD2['amount_pesewas'] === 10000);
check('second attempt error explains verified-but-unsettled charge',
    str_contains((string) $attD2['error_message'], 'Verified successful charge'));

$payD = paymentRow($pdo, $p7);
check('original payment unchanged (successful)', $payD['payment_status'] === 'successful');
check('original payment keeps first reference',
    $payD['transaction_reference'] === 'KJ-AF-REF-D1');
check('order still paid (not double-paid)', orderRow($pdo, $o7)['payment_status'] === 'paid');
check('no extra history from duplicate rejection', histCount($pdo, $o7) === $histD);

// Repeated callback/webhook processing of the duplicate: no dup records.
$histD2 = histCount($pdo, $o7);
$r3 = $settlement->settleByReference('KJ-AF-REF-D2');
check('repeat settle of review attempt still rejected', $r3['success'] === false);
check('repeat settle keeps review_required', attemptRow($pdo, $aD2)['status'] === 'review_required');
check('repeat settle adds no history', histCount($pdo, $o7) === $histD2);

// =====================================================================
// 3. Reconciliation events (disputes / external refunds)
// =====================================================================

// 3a. charge.dispute.create correlated to the settled attempt.
$payload1 = [
    'event' => 'charge.dispute.create',
    'data' => ['reference' => 'KJ-AF-REF-D1', 'id' => 991],
];
$raw1 = json_encode($payload1);
$histR = histCount($pdo, $o7);
$res = $webhook->handleEvent($payload1, 'wh_af_1', $raw1);
check('dispute.create returns processed', $res['http'] === 200 && $res['result'] === 'processed');
check('dispute.create adds reconciliation alert', histCount($pdo, $o7) === $histR + 1);
$notes = histNotes($pdo, $o7);
check('alert note mentions reconciliation',
    (bool) array_filter($notes, fn ($n) => str_contains($n, 'Paystack reconciliation alert')));
check('alert preserves order paid status', orderRow($pdo, $o7)['payment_status'] === 'paid');
check('alert preserves payment successful', paymentRow($pdo, $p7)['payment_status'] === 'successful');

// 3b. Identical redelivery -> duplicate_ignored, no second alert.
$res = $webhook->handleEvent($payload1, 'wh_af_1', $raw1);
check('duplicate dispute delivery ignored', $res['result'] === 'duplicate_ignored');
check('duplicate delivery adds no alert', histCount($pdo, $o7) === $histR + 1);

// 3c. refund.processed correlated via nested transaction id
//     (Paystack transaction id = stored provider_reference).
$payload2 = [
    'event' => 'refund.processed',
    'data' => ['id' => 551, 'transaction' => ['id' => 888001, 'reference' => 'KJ-AF-REF-D1']],
];
$histR2 = histCount($pdo, $o7);
$res = $webhook->handleEvent($payload2, 'wh_af_2', json_encode($payload2));
check('refund.processed via provider id processed', $res['result'] === 'processed');
check('refund alert added', histCount($pdo, $o7) === $histR2 + 1);

// 3d. charge.dispute.resolve also warns.
$payload3 = [
    'event' => 'charge.dispute.resolve',
    'data' => ['transaction_reference' => 'KJ-AF-REF-D1'],
];
$histR3 = histCount($pdo, $o7);
$res = $webhook->handleEvent($payload3, 'wh_af_3', json_encode($payload3));
check('dispute.resolve processed', $res['result'] === 'processed');
check('resolve alert added', histCount($pdo, $o7) === $histR3 + 1);

// 3e. Uncorrelatable event -> ignored, nothing changes.
$payload4 = [
    'event' => 'charge.dispute.create',
    'data' => ['reference' => 'KJ-AF-NO-SUCH-REF'],
];
$histU = histCount($pdo, $o7);
$res = $webhook->handleEvent($payload4, 'wh_af_4', json_encode($payload4));
check('uncorrelatable dispute ignored', $res['result'] === 'ignored');
check('uncorrelatable event adds no alert', histCount($pdo, $o7) === $histU);
check('uncorrelatable event leaves order paid', orderRow($pdo, $o7)['payment_status'] === 'paid');

// 3f. Reconcile event against an uncollected (initialized) attempt
//     -> ignored. (review_required duplicates DO warn — they are
//     verified collected charges.)
$o8 = mkOrderRow($pdo, 'KJ-AF-R1'); $orderIds[] = $o8;
$p8 = mkPaymentRow($pdo, $o8, 'paystack'); $paymentIds[] = $p8;
$settlement->createAttempt($p8, 'KJ-AF-REF-R1');
$payload5 = [
    'event' => 'refund.processed',
    'data' => ['reference' => 'KJ-AF-REF-R1'],
];
$histU2 = histCount($pdo, $o8);
$res = $webhook->handleEvent($payload5, 'wh_af_5', json_encode($payload5));
check('reconcile on uncollected attempt ignored', $res['result'] === 'ignored');
check('uncollected reconcile adds no alert', histCount($pdo, $o8) === $histU2);

// 3f-bis. Reconcile event against the review_required duplicate
//         attempt -> processed (it is a verified collected charge).
$payload5b = [
    'event' => 'charge.dispute.create',
    'data' => ['reference' => 'KJ-AF-REF-D2'],
];
$histU3 = histCount($pdo, $o7);
$res = $webhook->handleEvent($payload5b, 'wh_af_5b', json_encode($payload5b));
check('reconcile on review_required attempt processed', $res['result'] === 'processed');
check('duplicate-charge dispute adds alert', histCount($pdo, $o7) === $histU3 + 1);

// 3g. Unsupported dispute event -> ignored.
$payload6 = [
    'event' => 'charge.dispute.remind',
    'data' => ['reference' => 'KJ-AF-REF-D1'],
];
$res = $webhook->handleEvent($payload6, 'wh_af_6', json_encode($payload6));
check('unsupported dispute.remind ignored', $res['result'] === 'ignored');

// 3h. Reconcile event with no extractable reference -> ignored.
$payload7 = ['event' => 'refund.processed', 'data' => ['id' => 999]];
$res = $webhook->handleEvent($payload7, 'wh_af_7', json_encode($payload7));
check('reconcile without reference ignored', $res['result'] === 'ignored');

// =====================================================================
// 4. Signature verification still enforced
// =====================================================================

$body = '{"event":"charge.success","data":{}}';
$secret = 'sk_test_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
$goodSig = hash_hmac('sha512', $body, $secret);
check('valid signature accepted', $paystack->validWebhookSignature($body, $goodSig) === true);
check('invalid signature rejected', $paystack->validWebhookSignature($body, str_repeat('a', 128)) === false);
check('missing signature rejected', $paystack->validWebhookSignature($body, null) === false);
check('tampered body rejected', $paystack->validWebhookSignature($body . ' ', $goodSig) === false);

// =====================================================================
// 5. Refund workflow still works on a Paystack-settled payment
// =====================================================================

$r = $refundModel->createRefund($p7, '25.00', 'AF test partial refund', $adminId);
check('internal refund record creatable on paystack payment', $r[0] === true);

// =====================================================================
// 6. review_required ENUM present (migration applied)
// =====================================================================

$colType = (string) $pdo->query("
    SELECT COLUMN_TYPE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'kj_paystack_attempts' AND COLUMN_NAME = 'status'
")->fetchColumn();
check('review_required in status ENUM', str_contains($colType, 'review_required'));

echo "\n=== PAYSTACK AUDIT-FIX TESTS: {$pass} passed, {$fail} failed ===\n";

// ---------- cleanup (fixture-scoped only) ----------
$inO = implode(',', $orderIds);
$inP = implode(',', $paymentIds);
$inK = implode(',', array_map(
    static fn (string $k): string => "'" . $k . "'",
    ['wh_af_1','wh_af_2','wh_af_3','wh_af_4','wh_af_5','wh_af_5b','wh_af_6','wh_af_7']
));
if ($inO !== '') {
    $pdo->exec("DELETE FROM kj_paystack_events WHERE dedupe_key IN ({$inK})");
    $pdo->exec("DELETE FROM kj_refunds WHERE payment_id IN (SELECT id FROM kj_payments WHERE order_id IN ({$inO}))");
    $pdo->exec("DELETE a FROM kj_paystack_attempts a JOIN kj_payments p ON p.id = a.payment_id WHERE p.order_id IN ({$inO})");
    $pdo->exec("DELETE FROM kj_order_status_history WHERE order_id IN ({$inO})");
    $pdo->exec("DELETE FROM kj_payments WHERE order_id IN ({$inO})");
    $pdo->exec("DELETE FROM kj_orders WHERE id IN ({$inO})");
}
$pdo->exec("DELETE FROM kj_users WHERE email = 'af-admin@test.local'");

echo "Cleanup done.\n";
exit($fail === 0 ? 0 : 1);
