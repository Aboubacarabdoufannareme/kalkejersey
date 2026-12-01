<?php
// Shared-login tests: account/login.php now dispatches by role.
// CLI only. Creates temp customer+admin, exercises the full flow,
// then deletes all test data.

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

function sidOf(string $jar): ?string
{
    if (!is_file($jar)) { return null; }
    foreach (file($jar) as $line) {
        if (str_contains($line, 'PHPSESSID')) {
            $parts = preg_split('/\s+/', trim($line));
            return end($parts) ?: null;
        }
    }
    return null;
}

$pdo = (new Database())->connect();

$custEmail = 'sh-cust-' . bin2hex(random_bytes(4)) . '@example.com';
$admEmail  = 'sh-adm-'  . bin2hex(random_bytes(4)) . '@example.com';
$password  = 'ShTest!' . bin2hex(random_bytes(3));
$hash = password_hash($password, PASSWORD_DEFAULT);

$pdo->prepare("INSERT INTO kj_users (full_name,email,password_hash,role,is_active) VALUES ('SH Cust',:e,:h,'customer',1)")
    ->execute(['e' => $custEmail, 'h' => $hash]);
$custId = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO kj_users (full_name,email,password_hash,role,is_active) VALUES ('SH Adm',:e,:h,'admin',1)")
    ->execute(['e' => $admEmail, 'h' => $hash]);
$admId = (int) $pdo->lastInsertId();
$attBase = (int) $pdo->query("SELECT COALESCE(MAX(id),0) FROM kj_login_attempts")->fetchColumn();

$jarBase = sys_get_temp_dir() . '/kj_shared_';

try {
    // ---------- 1. customer login via shared page ----------
    $jar = $jarBase . 'c.txt';
    $r = http('GET', "$BASE/account/login.php", null, $jar);
    $csrf = csrfOf($r['body']);
    $sidBefore = sidOf($jar);
    check('login page renders', $r['code'] === 200 && $csrf !== null);

    $r = http('POST', "$BASE/account/login.php", [
        'csrf_token' => $csrf, 'email' => $custEmail, 'password' => $password,
    ], $jar);
    check('customer login -> account/index.php', $r['code'] === 302 && str_ends_with(locOf($r), 'index.php') && !str_contains(locOf($r), 'admin'));
    check('session id regenerated (customer)', sidOf($jar) !== $sidBefore && sidOf($jar) !== null);

    $r = http('GET', "$BASE/account/index.php", null, $jar);
    check('customer dashboard loads', $r['code'] === 200 && str_contains($r['body'], 'Welcome'));

    // customer cannot reach admin
    $r = http('GET', "$BASE/admin/index.php", null, $jar);
    check('customer blocked from admin', $r['code'] === 302 && str_contains(locOf($r), 'login.php'));

    // ---------- 2. admin login via shared page (fresh session, no cart) ----------
    $jar = $jarBase . 'a.txt';
    $r = http('GET', "$BASE/account/login.php", null, $jar);
    $csrf = csrfOf($r['body']);
    $sidBefore = sidOf($jar);
    $r = http('POST', "$BASE/account/login.php", [
        'csrf_token' => $csrf, 'email' => $admEmail, 'password' => $password,
    ], $jar);
    check('admin login -> ../admin/index.php', $r['code'] === 302 && str_contains(locOf($r), 'admin/index.php'));
    check('session id regenerated (admin)', sidOf($jar) !== $sidBefore && sidOf($jar) !== null);

    $r = http('GET', "$BASE/admin/index.php", null, $jar);
    check('admin dashboard loads', $r['code'] === 200 && str_contains($r['body'], 'Welcome'));

    // admin cannot reach customer account pages
    $r = http('GET', "$BASE/account/index.php", null, $jar);
    check('admin blocked from customer account', $r['code'] === 302 && str_contains(locOf($r), 'login.php'));

    // already-authed admin visiting shared login -> admin dashboard
    $r = http('GET', "$BASE/account/login.php", null, $jar);
    check('authed admin on login page -> admin dashboard', $r['code'] === 302 && str_contains(locOf($r), 'admin/index.php'));

    // ---------- 3. wrong password -> generic error ----------
    $jar = $jarBase . 'w.txt';
    $r = http('GET', "$BASE/account/login.php", null, $jar);
    $csrf = csrfOf($r['body']);
    $r = http('POST', "$BASE/account/login.php", [
        'csrf_token' => $csrf, 'email' => $admEmail, 'password' => 'WrongPass999',
    ], $jar);
    check('wrong password -> generic error', $r['code'] === 200 && str_contains($r['body'], 'Invalid email or password'));

    // ---------- 4. bad CSRF ----------
    $jar = $jarBase . 'x.txt';
    $r = http('POST', "$BASE/account/login.php", [
        'csrf_token' => 'bogus', 'email' => $custEmail, 'password' => $password,
    ], $jar);
    check('bad CSRF -> redirect, no login', $r['code'] === 302 && str_contains(locOf($r), 'login.php'));

    // ---------- 5. direct admin login still works ----------
    $jar = $jarBase . 'd.txt';
    $r = http('GET', "$BASE/admin/login.php", null, $jar);
    $csrf = csrfOf($r['body']);
    $r = http('POST', "$BASE/admin/login.php", [
        'csrf_token' => $csrf, 'email' => $admEmail, 'password' => $password,
    ], $jar);
    // admin/login.php redirects with relative 'index.php' (= /admin/index.php)
    check('direct admin login still works', $r['code'] === 302 && str_ends_with(locOf($r), 'index.php'));

    // ---------- 6. customer cart survives customer login ----------
    $jar = $jarBase . 'cart.txt';
    // add item to cart as guest (variant 1, product slug known active)
    $r = http('GET', "$BASE/index.php?product=real-madrid-home-jersey-2025-26", null, $jar);
    $csrf = csrfOf($r['body']);
    $r = http('POST', "$BASE/cart.php?action=add", [
        'csrf_token' => $csrf,
        'product_slug' => 'real-madrid-home-jersey-2025-26',
        'variant_id' => '1',
        'quantity' => '1',
    ], $jar);
    // now log in as customer on same session
    $r = http('GET', "$BASE/account/login.php", null, $jar);
    $csrf = csrfOf($r['body']);
    $r = http('POST', "$BASE/account/login.php", [
        'csrf_token' => $csrf, 'email' => $custEmail, 'password' => $password,
    ], $jar);
    check('customer login with cart -> dashboard', $r['code'] === 302);
    $r = http('GET', "$BASE/cart.php", null, $jar);
    check('cart survives customer login', $r['code'] === 200 && str_contains($r['body'], 'GHS'));

    // ---------- 7. shared throttle still works (admin path) ----------
    $jar = $jarBase . 't.txt';
    $blocked = false;
    for ($i = 0; $i < 6; $i++) {
        $r = http('GET', "$BASE/account/login.php", null, $jar);
        $csrf = csrfOf($r['body']);
        if ($csrf === null) { break; }
        $r = http('POST', "$BASE/account/login.php", [
            'csrf_token' => $csrf,
            'email' => 'throttle-' . bin2hex(random_bytes(3)) . '@x.com',
            'password' => 'wrong',
        ], $jar);
        if (str_contains($r['body'], 'Too many login attempts')) { $blocked = true; break; }
    }
    check('shared throttle blocks after 5 IP failures', $blocked);
} finally {
    $pdo->exec("DELETE FROM kj_users WHERE id IN ($custId, $admId)");
    $pdo->exec("DELETE FROM kj_login_attempts WHERE id > {$attBase}");
    // remove any leftover test carts for the session ids used (anonymous carts)
    foreach (glob($jarBase . '*') ?: [] as $f) { @unlink($f); }
}

echo "\n=== $PASS passed, $FAIL failed ===\n";
exit($FAIL > 0 ? 1 : 0);
