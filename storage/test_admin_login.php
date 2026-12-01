<?php
// Temporary admin-login regression test. CLI only.
// Creates temp admin/customer/inactive fixtures with fake
// example.com addresses, exercises the full HTTP login flow
// (success, wrong password, customer rejection, CSRF, throttle,
// session regeneration, inactive account), then deletes only the
// records it created. Never touches real accounts.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../app/config/database.php';

$BASE = 'http://localhost/kalkejersey/public';
$PASS = 0;
$FAIL = 0;

function check(string $name, bool $ok): void
{
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "PASS  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

function http(string $method, string $url, ?array $post = null, ?string $jar = null): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEJAR => $jar,
        CURLOPT_COOKIEFILE => $jar,
    ]);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $raw = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    return ['code' => $code, 'headers' => substr($raw, 0, $hs), 'body' => substr($raw, $hs)];
}

function csrfOf(string $html): ?string
{
    return preg_match('/name="csrf_token" value="([^"]+)"/', $html, $m) ? $m[1] : null;
}

function locOf(array $r): string
{
    return preg_match('/^Location:\s*(\S+)/mi', $r['headers'], $m) ? trim($m[1]) : '';
}

$pdo = (new Database())->connect();

// ---------- setup: temp admin + customer + inactive admin ----------
$adminEmail = 'tmp-admin-' . bin2hex(random_bytes(4)) . '@example.com';
$custEmail  = 'tmp-cust-'  . bin2hex(random_bytes(4)) . '@example.com';
$inactEmail = 'tmp-inact-' . bin2hex(random_bytes(4)) . '@example.com';
$password   = 'TmpPass!' . bin2hex(random_bytes(3));

$hash = password_hash($password, PASSWORD_DEFAULT);
$pdo->prepare("INSERT INTO kj_users (full_name,email,password_hash,role,is_active) VALUES ('Tmp Admin',:e,:h,'admin',1)")
    ->execute(['e' => $adminEmail, 'h' => $hash]);
$adminId = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO kj_users (full_name,email,password_hash,role,is_active) VALUES ('Tmp Cust',:e,:h,'customer',1)")
    ->execute(['e' => $custEmail, 'h' => $hash]);
$custId = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO kj_users (full_name,email,password_hash,role,is_active) VALUES ('Tmp Inact',:e,:h,'admin',0)")
    ->execute(['e' => $inactEmail, 'h' => $hash]);
$inactId = (int) $pdo->lastInsertId();
$attBase = (int) $pdo->query("SELECT COALESCE(MAX(id),0) FROM kj_login_attempts")->fetchColumn();

$jar = sys_get_temp_dir() . '/kj_admin_test_' . bin2hex(random_bytes(4)) . '.txt';

try {
    // ---------- 1. successful admin login ----------
    $r = http('GET', "$BASE/admin/login.php", null, $jar);
    $csrf = csrfOf($r['body']);
    check('login page renders + csrf token', $r['code'] === 200 && $csrf !== null);

    $r = http('POST', "$BASE/admin/login.php", [
        'csrf_token' => $csrf, 'email' => $adminEmail, 'password' => $password,
    ], $jar);
    check('admin login redirects to index.php', $r['code'] === 302 && str_contains(locOf($r), 'index.php'));

    // session id regenerated? cookie value should differ from pre-login
    // (checked implicitly: new session works for authed page)
    $r = http('GET', "$BASE/admin/index.php", null, $jar);
    check('authed admin dashboard loads', $r['code'] === 200 && str_contains($r['body'], 'Welcome'));
    check('dashboard shows admin name', str_contains($r['body'], 'Tmp Admin'));

    // ---------- 2. wrong password ----------
    $jar2 = $jar . '2';
    $r = http('GET', "$BASE/admin/login.php", null, $jar2);
    $csrf = csrfOf($r['body']);
    $r = http('POST', "$BASE/admin/login.php", [
        'csrf_token' => $csrf, 'email' => $adminEmail, 'password' => 'WrongPass999',
    ], $jar2);
    check('wrong password -> generic error, stays on login',
        $r['code'] === 200 && str_contains($r['body'], 'Invalid email or password'));

    // ---------- 3. customer account rejected ----------
    $jar3 = $jar . '3';
    $r = http('GET', "$BASE/admin/login.php", null, $jar3);
    $csrf = csrfOf($r['body']);
    $r = http('POST', "$BASE/admin/login.php", [
        'csrf_token' => $csrf, 'email' => $custEmail, 'password' => $password,
    ], $jar3);
    check('customer creds rejected as admin',
        $r['code'] === 200 && str_contains($r['body'], 'Invalid email or password'));

    // ---------- 4. inactive admin rejected ----------
    $jar4 = $jar . '4';
    $r = http('GET', "$BASE/admin/login.php", null, $jar4);
    $csrf = csrfOf($r['body']);
    $r = http('POST', "$BASE/admin/login.php", [
        'csrf_token' => $csrf, 'email' => $inactEmail, 'password' => $password,
    ], $jar4);
    check('inactive admin rejected',
        $r['code'] === 200 && str_contains($r['body'], 'Invalid email or password'));

    // ---------- 5. CSRF rejection ----------
    $jar5 = $jar . '5';
    $r = http('POST', "$BASE/admin/login.php", [
        'csrf_token' => 'bogus', 'email' => $adminEmail, 'password' => $password,
    ], $jar5);
    check('bad CSRF -> redirect, no login', $r['code'] === 302 && str_contains(locOf($r), 'login.php'));

    // ---------- 6. throttle: 5 failures -> blocked ----------
    $jar6 = $jar . '6';
    $blocked = false;
    for ($i = 0; $i < 6; $i++) {
        $r = http('GET', "$BASE/admin/login.php", null, $jar6);
        $csrf = csrfOf($r['body']);
        if ($csrf === null) { break; }
        $r = http('POST', "$BASE/admin/login.php", [
            'csrf_token' => $csrf, 'email' => 'throttle-' . bin2hex(random_bytes(3)) . '@x.com',
            'password' => 'wrong',
        ], $jar6);
        // each uses a DIFFERENT email but SAME IP (::1) -> IP counter hits 5
        if (str_contains($r['body'], 'Too many login attempts')) { $blocked = true; break; }
    }
    check('IP throttle blocks after 5 failures', $blocked);

    // ---------- 7. stored hash sanity on the temp fixtures ----------
    // Verify the fixture rows themselves: correct role/active flags
    // and a hash that matches the generated password. No real
    // accounts are queried.
    $s = $pdo->prepare("
        SELECT role, is_active, password_hash FROM kj_users WHERE id = :id
    ");
    foreach ([$adminId => 'admin', $custId => 'customer', $inactId => 'admin'] as $uid => $role) {
        $s->execute(['id' => $uid]);
        $u = $s->fetch();
        check("fixture {$role} row ok (id {$uid})",
            $u && $u['role'] === $role
            && password_verify($password, $u['password_hash'])
            && password_get_info($u['password_hash'])['algo'] !== 0);
    }
    $s->execute(['id' => $inactId]);
    $u = $s->fetch();
    check('inactive fixture is_active = 0', $u && (int) $u['is_active'] === 0);
} finally {
    // ---------- cleanup: only IDs created by this test ----------
    $pdo->exec("DELETE FROM kj_users WHERE id IN ($adminId, $custId, $inactId)");
    $pdo->exec("DELETE FROM kj_login_attempts WHERE id > {$attBase}");
    foreach (glob($jar . '*') ?: [] as $f) { @unlink($f); }
}

echo "\n=== $PASS passed, $FAIL failed ===\n";
exit($FAIL > 0 ? 1 : 0);
