<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

// Step 2 tests: custom jersey requests — model, customer form,
// admin management. CLI only. Cleans up all test data.

require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/helpers.php';
require_once __DIR__ . '/../app/models/CustomerAuth.php';
require_once __DIR__ . '/../app/models/AdminAuth.php';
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
$custEmail = 'cr-cust@example.com';
$adminEmail = 'cr-admin@example.com';
$pdo->exec("DELETE FROM kj_users WHERE email IN ('{$custEmail}','{$adminEmail}')");
$pdo->prepare("INSERT INTO kj_users (full_name,email,password_hash,role,is_active) VALUES ('CR Cust','{$custEmail}',:h,'customer',1)")
    ->execute(['h' => password_hash('TestPass123', PASSWORD_DEFAULT)]);
$custId = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO kj_users (full_name,email,password_hash,role,is_active) VALUES ('CR Admin','{$adminEmail}',:h,'admin',1)")
    ->execute(['h' => password_hash('TestPass123', PASSWORD_DEFAULT)]);
$adminId = (int) $pdo->lastInsertId();
$notifBase = (int) $pdo->query("SELECT COALESCE(MAX(id),0) FROM kj_notifications")->fetchColumn();

$valid = [
    'jersey_type' => 'home', 'team_name' => 'Asante Kotoko',
    'player_name' => 'Kwame', 'jersey_number' => '10',
    'size' => 'L', 'quantity' => '2',
    'full_name' => 'CR Cust', 'email' => $custEmail, 'phone' => '0244',
    'instructions' => 'Sleeve print please',
];

// ---------- model: validation ----------
[$d, $e] = CustomRequest::validate($valid);
check('validate accepts good data', $e === [] && $d['quantity'] === 2);
[$d, $e] = CustomRequest::validate([]);
check('validate rejects empty form', $e !== []);
[$d, $e] = CustomRequest::validate(array_merge($valid, ['jersey_type' => 'bogus', 'size' => 'XXXL', 'quantity' => '0', 'jersey_number' => 'abc']));
check('validate rejects bad enum/qty/number', isset($e['jersey_type'], $e['size'], $e['quantity'], $e['jersey_number']));
[$d, $e] = CustomRequest::validate(array_merge($valid, ['quantity' => '21']));
check('quantity max enforced', isset($e['quantity']));
[$d, $e] = CustomRequest::validate(array_merge($valid, ['jersey_number' => '100']));
check('jersey number 0-99 enforced', isset($e['jersey_number']));
[$d, $e] = CustomRequest::validate(array_merge($valid, ['jersey_number' => '0']));
check('jersey number 0 allowed', $e === [] || !isset($e['jersey_number']));
[$d, $e] = CustomRequest::validate(array_merge($valid, ['instructions' => str_repeat('x', 2001)]));
check('instructions length cap', isset($e['instructions']));

// Baseline counts BEFORE fixtures: real customer requests may exist
// and must never be counted or deleted by this suite.
$baseAll = $model->countRequests(['search' => '', 'status' => '']);
$baseNew = $model->countRequests(['search' => '', 'status' => 'new']);
$baseCompleted = $model->countRequests(['search' => '', 'status' => 'completed']);
$baseReviewing = $model->countByStatus('reviewing');
$baseNewStatus = $model->countByStatus('new');

// ---------- model: create ----------
$r = $model->createRequest(null, $d);
check('guest request created', $r['success'] === true && str_starts_with($r['request_number'], 'KJR-'));
$reqGuest = $pdo->query("SELECT * FROM kj_custom_requests WHERE request_number='{$r['request_number']}'")->fetch();
check('guest row user_id NULL + snapshot fields',
    $reqGuest && $reqGuest['user_id'] === null
    && $reqGuest['team_name'] === 'Asante Kotoko'
    && $reqGuest['jersey_type'] === 'home' && $reqGuest['size'] === 'L'
    && (int) $reqGuest['quantity'] === 2 && $reqGuest['status'] === 'new');

$r2 = $model->createRequest($custId, $d);
$reqCust = $pdo->query("SELECT * FROM kj_custom_requests WHERE request_number='{$r2['request_number']}'")->fetch();
check('customer request user_id set', $reqCust && (int) $reqCust['user_id'] === $custId);
check('request numbers unique', $r['request_number'] !== $r2['request_number']);

// ---------- model: admin filters/list/update ----------
check('countRequests all', $model->countRequests(['search' => '', 'status' => '']) === $baseAll + 2);
check('search by team', $model->countRequests(['search' => 'Asante', 'status' => '']) === 2);
check('search LIKE-escaped', $model->countRequests(['search' => '100%', 'status' => '']) === 0);
check('status filter', $model->countRequests(['search' => '', 'status' => 'new']) === $baseNew + 2
    && $model->countRequests(['search' => '', 'status' => 'completed']) === $baseCompleted);
$list = $model->listRequests(['search' => '', 'status' => ''], 1, 20);
$listNumbers = array_column($list, 'request_number');
check('listRequests returns rows', in_array($r['request_number'], $listNumbers, true)
    && in_array($r2['request_number'], $listNumbers, true));

$rid = (int) $reqGuest['id'];
check('updateRequest bad status rejected', $model->updateRequest($rid, 'hacked', null)['success'] === false);
$r = $model->updateRequest($rid, 'reviewing', 'Called customer, awaiting reply');
check('updateRequest status+notes', $r['success'] === true);
$row = $pdo->query("SELECT status,admin_notes FROM kj_custom_requests WHERE id={$rid}")->fetch();
check('status/notes persisted', $row['status'] === 'reviewing' && $row['admin_notes'] === 'Called customer, awaiting reply');
check('getRequest found', $model->getRequest($rid) !== null);
check('getRequest missing null', $model->getRequest(999999) === null);
check('countByStatus', $model->countByStatus('reviewing') === $baseReviewing + 1
    && $model->countByStatus('new') === $baseNewStatus + 1);

// ---------- L3: 'completed' cannot be set manually ----------
$comp = $model->updateRequest($rid, 'completed', null);
check('manual completed rejected on open request', $comp['success'] === false
    && str_contains($comp['message'], 'Completed'));
$rowC = $pdo->query("SELECT status FROM kj_custom_requests WHERE id={$rid}")->fetch();
check('status unchanged after rejected completed', $rowC['status'] === 'reviewing');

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
$validPost = [
    'jersey_type' => 'away', 'team_name' => 'Al Ahly',
    'player_name' => 'Mohamed', 'jersey_number' => '7',
    'size' => 'M', 'quantity' => '1',
    'full_name' => 'HTTP Guest', 'email' => 'cr-guest@example.com', 'phone' => '0202',
    'instructions' => '',
];

// ---------- HTTP: guest submit ----------
$jarG = tempnam(sys_get_temp_dir(), 'crg');
$r = http('GET', "$BASE/custom-jersey.php", null, $jarG);
check('custom-jersey page loads', $r['code'] === 200 && str_contains($r['body'], 'Request a Custom Jersey'));
check('page explains no payment/order', str_contains($r['body'], 'no payment is taken') || str_contains($r['body'], 'no order is placed'));
$csrfG = csrfOf($r['body']);
$r = http('POST', "$BASE/custom-jersey.php", ['csrf_token' => $bad ?? ''] + $validPost, $jarG);
// bad csrf first (explicit wrong token)
$r = http('POST', "$BASE/custom-jersey.php", ['csrf_token' => 'deadbeef'] + $validPost, $jarG);
check('bad CSRF rejected', $r['code'] === 302 && str_contains(locOf($r), 'custom-jersey.php'));
check('no row from bad CSRF', (int) $pdo->query("SELECT COUNT(*) FROM kj_custom_requests WHERE customer_email='cr-guest@example.com'")->fetchColumn() === 0);

$r = http('POST', "$BASE/custom-jersey.php", ['csrf_token' => $csrfG] + $validPost, $jarG);
check('guest submit redirects', $r['code'] === 302);
$httpGuest = $pdo->query("SELECT * FROM kj_custom_requests WHERE customer_email='cr-guest@example.com' ORDER BY id DESC LIMIT 1")->fetch();
check('guest request saved', $httpGuest && $httpGuest['user_id'] === null
    && $httpGuest['jersey_type'] === 'away' && $httpGuest['team_name'] === 'Al Ahly');
check('guest reference format', $httpGuest && preg_match('/^KJR-\d{8}-[0-9A-F]{8}$/', $httpGuest['request_number']) === 1);

// invalid fields rejected
$jarG2 = tempnam(sys_get_temp_dir(), 'crg2');
$r = http('GET', "$BASE/custom-jersey.php", null, $jarG2);
$csrfG2 = csrfOf($r['body']);
$r = http('POST', "$BASE/custom-jersey.php", ['csrf_token' => $csrfG2] + array_merge($validPost, ['email' => 'not-an-email', 'quantity' => '99']), $jarG2);
check('invalid fields re-render with errors', $r['code'] === 200 && str_contains($r['body'], 'field-error'));
check('invalid not saved', (int) $pdo->query("SELECT COUNT(*) FROM kj_custom_requests WHERE customer_email='not-an-email'")->fetchColumn() === 0);

// ---------- HTTP: authenticated customer ----------
$jarC = tempnam(sys_get_temp_dir(), 'crc');
$r = http('GET', "$BASE/account/login.php", null, $jarC);
$csrf = csrfOf($r['body']);
http('POST', "$BASE/account/login.php", ['csrf_token' => $csrf, 'email' => $custEmail, 'password' => 'TestPass123'], $jarC);
$r = http('GET', "$BASE/custom-jersey.php", null, $jarC);
check('customer sees prefilled contact', str_contains($r['body'], $custEmail) && str_contains($r['body'], 'CR Cust'));
$csrfC = csrfOf($r['body']);
// inject a foreign user_id — must be ignored
$r = http('POST', "$BASE/custom-jersey.php", ['csrf_token' => $csrfC, 'user_id' => '999999'] + array_merge($validPost, [
    'email' => $custEmail, 'full_name' => 'CR Cust', 'team_name' => 'Esperance',
]), $jarC);
$httpCust = $pdo->query("SELECT * FROM kj_custom_requests WHERE team_name='Esperance' ORDER BY id DESC LIMIT 1")->fetch();
check('customer submit saved', $httpCust !== false);
check('user_id from session not form', $httpCust && (int) $httpCust['user_id'] === $custId);

// ---------- HTTP: admin access control ----------
$jarU = tempnam(sys_get_temp_dir(), 'cru'); // unauthenticated
$r = http('GET', "$BASE/admin/custom-requests.php", null, $jarU);
check('admin list requires admin (anon)', $r['code'] === 302 && str_contains(locOf($r), 'login.php'));

// customer session must NOT access admin pages
$r = http('GET', "$BASE/admin/custom-requests.php", null, $jarC);
check('admin list rejects customer', $r['code'] === 302 && str_contains(locOf($r), 'login.php'));

// temp admin login
$jarA = tempnam(sys_get_temp_dir(), 'cra');
$r = http('GET', "$BASE/admin/login.php", null, $jarA);
$csrfA = csrfOf($r['body']);
$r = http('POST', "$BASE/admin/login.php", ['csrf_token' => $csrfA, 'email' => $adminEmail, 'password' => 'TestPass123'], $jarA);
check('admin login works', $r['code'] === 302);

$r = http('GET', "$BASE/admin/custom-requests.php", null, $jarA);
check('admin list loads', $r['code'] === 200 && str_contains($r['body'], 'KJR-'));
check('admin list shows requests', str_contains($r['body'], 'Al Ahly') && str_contains($r['body'], 'Esperance'));
$r = http('GET', "$BASE/admin/custom-requests.php?search=Al%20Ahly", null, $jarA);
check('admin search works', str_contains($r['body'], 'Al Ahly') && !str_contains($r['body'], 'Esperance'));
$r = http('GET', "$BASE/admin/custom-requests.php?status=reviewing", null, $jarA);
check('admin status filter', $r['code'] === 200);

$adminReqId = (int) $httpGuest['id'];
$r = http('GET', "$BASE/admin/custom-request.php?id={$adminReqId}", null, $jarA);
check('admin detail loads', $r['code'] === 200 && str_contains($r['body'], 'Al Ahly') && str_contains($r['body'], 'Internal Notes') === false ? true : str_contains($r['body'], 'Admin Notes'));
check('admin notes label internal', str_contains($r['body'], 'internal only'));

// admin update via POST
$r = http('GET', "$BASE/admin/custom-request.php?id={$adminReqId}", null, $jarA);
$csrfA2 = csrfOf($r['body']);
$r = http('POST', "$BASE/admin/custom-request.php?id={$adminReqId}", [
    'csrf_token' => $csrfA2, 'action' => 'update_request',
    'status' => 'quoted', 'admin_notes' => 'Quote: GHS 250 each',
], $jarA);
$row = $pdo->query("SELECT status,admin_notes FROM kj_custom_requests WHERE id={$adminReqId}")->fetch();
check('admin update persisted', $row['status'] === 'quoted' && $row['admin_notes'] === 'Quote: GHS 250 each');
// invalid status via POST ignored
$r = http('GET', "$BASE/admin/custom-request.php?id={$adminReqId}", null, $jarA);
$csrfA3 = csrfOf($r['body']);
http('POST', "$BASE/admin/custom-request.php?id={$adminReqId}", [
    'csrf_token' => $csrfA3, 'action' => 'update_request',
    'status' => 'bogus', 'admin_notes' => '',
], $jarA);
$row = $pdo->query("SELECT status FROM kj_custom_requests WHERE id={$adminReqId}")->fetch();
check('invalid admin status rejected', $row['status'] === 'quoted');
// L3: valid-CSRF 'completed' on a quoted (unconverted) request rejected
$r = http('GET', "$BASE/admin/custom-request.php?id={$adminReqId}", null, $jarA);
$csrfA4 = csrfOf($r['body']);
$r = http('POST', "$BASE/admin/custom-request.php?id={$adminReqId}", [
    'csrf_token' => $csrfA4, 'action' => 'update_request',
    'status' => 'completed', 'admin_notes' => '',
], $jarA);
$row = $pdo->query("SELECT status FROM kj_custom_requests WHERE id={$adminReqId}")->fetch();
check('admin cannot force completed status', $row['status'] === 'quoted');
// bad csrf rejected
$r = http('GET', "$BASE/admin/custom-request.php?id={$adminReqId}", null, $jarA);
http('POST', "$BASE/admin/custom-request.php?id={$adminReqId}", [
    'csrf_token' => 'bad', 'action' => 'update_request',
    'status' => 'completed', 'admin_notes' => '',
], $jarA);
$row = $pdo->query("SELECT status FROM kj_custom_requests WHERE id={$adminReqId}")->fetch();
check('admin bad CSRF rejected', $row['status'] === 'quoted');
// missing id
$r = http('GET', "$BASE/admin/custom-request.php?id=999999", null, $jarA);
check('admin detail missing -> not found', str_contains($r['body'], 'Request Not Found') || str_contains($r['body'], 'not found'));

// dashboard shows new count
$r = http('GET', "$BASE/admin/index.php", null, $jarA);
check('admin dashboard loads with nav', str_contains($r['body'], 'custom-requests.php') && str_contains($r['body'], 'New Custom Requests'));

// ---------- cleanup ----------
// Delete ONLY this suite's fixtures — never real customer requests.
// Notifications reference requests only by message text, so match the
// fixture request numbers plus the fixture customer's user_id.
$fixtureEmails = "'cr-cust@example.com','cr-guest@example.com'";
$reqNums = $pdo->query("SELECT request_number FROM kj_custom_requests WHERE customer_email IN ({$fixtureEmails})")->fetchAll(PDO::FETCH_COLUMN);
$notifConds = ["user_id = {$custId}"];
foreach ($reqNums as $rn) { $notifConds[] = "message LIKE '%{$rn}%'"; }
$pdo->exec("DELETE FROM kj_notifications WHERE id > {$notifBase} AND (" . implode(' OR ', $notifConds) . ")");
$pdo->exec("DELETE FROM kj_custom_requests WHERE customer_email IN ({$fixtureEmails})"); // cascades quotes/tokens
$pdo->exec("DELETE FROM kj_users WHERE id IN ({$custId},{$adminId})");
foreach ([$jarG, $jarG2, $jarC, $jarU, $jarA] as $j) { @unlink($j); }

echo "\n=== CUSTOM REQUEST TESTS: {$pass} passed, {$fail} failed ===\n";
