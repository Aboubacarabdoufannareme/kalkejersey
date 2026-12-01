<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

// Regression tests for the custom-request POST dispatch fix (audit H1).
// Verifies each POST action reaches only its intended handler:
//   - send_quote must not run the status/notes update
//   - convert_order must not run the status/notes update
//   - update_request requires the explicit action marker
//   - invalid/missing/ambiguous actions are rejected safely
// CLI only. Cleans up all test data.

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
$custEmail = 'crd-cust@example.com';
$adminEmail = 'crd-admin@example.com';
$pdo->exec("DELETE FROM kj_users WHERE email IN ('{$custEmail}','{$adminEmail}')");
$pdo->prepare("INSERT INTO kj_users (full_name,email,password_hash,role,is_active) VALUES ('CRD Cust','{$custEmail}',:h,'customer',1)")
    ->execute(['h' => password_hash('TestPass123', PASSWORD_DEFAULT)]);
$custId = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO kj_users (full_name,email,password_hash,role,is_active) VALUES ('CRD Admin','{$adminEmail}',:h,'admin',1)")
    ->execute(['h' => password_hash('TestPass123', PASSWORD_DEFAULT)]);
$adminId = (int) $pdo->lastInsertId();
$notifBase = (int) $pdo->query("SELECT COALESCE(MAX(id),0) FROM kj_notifications")->fetchColumn();
$orderBase = (int) $pdo->query("SELECT COALESCE(MAX(id),0) FROM kj_orders")->fetchColumn();

$reqData = [
    'jersey_type' => 'home', 'team_name' => 'Dispatch FC',
    'player_name' => 'Test', 'jersey_number' => '9',
    'size' => 'M', 'quantity' => '1',
    'full_name' => 'CRD Cust', 'email' => $custEmail, 'phone' => '0244',
    'instructions' => '',
];

// Request A: used for send_quote + status-update tests.
$rA = $model->createRequest(null, $reqData);
check('fixture request A created', $rA['success'] === true);
$idA = (int) $pdo->query("SELECT id FROM kj_custom_requests WHERE request_number='{$rA['request_number']}'")->fetchColumn();
$model->updateRequest($idA, 'reviewing', 'PRE-EXISTING ADMIN NOTES');

// Request B: customer-owned, used for the accept+convert flow.
$rB = $model->createRequest($custId, array_merge($reqData, ['team_name' => 'Convert FC']));
check('fixture request B created', $rB['success'] === true);
$idB = (int) $pdo->query("SELECT id FROM kj_custom_requests WHERE request_number='{$rB['request_number']}'")->fetchColumn();

// ---------- HTTP helpers ----------
$BASE = 'http://localhost/kalkejersey/public';
function http(string $method, string $url, ?array $post, string $jar): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_COOKIEJAR => $jar,
        CURLOPT_COOKIEFILE => $jar,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 20,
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
function reqRow(int $id): array
{
    global $pdo;
    return $pdo->query("SELECT * FROM kj_custom_requests WHERE id={$id}")->fetch(PDO::FETCH_ASSOC);
}

// Admin login
$jarA = tempnam(sys_get_temp_dir(), 'crda');
$r = http('GET', "$BASE/admin/login.php", null, $jarA);
$csrfLogin = csrfOf($r['body']);
$r = http('POST', "$BASE/admin/login.php",
    ['csrf_token' => $csrfLogin, 'email' => $adminEmail, 'password' => 'TestPass123'], $jarA);
check('admin login works', $r['code'] === 302);

// ---------- Test A: send quotation ----------
$r = http('GET', "$BASE/admin/custom-request.php?id={$idA}", null, $jarA);
check('detail page loads', $r['code'] === 200);
$csrfA = csrfOf($r['body']);

$quoteBase = (int) $pdo->query("SELECT COALESCE(MAX(id),0) FROM kj_custom_request_quotes")->fetchColumn();
$r = http('POST', "$BASE/admin/custom-request.php?id={$idA}", [
    'csrf_token' => $csrfA, 'send_quote' => '1',
    'quoted_price' => '250.00', 'quoted_description' => 'Dispatch quote',
], $jarA);
check('send_quote POST redirects', $r['code'] === 302);

$quote = $pdo->query("SELECT * FROM kj_custom_request_quotes WHERE id > {$quoteBase} ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
check('quotation row created', $quote !== false && (float) $quote['quoted_price'] === 250.0);
$rowA = reqRow($idA);
check('admin_notes preserved after send_quote', $rowA['admin_notes'] === 'PRE-EXISTING ADMIN NOTES');
check('request status set by quote handler', $rowA['status'] === 'quoted');
check('quoted_price snapshot set', $rowA['quoted_price'] !== null);

// ---------- Test B: convert accepted quotation ----------
// Send + accept a quote on request B at model level.
[$okQ, $msgQ, $quoteIdB] = $model->sendQuote($idB, 300.0, 'Convert quote', $adminId);
check('fixture quote sent on B', $okQ === true);
[$okR, $msgR] = $model->respondToQuote($idB, 'accepted', $custId);
check('fixture quote accepted', $okR === true);
$model->updateRequest($idB, 'reviewing', 'B NOTES MUST SURVIVE');

$r = http('GET', "$BASE/admin/custom-request.php?id={$idB}", null, $jarA);
$csrfB = csrfOf($r['body']);
check('convert form present for accepted quote', str_contains($r['body'], 'name="convert_order"'));

$r = http('POST', "$BASE/admin/custom-request.php?id={$idB}", [
    'csrf_token' => $csrfB, 'convert_order' => '1',
    'delivery_phone' => '0244', 'delivery_country' => 'Ghana',
    'delivery_region' => 'Greater Accra', 'delivery_city' => 'Accra',
    'delivery_address' => '1 Test Street', 'delivery_notes' => '',
    'shipping_fee' => '50',
], $jarA);
check('convert_order POST redirects', $r['code'] === 302);

$rowB = reqRow($idB);
check('request B linked to order', $rowB['converted_order_id'] !== null
    && (int) $rowB['converted_order_id'] > $orderBase);
$orderId = (int) $rowB['converted_order_id'];
$order = $pdo->query("SELECT * FROM kj_orders WHERE id={$orderId}")->fetch(PDO::FETCH_ASSOC);
check('order row created', $order !== false && $order['order_number'] !== '');
check('B admin_notes preserved after convert', $rowB['admin_notes'] === 'B NOTES MUST SURVIVE');
check('B request completed', $rowB['status'] === 'completed');

// Second conversion attempt must be rejected (duplicate prevention).
$r = http('GET', "$BASE/admin/custom-request.php?id={$idB}", null, $jarA);
$csrfB2 = csrfOf($r['body']);
$r = http('POST', "$BASE/admin/custom-request.php?id={$idB}", [
    'csrf_token' => $csrfB2, 'convert_order' => '1',
    'delivery_phone' => '0244', 'delivery_country' => 'Ghana',
    'delivery_city' => 'Accra', 'delivery_address' => 'dup',
], $jarA);
check('duplicate conversion rejected', $r['code'] === 302
    && (int) reqRow($idB)['converted_order_id'] === $orderId);
$orderCount = (int) $pdo->query("SELECT COUNT(*) FROM kj_orders WHERE id > {$orderBase} AND customer_email='{$custEmail}'")->fetchColumn();
check('exactly one order created', $orderCount === 1);

// ---------- Test C: status update with explicit action ----------
$r = http('GET', "$BASE/admin/custom-request.php?id={$idA}", null, $jarA);
$csrfC = csrfOf($r['body']);
$r = http('POST', "$BASE/admin/custom-request.php?id={$idA}", [
    'csrf_token' => $csrfC, 'action' => 'update_request',
    'status' => 'contacted', 'admin_notes' => 'Sewing started',
], $jarA);
check('status update POST redirects', $r['code'] === 302);
$rowA = reqRow($idA);
check('status persisted', $rowA['status'] === 'contacted');
check('notes updated by status action', $rowA['admin_notes'] === 'Sewing started');
check('quote data untouched by status action',
    $rowA['quoted_price'] !== null && $rowA['quoted_price'] == 250.0);

// ---------- Test D: invalid / ambiguous actions rejected ----------
// D1: POST with no action marker at all.
$r = http('GET', "$BASE/admin/custom-request.php?id={$idA}", null, $jarA);
$csrfD = csrfOf($r['body']);
$r = http('POST', "$BASE/admin/custom-request.php?id={$idA}", [
    'csrf_token' => $csrfD, 'status' => 'completed', 'admin_notes' => 'HACKED',
], $jarA);
check('markerless POST rejected', $r['code'] === 302);
$rowA = reqRow($idA);
check('markerless POST changed nothing', $rowA['status'] === 'contacted'
    && $rowA['admin_notes'] === 'Sewing started');

// D2: unknown action value.
$r = http('POST', "$BASE/admin/custom-request.php?id={$idA}", [
    'csrf_token' => $csrfD, 'action' => 'bogus_action',
    'status' => 'completed',
], $jarA);
check('unknown action rejected', $r['code'] === 302);
check('unknown action changed nothing', reqRow($idA)['status'] === 'contacted');

// D3: ambiguous — two markers at once.
$r = http('POST', "$BASE/admin/custom-request.php?id={$idA}", [
    'csrf_token' => $csrfD, 'send_quote' => '1', 'convert_order' => '1',
    'quoted_price' => '1',
], $jarA);
check('ambiguous POST rejected', $r['code'] === 302);
$rowA = reqRow($idA);
check('ambiguous POST created no quote',
    (int) $pdo->query("SELECT COUNT(*) FROM kj_custom_request_quotes WHERE request_id={$idA}")->fetchColumn() === 1);
check('ambiguous POST changed nothing', $rowA['status'] === 'contacted'
    && $rowA['admin_notes'] === 'Sewing started');

// D4: send_quote with a forged action marker must not double-dispatch.
$quoteBase2 = (int) $pdo->query("SELECT COALESCE(MAX(id),0) FROM kj_custom_request_quotes")->fetchColumn();
$r = http('POST', "$BASE/admin/custom-request.php?id={$idA}", [
    'csrf_token' => $csrfD, 'action' => 'update_request', 'send_quote' => '1',
    'status' => 'new', 'admin_notes' => 'X', 'quoted_price' => '10',
], $jarA);
check('forged dual-marker rejected', $r['code'] === 302);
$rowA = reqRow($idA);
check('forged dual-marker changed nothing', $rowA['status'] === 'contacted'
    && $rowA['admin_notes'] === 'Sewing started'
    && (int) $pdo->query("SELECT COUNT(*) FROM kj_custom_request_quotes WHERE request_id={$idA}")->fetchColumn() === 1
    && (int) $pdo->query("SELECT COUNT(*) FROM kj_custom_request_quotes WHERE id > {$quoteBase2}")->fetchColumn() === 0);

// ---------- cleanup ----------
// Scoped to this suite's fixtures only: notifications/movements use
// SET NULL order FKs, so remove them before the orders/requests.
$notifConds = [
    "message LIKE '%{$rA['request_number']}%'",
    "message LIKE '%{$rB['request_number']}%'",
    "user_id = {$custId}",
];
if (!empty($orderId)) { $notifConds[] = "order_id = {$orderId}"; }
$pdo->exec("DELETE FROM kj_notifications WHERE id > {$notifBase} AND (" . implode(' OR ', $notifConds) . ")");
if (!empty($orderId)) {
    $pdo->exec("DELETE FROM kj_orders WHERE id = {$orderId}"); // cascades items/history/payments
}
$pdo->exec("DELETE FROM kj_custom_requests WHERE id IN ({$idA},{$idB})"); // cascades quotes/tokens
$pdo->exec("DELETE FROM kj_users WHERE id IN ({$custId},{$adminId})"); // cascades admin_activity
@unlink($jarA);

echo "\n=== CUSTOM REQUEST DISPATCH TESTS: {$pass} passed, {$fail} failed ===\n";
exit($fail === 0 ? 0 : 1);
