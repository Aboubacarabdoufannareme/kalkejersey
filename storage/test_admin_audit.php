<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

// M3 tests: admin audit logging for product/category mutations and
// admin login outcomes. Fixture-scoped cleanup only — never touches
// legitimate audit rows except this suite's own fixtures.

require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/helpers.php';

$pdo = (new Database())->connect();

$pass = 0; $fail = 0;
function check(string $label, bool $ok): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS  {$label}\n"; }
    else { $fail++; echo "FAIL  {$label}\n"; }
}

// ---------- fixtures ----------
$adminEmail = 'aa-admin@test.local';
$custEmail = 'aa-cust@test.local';
$ghostEmail = 'aa-ghost@test.local';
$password = 'TestPass123!';
$hash = password_hash($password, PASSWORD_DEFAULT);

$pdo->exec("DELETE FROM kj_users WHERE email IN ('{$adminEmail}','{$custEmail}')");
$pdo->prepare("INSERT INTO kj_users (full_name,email,password_hash,role,is_active) VALUES ('AA Admin','{$adminEmail}',:h,'admin',1)")
    ->execute(['h' => $hash]);
$adminId = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO kj_users (full_name,email,password_hash,role,is_active) VALUES ('AA Cust','{$custEmail}',:h,'customer',1)")
    ->execute(['h' => $hash]);
$custId = (int) $pdo->lastInsertId();

$auditBase = (int) $pdo->query("SELECT COALESCE(MAX(id),0) FROM kj_admin_activity")->fetchColumn();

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
function auditCount(PDO $pdo, string $where): int
{
    return (int) $pdo->query("SELECT COUNT(*) FROM kj_admin_activity WHERE {$where}")->fetchColumn();
}

// ---------- 1. failed admin login is audited (no actor) ----------
$jarBad = tempnam(sys_get_temp_dir(), 'aabad');
$r = http('GET', "$BASE/admin/login.php", null, $jarBad);
$csrfBad = csrfOf($r['body']);
$r = http('POST', "$BASE/admin/login.php", [
    'csrf_token' => $csrfBad, 'email' => $adminEmail, 'password' => 'WrongPass!',
], $jarBad);
check('bad admin login rejected', str_contains($r['body'], 'Invalid email or password') || $r['code'] === 200);
$failRows = $pdo->query("SELECT * FROM kj_admin_activity
    WHERE action='admin.login_failed' AND details LIKE '%{$adminEmail}%'")->fetchAll(PDO::FETCH_ASSOC);
check('failed admin login audited', count($failRows) === 1);
check('failed login has NULL actor + no password material',
    $failRows !== [] && $failRows[0]['admin_user_id'] === null
    && !str_contains((string) $failRows[0]['details'], 'WrongPass')
    && str_contains((string) $failRows[0]['details'], 'attempted_email='));

// Unknown-email failure is also audited with NULL actor.
$r = http('POST', "$BASE/admin/login.php", [
    'csrf_token' => csrfOf($r['body']), 'email' => $ghostEmail, 'password' => 'x',
], $jarBad);
check('unknown-email failure audited',
    auditCount($pdo, "action='admin.login_failed' AND details LIKE '%{$ghostEmail}%'") === 1);

// ---------- 2. successful admin login is audited ----------
$jarA = tempnam(sys_get_temp_dir(), 'aaadm');
$r = http('GET', "$BASE/admin/login.php", null, $jarA);
$csrfA = csrfOf($r['body']);
$r = http('POST', "$BASE/admin/login.php", [
    'csrf_token' => $csrfA, 'email' => $adminEmail, 'password' => $password,
], $jarA);
check('admin login succeeds', $r['code'] === 302 && str_contains(locOf($r), 'index.php'));
check('successful login audited once',
    auditCount($pdo, "action='admin.login' AND admin_user_id={$adminId}") === 1);

// ---------- 3. product create/update/toggle audited ----------
$r = http('GET', "$BASE/admin/product-form.php", null, $jarA);
$csrfP = csrfOf($r['body']);
$productPost = [
    'csrf_token' => $csrfP, 'save_product' => '1',
    'name' => 'AA Audit Jersey', 'category_id' => '0',
    'description' => 'audit test', 'is_active' => '1',
    'variants' => [
        'fan-M' => ['price' => '120', 'stock' => '7', 'low_stock' => '2',
                    'sku' => 'AA-AUDIT-FAN-M', 'is_active' => '1'],
    ],
];
$r = http('POST', "$BASE/admin/product-form.php", $productPost, $jarA);
check('product create POST redirects', $r['code'] === 302);
$prodId = (int) $pdo->query("SELECT id FROM kj_products WHERE slug='aa-audit-jersey'")->fetchColumn();
check('product fixture exists', $prodId > 0);
check('product.created audited',
    auditCount($pdo, "action='product.created' AND target_type='product' AND target_id={$prodId}") === 1);

// Update via the same form (edit mode).
$r = http('GET', "$BASE/admin/product-form.php?id={$prodId}", null, $jarA);
$csrfP2 = csrfOf($r['body']);
$updPost = $productPost;
$updPost['csrf_token'] = $csrfP2;
$updPost['name'] = 'AA Audit Jersey v2';
$r = http('POST', "$BASE/admin/product-form.php?id={$prodId}", $updPost, $jarA);
check('product update POST redirects', $r['code'] === 302);
check('product.updated audited',
    auditCount($pdo, "action='product.updated' AND target_id={$prodId}") === 1);

// Toggle deactivate then reactivate via product-action.php.
$r = http('GET', "$BASE/admin/products.php", null, $jarA);
$csrfT = csrfOf($r['body']);
$r = http('POST', "$BASE/admin/product-action.php", [
    'csrf_token' => $csrfT, 'product_id' => $prodId, 'action' => 'toggle',
], $jarA);
check('product deactivate audited',
    auditCount($pdo, "action='product.deactivated' AND target_id={$prodId}") === 1);
$r = http('GET', "$BASE/admin/products.php", null, $jarA);
$csrfT2 = csrfOf($r['body']);
$r = http('POST', "$BASE/admin/product-action.php", [
    'csrf_token' => $csrfT2, 'product_id' => $prodId, 'action' => 'toggle',
], $jarA);
check('product activate audited',
    auditCount($pdo, "action='product.activated' AND target_id={$prodId}") === 1);

// Failed validation must NOT create a success audit entry.
$beforeCreated = auditCount($pdo, "action='product.created' AND target_id={$prodId}");
$r = http('GET', "$BASE/admin/product-form.php", null, $jarA);
$csrfBad2 = csrfOf($r['body']);
$badPost = $productPost;
$badPost['csrf_token'] = $csrfBad2;
$badPost['name'] = '';
$r = http('POST', "$BASE/admin/product-form.php", $badPost, $jarA);
check('invalid product save rejected', $r['code'] === 200 && str_contains($r['body'], 'required') || str_contains($r['body'], 'Name'));
check('no audit entry for failed validation',
    auditCount($pdo, "action='product.created' AND target_id={$prodId}") === $beforeCreated
    && auditCount($pdo, "action='product.updated' AND target_id={$prodId}") === 1);

// ---------- 4. category create/update/toggle audited ----------
$r = http('GET', "$BASE/admin/categories.php", null, $jarA);
$csrfC = csrfOf($r['body']);
$r = http('POST', "$BASE/admin/categories.php", [
    'csrf_token' => $csrfC, 'action' => 'save',
    'name' => 'AA Audit Cat', 'description' => '', 'is_active' => '1',
], $jarA);
check('category create POST redirects', $r['code'] === 302);
$catId = (int) $pdo->query("SELECT id FROM kj_categories WHERE slug='aa-audit-cat'")->fetchColumn();
check('category fixture exists', $catId > 0);
check('category.created audited',
    auditCount($pdo, "action='category.created' AND target_type='category' AND target_id={$catId}") === 1);

// Update.
$r = http('GET', "$BASE/admin/categories.php?edit={$catId}", null, $jarA);
$csrfC2 = csrfOf($r['body']);
$r = http('POST', "$BASE/admin/categories.php", [
    'csrf_token' => $csrfC2, 'action' => 'save', 'category_id' => $catId,
    'name' => 'AA Audit Cat v2', 'description' => 'x', 'is_active' => '1',
], $jarA);
check('category.update audited',
    auditCount($pdo, "action='category.updated' AND target_id={$catId}") === 1);

// Toggle off.
$r = http('GET', "$BASE/admin/categories.php", null, $jarA);
$csrfC3 = csrfOf($r['body']);
$r = http('POST', "$BASE/admin/categories.php", [
    'csrf_token' => $csrfC3, 'action' => 'toggle', 'category_id' => $catId,
], $jarA);
check('category.deactivated audited',
    auditCount($pdo, "action='category.deactivated' AND target_id={$catId}") === 1);

// ---------- 5. customer login generates NO admin login event ----------
$jarCu = tempnam(sys_get_temp_dir(), 'aa cust');
$r = http('GET', "$BASE/account/login.php", null, $jarCu);
$csrfCu = csrfOf($r['body']);
$r = http('POST', "$BASE/account/login.php", [
    'csrf_token' => $csrfCu, 'email' => $custEmail, 'password' => $password,
], $jarCu);
check('customer login succeeds', $r['code'] === 302);
check('customer login creates no admin login event',
    auditCount($pdo, "action LIKE 'admin.login%' AND details LIKE '%{$custEmail}%'") === 0);

// ---------- 6. no duplicate audit entries ----------
check('exactly one admin.login for fixture admin',
    auditCount($pdo, "action='admin.login' AND admin_user_id={$adminId}") === 1);
check('exactly one product.created for fixture product',
    auditCount($pdo, "action='product.created' AND target_id={$prodId}") === 1);

// ---------- cleanup ----------
// Fixture audit rows only: this suite's admin id, plus NULL-actor
// login rows whose details carry this suite's fixture emails.
$pdo->exec("DELETE FROM kj_admin_activity WHERE admin_user_id = {$adminId}");
$pdo->exec("DELETE FROM kj_admin_activity WHERE admin_user_id IS NULL
    AND (details LIKE '%aa-admin@test.local%' OR details LIKE '%aa-ghost@test.local%')");
$pdo->exec("DELETE FROM kj_product_images WHERE product_id = {$prodId}");
$pdo->exec("DELETE FROM kj_product_variants WHERE product_id = {$prodId}");
$pdo->exec("DELETE FROM kj_products WHERE id = {$prodId}");
$pdo->exec("DELETE FROM kj_categories WHERE id = {$catId}");
$pdo->exec("DELETE FROM kj_users WHERE id IN ({$adminId},{$custId})");
foreach ([$jarBad, $jarA, $jarCu] as $j) { @unlink($j); }

echo "\n=== ADMIN AUDIT TESTS: {$pass} passed, {$fail} failed ===\n";
exit($fail === 0 ? 0 : 1);
