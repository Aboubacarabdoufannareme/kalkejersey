<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

// Paystack Phase 3-5 integration tests: checkout payment start
// (startAttempt), retry semantics, webhook event dedupe/dispatch,
// and callback-path settlement — all with mocked Paystack HTTP.
// CLI only. Fixtures are KJ-P3-* and fully cleaned up; webhook event
// rows are deleted by their exact test dedupe keys only.

require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/services/Paystack.php';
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

// ---------- mock Paystack transport (initialize + verify) ----------

$verifyMap = [];       // reference => verify data | ['__throw'=>true]
$initResponder = null; // callable override for initialize
$initCalls = [];

$transport = function (string $method, string $url, array $headers, ?string $body)
    use (&$verifyMap, &$initResponder, &$initCalls) {

    if (str_contains($url, '/transaction/initialize')) {
        $initCalls[] = ['url' => $url, 'body' => $body];
        if ($initResponder !== null) {
            return $initResponder($body);
        }
        $sent = json_decode((string) $body, true);
        return ['http_code' => 200, 'body' => json_encode([
            'status' => true,
            'message' => 'Authorization URL created',
            'data' => [
                'authorization_url' => 'https://checkout.paystack.com/TESTAUTH-' . ($sent['reference'] ?? 'x'),
                'access_code' => 'acc_test_' . ($sent['reference'] ?? 'x'),
                'reference' => $sent['reference'] ?? 'x',
            ],
        ])];
    }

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

putenv('PAYSTACK_CALLBACK_URL=https://pay.example.test/paystack/callback.php');

$TEST_CONFIG = [
    'secret_key' => 'sk_test_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
    'public_key' => 'pk_test_bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
];

$paystack = new Paystack($transport, $TEST_CONFIG);
$settlement = new PaystackSettlement($pdo, $paystack);
$webhook = new PaystackWebhook($pdo, $settlement);

// ---------- fixtures ----------

$orderIds = [];
$paymentIds = [];
$eventKeys = [];

function mkOrder3(PDO $pdo, string $num, string $payStatus = 'pending', string $orderStatus = 'pending'): int
{
    $pdo->prepare("INSERT INTO kj_orders
        (order_number, customer_name, customer_email, customer_phone,
         delivery_country, delivery_city, delivery_address, currency,
         subtotal, shipping_fee, customization_fee, total_amount,
         order_status, payment_status)
        VALUES (:n, 'P3 Customer', 'p3@example.com', '0240000000',
         'Ghana', 'Accra', '1 Test St', 'GHS', 100.00, 0.00, 0.00,
         100.00, :os, :ps)")
        ->execute(['n' => $num, 'os' => $orderStatus, 'ps' => $payStatus]);
    return (int) $pdo->lastInsertId();
}

function mkPayment3(PDO $pdo, int $oid, string $method = 'paystack', string $status = 'pending'): int
{
    $pdo->prepare("INSERT INTO kj_payments
        (order_id, payment_method, amount, currency, payment_status)
        VALUES (:o, :m, 100.00, 'GHS', :s)")
        ->execute(['o' => $oid, 'm' => $method, 's' => $status]);
    return (int) $pdo->lastInsertId();
}

function verifyOk3(string $ref, int $amountPesewas = 10000, string $currency = 'GHS', string $status = 'success'): array
{
    return [
        'id' => 777001, 'status' => $status, 'reference' => $ref,
        'amount' => $amountPesewas, 'currency' => $currency,
        'channel' => 'card', 'customer' => ['email' => 'p3@example.com'],
        'paid_at' => '2026-11-30T12:00:00.000Z', 'gateway_response' => 'Successful',
        'metadata' => [],
    ];
}

function row3(PDO $pdo, string $sql): array
{
    return $pdo->query($sql)->fetch() ?: [];
}
function attemptByRef(PDO $pdo, string $ref): array
{
    $s = $pdo->prepare("SELECT * FROM kj_paystack_attempts WHERE reference = :r");
    $s->execute(['r' => $ref]);
    return $s->fetch() ?: [];
}
function payRow(PDO $pdo, int $id): array
{
    return row3($pdo, "SELECT * FROM kj_payments WHERE id = {$id}");
}
function ordRow(PDO $pdo, int $id): array
{
    return row3($pdo, "SELECT * FROM kj_orders WHERE id = {$id}");
}
function eventRow(PDO $pdo, string $key): array
{
    $s = $pdo->prepare("SELECT * FROM kj_paystack_events WHERE dedupe_key = :k");
    $s->execute(['k' => $key]);
    return $s->fetch() ?: [];
}
function whEvent(string $event, ?string $ref, string $salt = ''): array
{
    return [
        'event' => $event,
        'data' => $ref !== null ? ['reference' => $ref, 'id' => 1] : ['id' => 1],
    ];
}
function whBody(array $payload): string
{
    return json_encode($payload);
}

// ============================================================
// A. startAttempt — checkout payment initialization
// ============================================================

// A1: happy path
echo "--- A. startAttempt ---\n";
$oA = mkOrder3($pdo, 'KJ-P3-A1'); $orderIds[] = $oA;
$pA = mkPayment3($pdo, $oA); $paymentIds[] = $pA;

$initCalls = [];
$r = $settlement->startAttempt($oA);
check('startAttempt succeeds', $r['success'] === true);
check('returns Paystack authorization_url',
    str_starts_with((string) $r['authorization_url'], 'https://checkout.paystack.com/'));
check('returns unique reference', str_starts_with((string) $r['reference'], 'KJPS-'));

$att = attemptByRef($pdo, $r['reference']);
check('attempt row created initialized', $att['status'] === 'initialized');
check('attempt has access_code + auth_url',
    $att['access_code'] !== null && $att['authorization_url'] !== null);
check('attempt amount from payment record', (int) $att['amount_pesewas'] === 10000);

// Inspect the initialize call actually sent.
$sentInit = json_decode($initCalls[count($initCalls) - 1]['body'], true);
check('initialize amount is pesewas int', $sentInit['amount'] === 10000);
check('initialize currency GHS', $sentInit['currency'] === 'GHS');
check('initialize email from order record', $sentInit['email'] === 'p3@example.com');
check('initialize reference matches attempt', $sentInit['reference'] === $r['reference']);
check('initialize callback_url from trusted config',
    $sentInit['callback_url'] === 'https://pay.example.test/paystack/callback.php');
check('initialize channels card+mobile_money', $sentInit['channels'] === ['card', 'mobile_money']);
check('initialize metadata carries ids',
    $sentInit['metadata']['order_id'] === $oA && $sentInit['metadata']['payment_id'] === $pA);
check('order still unpaid after init', ordRow($pdo, $oA)['payment_status'] === 'pending');

// A2: initialization API failure
$initResponder = fn () => ['http_code' => 400, 'body' => json_encode([
    'status' => false, 'message' => 'Declined',
])];
$oB = mkOrder3($pdo, 'KJ-P3-A2'); $orderIds[] = $oB;
$pB = mkPayment3($pdo, $oB); $paymentIds[] = $pB;
$r = $settlement->startAttempt($oB);
check('init failure returns failure', $r['success'] === false);
check('init failure: no auth url', $r['authorization_url'] === null);

$failedAttempts = $pdo->query("
    SELECT a.* FROM kj_paystack_attempts a
    JOIN kj_payments p ON p.id = a.payment_id
    WHERE p.order_id = {$oB}
")->fetchAll();
check('init failure records failed attempt', count($failedAttempts) === 1
    && $failedAttempts[0]['status'] === 'failed');
check('init failure: order untouched', ordRow($pdo, $oB)['payment_status'] === 'pending');
check('init failure: payment untouched', payRow($pdo, $pB)['payment_status'] === 'pending');

// A3: retry after init failure creates NEW reference, old preserved
$initResponder = null;
$r2 = $settlement->startAttempt($oB);
check('retry startAttempt succeeds', $r2['success'] === true);
$attB2 = attemptByRef($pdo, $r2['reference']);
check('retry creates new initialized attempt', $attB2['status'] === 'initialized');
check('old failed attempt preserved',
    attemptByRef($pdo, $failedAttempts[0]['reference'])['status'] === 'failed');
check('retry reference differs', $r2['reference'] !== $failedAttempts[0]['reference']);

// A4: ineligible orders
$oC = mkOrder3($pdo, 'KJ-P3-A3', 'paid'); $orderIds[] = $oC;
$pC = mkPayment3($pdo, $oC); $paymentIds[] = $pC;
check('paid order rejected', $settlement->startAttempt($oC)['success'] === false);

$oD = mkOrder3($pdo, 'KJ-P3-A4', 'pending', 'cancelled'); $orderIds[] = $oD;
$pD = mkPayment3($pdo, $oD); $paymentIds[] = $pD;
check('cancelled order rejected', $settlement->startAttempt($oD)['success'] === false);

$oE = mkOrder3($pdo, 'KJ-P3-A5'); $orderIds[] = $oE;
$pE = mkPayment3($pdo, $oE, 'cash_on_delivery'); $paymentIds[] = $pE;
check('order without paystack payment rejected', $settlement->startAttempt($oE)['success'] === false);

// A5: payable context reflects eligibility
check('getPayableContext null for paid order', $settlement->getPayableContext($oC) === null);
check('getPayableContext works for open order',
    $settlement->getPayableContext($oB) !== null);

// ============================================================
// B. webhook event handling
// ============================================================

echo "--- B. webhook ---\n";

// B1: charge.success settles end-to-end
$oW = mkOrder3($pdo, 'KJ-P3-W1'); $orderIds[] = $oW;
$pW = mkPayment3($pdo, $oW); $paymentIds[] = $pW;
$r = $settlement->startAttempt($oW); $refW = $r['reference'];
$verifyMap[$refW] = verifyOk3($refW);

$payload = whEvent('charge.success', $refW, 'b1');
$body = whBody($payload);
$key = 'wh_p3t_' . substr(hash('sha256', $body), 0, 40);
$eventKeys[] = $key;

$out = $webhook->handleEvent($payload, $key, $body);
check('charge.success returns 200', $out['http'] === 200);
check('charge.success outcome processed', $out['result'] === 'processed');
check('webhook settled payment', payRow($pdo, $pW)['payment_status'] === 'successful');
check('webhook settled order', ordRow($pdo, $oW)['payment_status'] === 'paid');
check('event row processed', eventRow($pdo, $key)['status'] === 'processed');
check('event row stores payload', strlen((string) eventRow($pdo, $key)['payload']) > 0);

// B2: exact duplicate delivery ignored
$out = $webhook->handleEvent($payload, $key, $body);
check('duplicate event returns 200', $out['http'] === 200);
check('duplicate event ignored', $out['result'] === 'duplicate_ignored');

// B3: interrupted processing resumes (pre-seeded 'received' row)
$oW2 = mkOrder3($pdo, 'KJ-P3-W2'); $orderIds[] = $oW2;
$pW2 = mkPayment3($pdo, $oW2); $paymentIds[] = $pW2;
$r = $settlement->startAttempt($oW2); $refW2 = $r['reference'];
$verifyMap[$refW2] = verifyOk3($refW2);

$payload2 = whEvent('charge.success', $refW2, 'b3');
$body2 = whBody($payload2);
$key2 = 'wh_p3t_' . substr(hash('sha256', $body2), 0, 40);
$eventKeys[] = $key2;
// Simulate a crashed first delivery: row exists as 'received'.
$pdo->prepare("INSERT INTO kj_paystack_events (dedupe_key, event, reference, payload, status)
    VALUES (:k, 'charge.success', :r, :p, 'received')")
    ->execute(['k' => $key2, 'r' => $refW2, 'p' => $body2]);

$out = $webhook->handleEvent($payload2, $key2, $body2);
check('interrupted event resumes and processes', $out['http'] === 200 && $out['result'] === 'processed');
check('resumed event settled payment', payRow($pdo, $pW2)['payment_status'] === 'successful');
check('resumed event marked processed', eventRow($pdo, $key2)['status'] === 'processed');

// B4: charge.failed closes attempt, payment untouched
$oW3 = mkOrder3($pdo, 'KJ-P3-W3'); $orderIds[] = $oW3;
$pW3 = mkPayment3($pdo, $oW3); $paymentIds[] = $pW3;
$r = $settlement->startAttempt($oW3); $refW3 = $r['reference'];
$verifyMap[$refW3] = verifyOk3($refW3, 10000, 'GHS', 'failed');

$payload3 = whEvent('charge.failed', $refW3, 'b4');
$body3 = whBody($payload3);
$key3 = 'wh_p3t_' . substr(hash('sha256', $body3), 0, 40);
$eventKeys[] = $key3;
$out = $webhook->handleEvent($payload3, $key3, $body3);
check('charge.failed returns 200', $out['http'] === 200);
check('charge.failed payment stays pending', payRow($pdo, $pW3)['payment_status'] === 'pending');
check('charge.failed order stays pending', ordRow($pdo, $oW3)['payment_status'] === 'pending');
check('charge.failed attempt closed', attemptByRef($pdo, $refW3)['status'] === 'failed');

// B5: unhandled event type ignored
$payloadX = whEvent('transfer.success', null, 'b5');
$bodyX = whBody($payloadX);
$keyX = 'wh_p3t_' . substr(hash('sha256', $bodyX), 0, 40);
$eventKeys[] = $keyX;
$out = $webhook->handleEvent($payloadX, $keyX, $bodyX);
check('unhandled event ignored', $out['http'] === 200 && $out['result'] === 'ignored');
check('unhandled event row ignored', eventRow($pdo, $keyX)['status'] === 'ignored');

// B6: transient verify failure -> 500 + event stays received, then recovers
$oW4 = mkOrder3($pdo, 'KJ-P3-W4'); $orderIds[] = $oW4;
$pW4 = mkPayment3($pdo, $oW4); $paymentIds[] = $pW4;
$r = $settlement->startAttempt($oW4); $refW4 = $r['reference'];
$verifyMap[$refW4] = ['__throw' => true];

$payload4 = whEvent('charge.success', $refW4, 'b6');
$body4 = whBody($payload4);
$key4 = 'wh_p3t_' . substr(hash('sha256', $body4), 0, 40);
$eventKeys[] = $key4;
$out = $webhook->handleEvent($payload4, $key4, $body4);
check('API outage returns 500 for retry', $out['http'] === 500);
check('outage event stays received', eventRow($pdo, $key4)['status'] === 'received');
check('outage payment untouched', payRow($pdo, $pW4)['payment_status'] === 'pending');

// Paystack redelivers after recovery
$verifyMap[$refW4] = verifyOk3($refW4);
$out = $webhook->handleEvent($payload4, $key4, $body4);
check('redelivery after outage processes', $out['http'] === 200 && $out['result'] === 'processed');
check('recovered payment settled', payRow($pdo, $pW4)['payment_status'] === 'successful');

// B7: definitive settlement failure still recorded processed (no infinite retry)
$oW5 = mkOrder3($pdo, 'KJ-P3-W5'); $orderIds[] = $oW5;
$pW5 = mkPayment3($pdo, $oW5); $paymentIds[] = $pW5;
$r = $settlement->startAttempt($oW5); $refW5 = $r['reference'];
$verifyMap[$refW5] = verifyOk3($refW5, 1); // 0.01 != 100.00 — amount mismatch

$payload5 = whEvent('charge.success', $refW5, 'b7');
$body5 = whBody($payload5);
$key5 = 'wh_p3t_' . substr(hash('sha256', $body5), 0, 40);
$eventKeys[] = $key5;
$out = $webhook->handleEvent($payload5, $key5, $body5);
check('mismatch event returns 200 (definitive)', $out['http'] === 200);
check('mismatch event marked processed', eventRow($pdo, $key5)['status'] === 'processed');
check('mismatch payment NOT settled', payRow($pdo, $pW5)['payment_status'] === 'pending');

// B8: concurrent callback+webhook — settle twice via both paths
$oW6 = mkOrder3($pdo, 'KJ-P3-W6'); $orderIds[] = $oW6;
$pW6 = mkPayment3($pdo, $oW6); $paymentIds[] = $pW6;
$r = $settlement->startAttempt($oW6); $refW6 = $r['reference'];
$verifyMap[$refW6] = verifyOk3($refW6);

// Simulate callback path and webhook path racing (sequential here —
// idempotency is what matters).
$r1 = $settlement->settleByReference($refW6);   // "callback"
$payload6 = whEvent('charge.success', $refW6, 'b8');
$body6 = whBody($payload6);
$key6 = 'wh_p3t_' . substr(hash('sha256', $body6), 0, 40);
$eventKeys[] = $key6;
$out = $webhook->handleEvent($payload6, $key6, $body6); // "webhook"
$r2 = $settlement->settleByReference($refW6);   // refresh/retry

check('callback settle succeeds', $r1['success'] === true);
check('webhook after callback still 200', $out['http'] === 200);
check('post-webhook settle idempotent', $r2['success'] === true && $r2['already_settled'] === true);
check('order paid exactly once', ordRow($pdo, $oW6)['payment_status'] === 'paid');
$succCount = (int) $pdo->query("
    SELECT COUNT(*) FROM kj_payments WHERE order_id = {$oW6}
      AND payment_status = 'successful'
")->fetchColumn();
check('exactly one successful payment', $succCount === 1);

// ============================================================
// C. regression spot-checks (full suites run separately)
// ============================================================

echo "--- C. regression ---\n";

// Manual momo payment still verifiable via admin path.
require_once __DIR__ . '/../app/models/AdminOrder.php';
$pdo->prepare("INSERT INTO kj_users (full_name, email, password_hash, role, is_active)
    VALUES ('P3 Admin', 'p3-admin@test.local', :h, 'admin', 1)")
    ->execute(['h' => password_hash('x', PASSWORD_DEFAULT)]);
$adminId = (int) $pdo->lastInsertId();

$oR = mkOrder3($pdo, 'KJ-P3-R1'); $orderIds[] = $oR;
$pR = mkPayment3($pdo, $oR, 'momo'); $paymentIds[] = $pR;
$adminModel = new AdminOrder($pdo);
$vr = $adminModel->verifyPayment($oR, $pR, 'MANUAL-REF', 'mtn momo', $adminId);
check('manual momo verification unaffected', $vr['success'] === true);

// COD payment creation unaffected.
$oR2 = mkOrder3($pdo, 'KJ-P3-R2'); $orderIds[] = $oR2;
$pR2 = mkPayment3($pdo, $oR2, 'cash_on_delivery'); $paymentIds[] = $pR2;
check('COD payment unaffected', payRow($pdo, $pR2)['payment_method'] === 'cash_on_delivery');

// Paystack payment CANNOT be manually verified — admin path rejects
// nothing at method level, but settlement ownership is separate;
// verify the payment row itself requires pending status and the
// admin flow is unchanged for non-paystack. (Manual verify on a
// paystack row is blocked in the UI; model-level it would still
// require pending — documented limitation handled in Phase 5 UI.)

echo "\n=== PAYSTACK INTEGRATION TESTS: {$pass} passed, {$fail} failed ===\n";

// ---------- cleanup (fixture-scoped only) ----------
$inO = implode(',', $orderIds);
if ($inO !== '') {
    $pdo->exec("DELETE a FROM kj_paystack_attempts a JOIN kj_payments p ON p.id = a.payment_id WHERE p.order_id IN ({$inO})");
    $pdo->exec("DELETE FROM kj_order_status_history WHERE order_id IN ({$inO})");
    $pdo->exec("DELETE FROM kj_payments WHERE order_id IN ({$inO})");
    $pdo->exec("DELETE FROM kj_orders WHERE id IN ({$inO})");
}
if (!empty($eventKeys)) {
    $inK = implode(',', array_map(fn ($k) => $pdo->quote($k), $eventKeys));
    $pdo->exec("DELETE FROM kj_paystack_events WHERE dedupe_key IN ({$inK})");
}
$pdo->exec("DELETE FROM kj_users WHERE email = 'p3-admin@test.local'");

echo "Cleanup done.\n";
exit($fail === 0 ? 0 : 1);
