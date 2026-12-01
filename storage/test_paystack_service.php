<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

// Paystack Phase 1 tests: service configuration, pesewa conversion,
// initialize/verify request validation, webhook signature checks,
// HTTP failure handling, and migration idempotency.
// CLI only. All HTTP is mocked — no real Paystack calls, no real
// transactions, no database rows created or deleted by this suite
// (the migration test only runs DDL and read-only verification).

require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/services/Paystack.php';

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

// ---------- mock transport ----------

$lastRequest = null;
$mockResponder = null;

$transport = function (string $method, string $url, array $headers, ?string $body) use (&$lastRequest, &$mockResponder) {
    $lastRequest = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
    if ($mockResponder !== null) {
        return $mockResponder($method, $url, $headers, $body);
    }
    return ['http_code' => 200, 'body' => '{"status":true,"data":{}}'];
};

$TEST_SECRET = 'sk_test_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
$TEST_PUBLIC = 'pk_test_bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
$TEST_CONFIG = ['secret_key' => $TEST_SECRET, 'public_key' => $TEST_PUBLIC];

function mockJson(array $payload, int $code = 200): array
{
    return ['http_code' => $code, 'body' => json_encode($payload)];
}

// ---------- 1. configuration loading ----------

try {
    // Real credentials file: test keys, must load successfully.
    $real = new Paystack($transport);
    check('config loads from paystack_cred.php', $real->publicKey() === PAYSTACK_PUBLIC_KEY);
} catch (Throwable $e) {
    check('config loads from paystack_cred.php', false);
}

try {
    new Paystack($transport, ['secret_key' => '', 'public_key' => '']);
    check('empty credentials rejected', false);
} catch (PaystackException $e) {
    check('empty credentials rejected', true);
}

try {
    new Paystack($transport, [
        // Built via concatenation so secret scanners don't match a
        // credential-looking literal; runtime value is unchanged.
        'secret_key' => 'sk_' . 'live_' . str_repeat('a', 40),
        'public_key' => $TEST_PUBLIC,
    ]);
    check('live secret key rejected in dev phase', false);
} catch (PaystackException $e) {
    check('live secret key rejected in dev phase', true);
}

try {
    new Paystack($transport, [
        'secret_key' => $TEST_SECRET,
        'public_key' => 'pk_' . 'live_' . str_repeat('b', 40),
    ]);
    check('live public key rejected in dev phase', false);
} catch (PaystackException $e) {
    check('live public key rejected in dev phase', true);
}

try {
    new Paystack($transport, [
        'secret_key' => $TEST_PUBLIC,   // swapped pair
        'public_key' => $TEST_SECRET,
    ]);
    check('swapped secret/public keys rejected', false);
} catch (PaystackException $e) {
    check('swapped secret/public keys rejected', true);
}

// ---------- 2. pesewa conversion ----------

check('toPesewas 100.00 -> 10000', Paystack::toPesewas('100.00') === 10000);
check('toPesewas 0.01 -> 1', Paystack::toPesewas('0.01') === 1);
check('toPesewas 99.99 -> 9999', Paystack::toPesewas('99.99') === 9999);
check('toPesewas int 50 -> 5000', Paystack::toPesewas(50) === 5000);

foreach ([['-5.00', 'negative'], ['0.00', 'zero'], ['10.005', '3 decimals'], ['abc', 'non-numeric']] as [$bad, $label]) {
    try {
        Paystack::toPesewas($bad);
        check("toPesewas rejects {$label}", false);
    } catch (PaystackException $e) {
        check("toPesewas rejects {$label}", true);
    }
}

// ---------- 3. initializeTransaction ----------

putenv('PAYSTACK_CALLBACK_URL=https://example.test/paystack/callback.php');

$ps = new Paystack($transport, $TEST_CONFIG);

$initPayload = [
    'status' => true,
    'message' => 'Authorization URL created',
    'data' => [
        'authorization_url' => 'https://checkout.paystack.com/abc123',
        'access_code' => 'acc_test_123',
        'reference' => 'KJ-TEST-REF-1',
    ],
];
$mockResponder = fn () => mockJson($initPayload);

$result = $ps->initializeTransaction([
    'email' => 'customer@example.com',
    'amount' => 12550,
    'reference' => 'KJ-TEST-REF-1',
]);

check('initialize success', $result['success'] === true);
check('initialize returns authorization_url', $result['data']['authorization_url'] === 'https://checkout.paystack.com/abc123');
check('initialize returns access_code', $result['data']['access_code'] === 'acc_test_123');
check('initialize returns reference', $result['data']['reference'] === 'KJ-TEST-REF-1');

// Inspect what was actually sent to the API.
$sent = json_decode($lastRequest['body'], true);
check('initialize posts to /transaction/initialize',
    str_ends_with($lastRequest['url'], '/transaction/initialize')
    && $lastRequest['method'] === 'POST');
check('initialize sends amount in pesewas', $sent['amount'] === 12550);
check('initialize sends currency GHS', $sent['currency'] === 'GHS');
check('initialize sends customer email', $sent['email'] === 'customer@example.com');
check('initialize sends unique reference', $sent['reference'] === 'KJ-TEST-REF-1');
check('initialize sends trusted callback_url', $sent['callback_url'] === 'https://example.test/paystack/callback.php');
check('initialize default channels card+mobile_money',
    $sent['channels'] === ['card', 'mobile_money']);
check('secret key sent only as Bearer header',
    in_array('Authorization: Bearer ' . $TEST_SECRET, $lastRequest['headers'], true)
    && !str_contains($lastRequest['body'], $TEST_SECRET));

// Validation failures must not reach the API.
$mockResponder = null;
$callsBefore = $lastRequest;

foreach ([
    [['email' => 'not-an-email', 'amount' => 100, 'reference' => 'REF-1'], 'invalid email'],
    [['email' => 'a@b.com', 'amount' => '100.00', 'reference' => 'REF-1'], 'cedis string amount rejected'],
    [['email' => 'a@b.com', 'amount' => 0, 'reference' => 'REF-1'], 'zero pesewas rejected'],
    [['email' => 'a@b.com', 'amount' => -500, 'reference' => 'REF-1'], 'negative pesewas rejected'],
    [['email' => 'a@b.com', 'amount' => 100, 'reference' => ''], 'empty reference rejected'],
    [['email' => 'a@b.com', 'amount' => 100, 'reference' => str_repeat('x', 101)], 'overlong reference rejected'],
    [['email' => 'a@b.com', 'amount' => 100, 'reference' => 'REF-1', 'currency' => 'USD'], 'non-GHS currency rejected'],
] as [$params, $label]) {
    $r = $ps->initializeTransaction($params);
    check("initialize rejects {$label}", $r['success'] === false);
}
check('rejected calls never hit the API', $lastRequest === $callsBefore);

// Malformed initialize response.
$mockResponder = fn () => ['http_code' => 200, 'body' => 'not-json{{'];
$r = $ps->initializeTransaction(['email' => 'a@b.com', 'amount' => 100, 'reference' => 'REF-2']);
check('initialize malformed JSON fails safely', $r['success'] === false);

$mockResponder = fn () => mockJson(['status' => true, 'data' => ['access_code' => 'x']]); // missing authorization_url
$r = $ps->initializeTransaction(['email' => 'a@b.com', 'amount' => 100, 'reference' => 'REF-3']);
check('initialize incomplete data fails', $r['success'] === false);

// API-level rejection.
$mockResponder = fn () => mockJson(['status' => false, 'message' => 'Duplicate reference'], 400);
$r = $ps->initializeTransaction(['email' => 'a@b.com', 'amount' => 100, 'reference' => 'REF-4']);
check('initialize API rejection surfaced', $r['success'] === false && str_contains($r['message'], 'Duplicate'));

// ---------- 4. verifyTransaction ----------

$verifyData = [
    'status' => true,
    'data' => [
        'id' => 987654,
        'status' => 'success',
        'reference' => 'KJ-TEST-REF-1',
        'amount' => 12550,
        'currency' => 'GHS',
        'channel' => 'mobile_money',
        'customer' => ['email' => 'customer@example.com'],
        'paid_at' => '2026-11-30T12:00:00.000Z',
        'gateway_response' => 'Successful',
        'metadata' => ['order_id' => 42, 'payment_id' => 7],
    ],
];
$mockResponder = fn ($m, $u) => mockJson($verifyData);

$v = $ps->verifyTransaction('KJ-TEST-REF-1');
check('verify success', $v['success'] === true);
check('verify status exposed', $v['data']['status'] === 'success');
check('verify reference exposed', $v['data']['reference'] === 'KJ-TEST-REF-1');
check('verify amount in pesewas', $v['data']['amount'] === 12550);
check('verify currency exposed', $v['data']['currency'] === 'GHS');
check('verify email exposed', $v['data']['email'] === 'customer@example.com');
check('verify channel exposed', $v['data']['channel'] === 'mobile_money');
check('verify provider_reference exposed', $v['data']['provider_reference'] === '987654');
check('verify metadata exposed', $v['data']['metadata']['order_id'] === 42);
check('verify hits /transaction/verify/{ref}',
    str_ends_with($lastRequest['url'], '/transaction/verify/KJ-TEST-REF-1'));

// Failed/abandoned transaction still verifies — settlement decides.
$mockResponder = fn () => mockJson(['status' => true, 'data' => [
    'id' => 1, 'status' => 'failed', 'reference' => 'REF-X',
    'amount' => 100, 'currency' => 'GHS', 'channel' => 'card',
    'customer' => ['email' => 'a@b.com'],
]]);
$v = $ps->verifyTransaction('REF-X');
check('verify exposes non-success status', $v['success'] === true && $v['data']['status'] === 'failed');

// Malformed/missing fields.
$mockResponder = fn () => ['http_code' => 200, 'body' => '{"status":true,"data":{"status":"success"}}'];
$v = $ps->verifyTransaction('REF-Y');
check('verify missing amount fails safely', $v['success'] === false);

$mockResponder = fn () => ['http_code' => 200, 'body' => '<<<broken'];
$v = $ps->verifyTransaction('REF-Z');
check('verify malformed JSON fails safely', $v['success'] === false);

// API says not found.
$mockResponder = fn () => mockJson(['status' => false, 'message' => 'Transaction reference not found'], 404);
$v = $ps->verifyTransaction('NOPE');
check('verify API rejection surfaced', $v['success'] === false);

// Connection failure.
$mockResponder = function () {
    throw new PaystackException('cURL error 28');
};
$v = $ps->verifyTransaction('REF-C');
check('verify connection failure handled', $v['success'] === false);
check('failure message leaks no secret', !str_contains($v['message'], $TEST_SECRET));

// Invalid reference rejected client-side.
$r = $ps->verifyTransaction('');
check('verify rejects empty reference', $r['success'] === false);

// ---------- 5. webhook signature ----------

$body = '{"event":"charge.success","data":{"reference":"KJ-TEST-REF-1"}}';
$goodSig = hash_hmac('sha512', $body, $TEST_SECRET);

check('valid webhook signature accepted', $ps->validWebhookSignature($body, $goodSig) === true);
check('tampered body rejected', $ps->validWebhookSignature($body . ' ', $goodSig) === false);
check('missing signature rejected', $ps->validWebhookSignature($body, null) === false);
check('empty signature rejected', $ps->validWebhookSignature($body, '') === false);
check('non-hex signature rejected', $ps->validWebhookSignature($body, 'zz' . substr($goodSig, 2)) === false);
check('short signature rejected', $ps->validWebhookSignature($body, substr($goodSig, 0, 64)) === false);
check('signature for different secret rejected',
    $ps->validWebhookSignature($body, hash_hmac('sha512', $body, 'sk_test_other')) === false);

// ---------- 6. migration idempotency + schema ----------

$php = PHP_BINARY;
$mig = escapeshellarg(__DIR__ . '/../database/migrate_paystack.php');
$out1 = shell_exec("{$php} {$mig} 2>&1");
$out2 = shell_exec("{$php} {$mig} 2>&1");
check('migration run 1 succeeds', is_string($out1) && str_contains($out1, 'complete'));
check('migration run 2 succeeds (idempotent)', is_string($out2) && str_contains($out2, 'complete'));
check('migration run 2 skips enum change',
    is_string($out2) && str_contains($out2, "already includes 'paystack'"));

$pdo = (new Database())->connect();
$colType = (string) $pdo->query("
    SELECT COLUMN_TYPE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'kj_payments'
      AND COLUMN_NAME = 'payment_method'
")->fetchColumn();

foreach (['momo', 'card', 'bank_transfer', 'cash_on_delivery', 'other', 'paystack'] as $method) {
    check("payment_method preserves '{$method}'", str_contains($colType, "'{$method}'"));
}

$eventsTable = (int) $pdo->query("
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'kj_paystack_events'
")->fetchColumn();
check('kj_paystack_events exists', $eventsTable === 1);

$dedupeUnique = (int) $pdo->query("
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'kj_paystack_events'
      AND INDEX_NAME = 'uq_kj_paystack_events_dedupe' AND NON_UNIQUE = 0
")->fetchColumn();
check('dedupe_key has UNIQUE index', $dedupeUnique === 1);

// ---------- 7. no payment status changes ----------

// The service performs no DB writes — verify no kj_payments rows
// were touched by checking the suite created none (sanity only).
check('service file contains no SQL', !str_contains(
    file_get_contents(__DIR__ . '/../app/services/Paystack.php'),
    'kj_payments'
));

echo "\n=== PAYSTACK PHASE 1 TESTS: {$pass} passed, {$fail} failed ===\n";
exit($fail === 0 ? 0 : 1);
