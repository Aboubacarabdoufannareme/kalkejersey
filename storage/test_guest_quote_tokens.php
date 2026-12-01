<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

// Tests for the guest quotation-response token workflow (audit M2).
// Covers token issuance, hash-only storage, expiry, single-use,
// cross-request isolation, atomic response, CSRF, and preservation of
// the authenticated-customer flow. CLI only. Cleans up all fixtures.

require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/helpers.php';
require_once __DIR__ . '/../app/models/CustomRequest.php';

$pdo = (new Database())->connect();
$model = new CustomRequest($pdo);

$pass = 0; $fail = 0;
function check(string $label, bool $ok): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS  {$label}\n"; }
    else { $fail++; echo "FAIL  {$label}\n"; }
}

// ---------- fixtures ----------
$custEmail = 'gt-cust@example.com';
$adminEmail = 'gt-admin@example.com';
$pdo->exec("DELETE FROM kj_users WHERE email IN ('{$custEmail}','{$adminEmail}')");
$pdo->prepare("INSERT INTO kj_users (full_name,email,password_hash,role,is_active) VALUES ('GT Cust','{$custEmail}',:h,'customer',1)")
    ->execute(['h' => password_hash('TestPass123', PASSWORD_DEFAULT)]);
$custId = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO kj_users (full_name,email,password_hash,role,is_active) VALUES ('GT Admin','{$adminEmail}',:h,'admin',1)")
    ->execute(['h' => password_hash('TestPass123', PASSWORD_DEFAULT)]);
$adminId = (int) $pdo->lastInsertId();
$orderBase = (int) $pdo->query("SELECT COALESCE(MAX(id),0) FROM kj_orders")->fetchColumn();
$notifBase = (int) $pdo->query("SELECT COALESCE(MAX(id),0) FROM kj_notifications")->fetchColumn();
$tokBase = (int) $pdo->query("SELECT COALESCE(MAX(id),0) FROM kj_quote_guest_tokens")->fetchColumn();
$madeReqs = [];
// Orders this suite can create are always tied to its fixture emails.
$orderEmailScope = "customer_email IN ('gt-guest@example.com','{$custEmail}')";

$reqData = [
    'jersey_type' => 'home', 'team_name' => 'GT FC',
    'player_name' => 'Test', 'jersey_number' => '10',
    'size' => 'M', 'quantity' => '1',
    'full_name' => 'GT Person', 'email' => 'gt-guest@example.com', 'phone' => '0244',
    'instructions' => '',
];
function makeGuestWithQuote(CustomRequest $m, PDO $pdo, int $adminId, array $data, array &$made): array
{
    $r = $m->createRequest(null, $data);
    $id = (int) $pdo->query("SELECT id FROM kj_custom_requests WHERE request_number='{$r['request_number']}'")->fetchColumn();
    $made[] = $id;
    [$ok, $msg, $qid] = $m->sendQuote($id, 200.0, 'GT quote', $adminId);
    return ['request_id' => $id, 'quote_id' => $qid, 'send_ok' => $ok];
}

// ---------- HTTP helpers ----------
$BASE = 'http://localhost/kalkejersey/public';
function http(string $method, string $url, ?array $post, string $jar): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 20,
    ]);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post ?? []));
    }
    $raw = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    return ['code' => $code, 'head' => substr((string) $raw, 0, $hs), 'body' => substr((string) $raw, $hs)];
}
function csrfOf(string $html): string
{
    return preg_match('/name="csrf_token" value="([a-f0-9]+)"/', $html, $m) ? $m[1] : '';
}
function locOf(array $r): string
{
    return preg_match('/^Location:\s*(\S+)/mi', $r['head'], $m) ? trim($m[1]) : '';
}

// ---------- token generation & storage ----------
$g1 = makeGuestWithQuote($model, $pdo, $adminId, $reqData, $madeReqs);
check('guest fixture with quote created', $g1['send_ok'] === true && $g1['quote_id'] > 0);

$token1 = $model->issueGuestResponseToken($g1['request_id']);
check('token issued for guest request', is_string($token1) && strlen($token1) === 64);
check('token is hex', $token1 !== null && preg_match('/^[a-f0-9]{64}$/', $token1) === 1);

$row = $pdo->query("SELECT * FROM kj_quote_guest_tokens WHERE request_id={$g1['request_id']}")->fetch(PDO::FETCH_ASSOC);
check('only hash stored, not raw token', $row !== false
    && $row['token_hash'] === hash('sha256', $token1)
    && $row['token_hash'] !== $token1
    && strpos(json_encode($row), $token1) === false);
check('token bound to correct quote+request', (int) $row['quote_id'] === $g1['quote_id']
    && (int) $row['request_id'] === $g1['request_id']);
check('token has expiry ~7 days', strtotime((string) $row['expires_at']) > time() + 6 * 86400);

// Re-issuing revokes the previous token.
$token1b = $model->issueGuestResponseToken($g1['request_id']);
check('re-issue returns new token', is_string($token1b) && $token1b !== $token1);
$tokCount = (int) $pdo->query("SELECT COUNT(*) FROM kj_quote_guest_tokens WHERE request_id={$g1['request_id']}")->fetchColumn();
check('old token revoked on re-issue', $tokCount === 1);
check('old token now invalid', $model->getGuestQuoteState($token1)['state'] === 'invalid');
check('new token pending', $model->getGuestQuoteState($token1b)['state'] === 'pending');
$token1 = $token1b;

// No token for authenticated requests.
$rC = $model->createRequest($custId, array_merge($reqData, ['email' => $custEmail, 'team_name' => 'GT Cust FC']));
$custReqId = (int) $pdo->query("SELECT id FROM kj_custom_requests WHERE request_number='{$rC['request_number']}'")->fetchColumn();
$madeReqs[] = $custReqId;
$model->sendQuote($custReqId, 100.0, 'cust quote', $adminId);
check('no token issued for customer request', $model->issueGuestResponseToken($custReqId) === null
    && (int) $pdo->query("SELECT COUNT(*) FROM kj_quote_guest_tokens WHERE request_id={$custReqId}")->fetchColumn() === 0);

// ---------- invalid token ----------
check('invalid token rejected', $model->getGuestQuoteState(str_repeat('a', 64))['state'] === 'invalid');
check('malformed token rejected', $model->getGuestQuoteState('not-a-token')['state'] === 'invalid');
[$okBad, $msgBad] = $model->respondToGuestQuote(str_repeat('b', 64), 'accepted');
check('respond with invalid token fails', $okBad === false);

// ---------- guest accept via model ----------
[$okA, $msgA] = $model->respondToGuestQuote($token1, 'accepted');
check('guest accept succeeds', $okA === true);
$g1row = $pdo->query("SELECT status FROM kj_custom_requests WHERE id={$g1['request_id']}")->fetch(PDO::FETCH_ASSOC);
check('request status quoted after accept', $g1row['status'] === 'quoted');
$q1 = $pdo->query("SELECT status, responded_at FROM kj_custom_request_quotes WHERE id={$g1['quote_id']}")->fetch(PDO::FETCH_ASSOC);
check('quote marked accepted', $q1['status'] === 'accepted' && $q1['responded_at'] !== null);
check('token consumed (used_at set)', $pdo->query("SELECT used_at FROM kj_quote_guest_tokens WHERE request_id={$g1['request_id']}")->fetchColumn() !== null);
check('state shows answered', $model->getGuestQuoteState($token1)['state'] === 'answered');

// Replay rejected.
[$okReplay, $msgReplay] = $model->respondToGuestQuote($token1, 'rejected');
check('replay rejected', $okReplay === false && str_contains($msgReplay, 'already'));
$q1b = $pdo->query("SELECT status FROM kj_custom_request_quotes WHERE id={$g1['quote_id']}")->fetchColumn();
check('replay did not flip response', $q1b === 'accepted');

// ---------- guest reject via model ----------
$g2 = makeGuestWithQuote($model, $pdo, $adminId,
    array_merge($reqData, ['team_name' => 'GT Reject FC']), $madeReqs);
$token2 = $model->issueGuestResponseToken($g2['request_id']);
[$okR, $msgR] = $model->respondToGuestQuote($token2, 'rejected');
check('guest reject succeeds', $okR === true);
check('request contacted after reject',
    $pdo->query("SELECT status FROM kj_custom_requests WHERE id={$g2['request_id']}")->fetchColumn() === 'contacted');
check('no order created by reject',
    (int) $pdo->query("SELECT COUNT(*) FROM kj_orders WHERE {$orderEmailScope}")->fetchColumn() === 0);

// ---------- token cannot cross requests ----------
$g3 = makeGuestWithQuote($model, $pdo, $adminId,
    array_merge($reqData, ['team_name' => 'GT Other FC']), $madeReqs);
$token3 = $model->issueGuestResponseToken($g3['request_id']);
// token3 belongs to g3; try responding — should work on g3 only.
$state3 = $model->getGuestQuoteState($token3);
check('token resolves to its own request', $state3['request']['id'] === $g3['request_id']
    && $state3['quote']['id'] === $g3['quote_id']);
// A token for g3 cannot mark g2's quote: respondToGuestQuote only knows the token.
[$okX] = $model->respondToGuestQuote($token3, 'accepted');
check('cross-request impossible by construction', $okX === true
    && $pdo->query("SELECT status FROM kj_custom_request_quotes WHERE id={$g2['quote_id']}")->fetchColumn() === 'rejected'
    && $pdo->query("SELECT status FROM kj_custom_request_quotes WHERE id={$g3['quote_id']}")->fetchColumn() === 'accepted');

// ---------- quote replacement invalidates old token ----------
$g4 = makeGuestWithQuote($model, $pdo, $adminId,
    array_merge($reqData, ['team_name' => 'GT Supersede FC']), $madeReqs);
$token4a = $model->issueGuestResponseToken($g4['request_id']);
// Admin sends a NEW quotation -> old quote superseded, token revoked.
[$okQ2, $msgQ2, $qid4b] = $model->sendQuote($g4['request_id'], 250.0, 'revised', $adminId);
check('re-quote sent', $okQ2 === true && $qid4b !== $g4['quote_id']);
check('old quote superseded', $pdo->query("SELECT status FROM kj_custom_request_quotes WHERE id={$g4['quote_id']}")->fetchColumn() === 'superseded');
check('old token row deleted on supersede',
    (int) $pdo->query("SELECT COUNT(*) FROM kj_quote_guest_tokens t JOIN kj_custom_request_quotes q ON q.id=t.quote_id WHERE q.id={$g4['quote_id']}")->fetchColumn() === 0);
check('old token invalid', $model->getGuestQuoteState($token4a)['state'] === 'invalid');
$token4b = $model->issueGuestResponseToken($g4['request_id']);
check('new token for new quote', $model->getGuestQuoteState($token4b)['state'] === 'pending'
    && $model->getGuestQuoteState($token4b)['quote']['id'] === $qid4b);

// ---------- expiry ----------
$pdo->exec("UPDATE kj_quote_guest_tokens SET expires_at = DATE_SUB(NOW(), INTERVAL 1 HOUR)
            WHERE request_id={$g4['request_id']}");
check('expired token state', $model->getGuestQuoteState($token4b)['state'] === 'expired');
[$okE, $msgE] = $model->respondToGuestQuote($token4b, 'accepted');
check('expired token cannot respond', $okE === false && str_contains($msgE, 'expired'));
$pdo->exec("UPDATE kj_quote_guest_tokens SET expires_at = DATE_ADD(NOW(), INTERVAL 1 HOUR)
            WHERE request_id={$g4['request_id']}");

// ---------- HTTP: guest response page ----------
$jarG = tempnam(sys_get_temp_dir(), 'gtg');
// valid pending token (g3's was consumed; use g4's refreshed token — still pending)
$r = http('GET', "$BASE/quote-response.php?token=" . urlencode($token4b), null, $jarG);
check('GET valid token shows quotation', $r['code'] === 200
    && str_contains($r['body'], 'GT Supersede FC') && str_contains($r['body'], '250.00'));
check('GET shows accept/reject form', str_contains($r['body'], 'name="response"')
    && str_contains($r['body'], 'Accept Quotation') && str_contains($r['body'], 'Decline'));
$csrfG = csrfOf($r['body']);

// GET must not mutate.
$quoteStatusBefore = $pdo->query("SELECT status FROM kj_custom_request_quotes WHERE id={$qid4b}")->fetchColumn();
$r = http('GET', "$BASE/quote-response.php?token=" . urlencode($token4b) . "&response=accepted", null, $jarG);
check('GET with response param does not mutate',
    $pdo->query("SELECT status FROM kj_custom_request_quotes WHERE id={$qid4b}")->fetchColumn() === $quoteStatusBefore);

// Bad CSRF rejected.
$r = http('POST', "$BASE/quote-response.php", [
    'csrf_token' => 'bad', 'token' => $token4b, 'response' => 'accepted',
], $jarG);
check('bad CSRF POST rejected', $pdo->query("SELECT status FROM kj_custom_request_quotes WHERE id={$qid4b}")->fetchColumn() === 'sent');

// Missing CSRF rejected.
$r = http('POST', "$BASE/quote-response.php", [
    'token' => $token4b, 'response' => 'accepted',
], $jarG);
check('missing CSRF POST rejected', $pdo->query("SELECT status FROM kj_custom_request_quotes WHERE id={$qid4b}")->fetchColumn() === 'sent');

// Invalid token page.
$r = http('GET', "$BASE/quote-response.php?token=" . str_repeat('c', 64), null, $jarG);
check('invalid token shows safe message', $r['code'] === 200 && str_contains($r['body'], 'Invalid response link'));
$r = http('GET', "$BASE/quote-response.php", null, $jarG);
check('missing token shows safe message', str_contains($r['body'], 'Invalid response link'));

// Valid POST accept.
$r = http('POST', "$BASE/quote-response.php", [
    'csrf_token' => $csrfG, 'token' => $token4b, 'response' => 'accepted',
], $jarG);
check('guest accept POST redirects', $r['code'] === 302);
check('quote accepted via HTTP', $pdo->query("SELECT status FROM kj_custom_request_quotes WHERE id={$qid4b}")->fetchColumn() === 'accepted');
check('request quoted', $pdo->query("SELECT status FROM kj_custom_requests WHERE id={$g4['request_id']}")->fetchColumn() === 'quoted');
check('no order auto-created', (int) $pdo->query("SELECT COUNT(*) FROM kj_orders WHERE {$orderEmailScope}")->fetchColumn() === 0);

// Replay via HTTP rejected.
$r = http('GET', "$BASE/quote-response.php?token=" . urlencode($token4b), null, $jarG);
$csrfG2 = csrfOf($r['body']);
$r = http('POST', "$BASE/quote-response.php", [
    'csrf_token' => $csrfG2, 'token' => $token4b, 'response' => 'rejected',
], $jarG);
check('HTTP replay rejected', $pdo->query("SELECT status FROM kj_custom_request_quotes WHERE id={$qid4b}")->fetchColumn() === 'accepted');

// ---------- authenticated customer flow still works ----------
// Customer request with quote -> respondToQuote (account path).
$ccQuote = $model->sendQuote($custReqId, 100.0, 'cust quote2', $adminId);
[$okCust, $msgCust] = $model->respondToQuote($custReqId, 'accepted', $custId);
check('customer accept still works', $okCust === true);
// Wrong customer cannot respond.
$g5 = makeGuestWithQuote($model, $pdo, $adminId,
    array_merge($reqData, ['team_name' => 'GT WrongCust FC']), $madeReqs);
$model->sendQuote($g5['request_id'], 90.0, 'q', $adminId); // supersedes; new quote sent
[$okWrong, $msgWrong] = $model->respondToQuote($g5['request_id'], 'accepted', $custId);
check('customer cannot respond to another request', $okWrong === false);
[$okWrong2] = $model->respondToQuote($custReqId, 'rejected', $custId);
check('double customer response rejected', $okWrong2 === false);

// ---------- guest accept -> admin conversion still works ----------
// g3's quote was accepted earlier via model; convert it.
[$okConv, $msgConv, $convOrder] = $model->convertToOrder($g3['request_id'], [
    'customer_phone' => '0244', 'country' => 'Ghana', 'region' => 'Greater Accra',
    'city' => 'Accra', 'address' => '1 St', 'notes' => '', 'shipping_fee' => 50.0,
], $adminId);
check('guest-accepted quote converts to order', $okConv === true && $convOrder > $orderBase);
$convPay = $pdo->query("SELECT payment_status, amount FROM kj_payments WHERE order_id={$convOrder}")->fetch(PDO::FETCH_ASSOC);
check('converted order has pending payment', $convPay !== false && $convPay['payment_status'] === 'pending');

// ---------- cleanup ----------
// Notifications/movements reference orders via SET NULL FKs — remove
// fixture-linked rows BEFORE deleting the orders/requests they point at.
$reqIdsIn = implode(',', array_map('intval', $madeReqs));
$reqNums = $pdo->query("SELECT request_number FROM kj_custom_requests WHERE id IN ({$reqIdsIn})")->fetchAll(PDO::FETCH_COLUMN);
$testOrderIds = array_filter([$convOrder ?? 0]);
$notifConds = ["user_id = {$custId}"];
foreach ($reqNums as $rn) { $notifConds[] = "message LIKE '%{$rn}%'"; }
if ($testOrderIds) { $notifConds[] = "order_id IN (" . implode(',', $testOrderIds) . ")"; }
$pdo->exec("DELETE FROM kj_notifications WHERE id > {$notifBase} AND (" . implode(' OR ', $notifConds) . ")");
if ($testOrderIds) {
    $inO = implode(',', $testOrderIds);
    $pdo->exec("DELETE FROM kj_orders WHERE id IN ({$inO})"); // cascades items/history/payments
}
$pdo->exec("DELETE FROM kj_custom_requests WHERE id IN ({$reqIdsIn})"); // cascades quotes/tokens
$pdo->exec("DELETE FROM kj_users WHERE id IN ({$custId},{$adminId})");
@unlink($jarG);

check('no test residue: tokens', (int) $pdo->query("SELECT COUNT(*) FROM kj_quote_guest_tokens WHERE id > {$tokBase}")->fetchColumn() === 0);
check('no test residue: users', (int) $pdo->query("SELECT COUNT(*) FROM kj_users WHERE email IN ('{$custEmail}','{$adminEmail}')")->fetchColumn() === 0);

echo "\n=== GUEST QUOTE TOKEN TESTS: {$pass} passed, {$fail} failed ===\n";
exit($fail === 0 ? 0 : 1);
