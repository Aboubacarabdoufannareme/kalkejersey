<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

// Cart lifecycle tests: a session must be able to start a new cart
// after a successful order, without touching the converted cart.
// CLI only. Cleans up all test data.

require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/helpers.php';
require_once __DIR__ . '/../app/models/CustomerAuth.php';
require_once __DIR__ . '/../app/models/CustomerAddress.php';
require_once __DIR__ . '/../app/models/Cart.php';

$pdo = (new Database())->connect();

$pass = 0; $fail = 0;
function check(string $label, bool $ok): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS  {$label}\n"; }
    else { $fail++; echo "FAIL  {$label}\n"; }
}

$stockBaseline = [];
foreach ($pdo->query("SELECT id, stock_quantity FROM kj_product_variants") as $v) {
    $stockBaseline[(int) $v['id']] = (int) $v['stock_quantity'];
}
$notifBase = (int) $pdo->query("SELECT COALESCE(MAX(id),0) FROM kj_notifications")->fetchColumn();
$moveBase = (int) $pdo->query("SELECT COALESCE(MAX(id),0) FROM kj_stock_movements")->fetchColumn();
$cartBaseline = (int) $pdo->query("SELECT COALESCE(MAX(id),0) FROM kj_carts")->fetchColumn();
$orderBaseline = (int) $pdo->query("SELECT COALESCE(MAX(id),0) FROM kj_orders")->fetchColumn();

// temp customer
$email = 'lc-cust@example.com';
$pdo->exec("DELETE FROM kj_users WHERE email='{$email}'");
$pdo->prepare("INSERT INTO kj_users (full_name,email,password_hash,role,is_active) VALUES ('LC','{$email}',:h,'customer',1)")
    ->execute(['h' => password_hash('TestPass123', PASSWORD_DEFAULT)]);
$custId = (int) $pdo->lastInsertId();
$addrModel = new CustomerAddress($pdo);
$addrModel->createAddress($custId, [
    'full_name' => 'LC', 'phone' => '0244', 'country' => 'Ghana',
    'region' => '', 'city' => 'Accra', 'address_line' => '1 Life Way',
    'delivery_notes' => '',
], true);
$savedAddrId = (int) $pdo->query("SELECT id FROM kj_addresses WHERE user_id={$custId}")->fetchColumn();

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
function tokenOf(string $html): string
{
    return preg_match('/name="checkout_token"[^>]*value="([a-f0-9]+)"/s', $html, $m) ? $m[1] : '';
}
function locOf(array $r): string
{
    return preg_match('/^Location:\s*(\S+)/mi', $r['head'], $m) ? trim($m[1]) : '';
}
function sessIdOf(string $jar): string
{
    $c = @file_get_contents($jar);
    return preg_match('/PHPSESSID\s+([a-z0-9]+)/i', (string) $c, $m) ? $m[1] : '';
}
function addToCart(string $jar, int $variantId, string $slug = 'real-madrid-home-jersey-2025-26'): void
{
    global $BASE;
    $r = http('GET', "$BASE/index.php?product={$slug}", null, $jar);
    $csrf = csrfOf($r['body']);
    http('POST', "$BASE/cart.php?action=add", [
        'csrf_token' => $csrf, 'variant_id' => $variantId, 'quantity' => 1,
        'product_slug' => $slug,
    ], $jar);
}
function checkoutFields(string $jar, array $extra = []): array
{
    global $BASE;
    $r = http('GET', "$BASE/checkout.php", null, $jar);
    return [
        'page' => $r,
        'post' => [
            'csrf_token' => csrfOf($r['body']),
            'checkout_token' => tokenOf($r['body']),
        ] + $extra,
    ];
}
$guestFields = [
    'full_name' => 'Guest Buyer', 'email' => 'guest2@example.com', 'phone' => '0200',
    'country' => 'Ghana', 'region' => '', 'city' => 'Kumasi',
    'delivery_address' => '7 Guest Lane', 'payment_method' => 'cash_on_delivery',
];

// ============ GUEST FLOW ============
$jarG = tempnam(sys_get_temp_dir(), 'lcg');
addToCart($jarG, 5);
$sessG1 = sessIdOf($jarG);
$cfG = checkoutFields($jarG, $guestFields);
$r = http('POST', "$BASE/checkout.php", $cfG['post'], $jarG);
$postG = $cfG['post'];
check('guest order placed', $r['code'] === 302 && str_contains(locOf($r), 'order.php'));
$sessG2 = sessIdOf($jarG);
check('session id rotated after order', $sessG2 !== '' && $sessG2 !== $sessG1);

$cartG1 = $pdo->query("SELECT * FROM kj_carts WHERE session_id='{$sessG1}'")->fetch();
check('converted cart preserved with old session id',
    $cartG1 && $cartG1['status'] === 'converted' && $cartG1['session_id'] === $sessG1);

// guest starts a NEW cart in the rotated session
addToCart($jarG, 6);
$sessG3 = sessIdOf($jarG);
$newCartG = $pdo->query("SELECT * FROM kj_carts WHERE session_id='{$sessG3}' AND status='active'")->fetch();
check('guest new active cart created after order', $newCartG !== false);
check('guest new cart has item', $newCartG
    && (int) $pdo->query("SELECT COUNT(*) FROM kj_cart_items WHERE cart_id={$newCartG['id']}")->fetchColumn() === 1);
$r = http('GET', "$BASE/cart.php", null, $jarG);
check('guest cart page shows new item', str_contains($r['body'], 'Real Madrid'));

// ============ FAILED CHECKOUT KEEPS CART ============
// fresh guest, add item, POST checkout missing email -> validation error
$jarF = tempnam(sys_get_temp_dir(), 'lcf');
addToCart($jarF, 7);
$cfF = checkoutFields($jarF, [
    'full_name' => 'Fail Case', 'phone' => '0200',
    'country' => 'Ghana', 'city' => 'Accra',
    'delivery_address' => '1 Fail St', 'payment_method' => 'cash_on_delivery',
    // email intentionally omitted
]);
$r = http('POST', "$BASE/checkout.php", $cfF['post'], $jarF);
check('failed checkout re-renders (no redirect to order)',
    $r['code'] === 200 && str_contains($r['body'], 'email'));
$sessF = sessIdOf($jarF);
$cartF = $pdo->query("SELECT * FROM kj_carts WHERE session_id='{$sessF}' AND status='active'")->fetch();
check('active cart survives failed checkout',
    $cartF !== false
    && (int) $pdo->query("SELECT COUNT(*) FROM kj_cart_items WHERE cart_id={$cartF['id']}")->fetchColumn() === 1);

// ============ IDEMPOTENT RESUBMIT ============
$orderScope = "customer_email IN ('lc-cust@example.com','guest2@example.com')";
$orderCountBefore = (int) $pdo->query("SELECT COUNT(*) FROM kj_orders WHERE id > {$orderBaseline} AND {$orderScope}")->fetchColumn();
// replay the exact same checkout POST (same token) in the guest jar
// whose order already succeeded — session rotated, cart empty.
$r = http('POST', "$BASE/checkout.php", $postG, $jarG);
// Stale-token replay must never reach order.php; it lands back on
// checkout (expired form) or cart (empty cart) — either is safe.
check('replayed checkout cannot create second order',
    $r['code'] === 302 && !str_contains(locOf($r), 'order.php'));
$orderCountAfter = (int) $pdo->query("SELECT COUNT(*) FROM kj_orders WHERE id > {$orderBaseline} AND {$orderScope}")->fetchColumn();
check('order count unchanged after replay', $orderCountAfter === $orderCountBefore);

// ============ CUSTOMER FLOW ============
$jarC = tempnam(sys_get_temp_dir(), 'lcj');
$r = http('GET', "$BASE/account/login.php", null, $jarC);
$csrf = csrfOf($r['body']);
http('POST', "$BASE/account/login.php", [
    'csrf_token' => $csrf, 'email' => $email, 'password' => 'TestPass123',
], $jarC);
addToCart($jarC, 8);
$sessC1 = sessIdOf($jarC);
// customer checkout with saved address
$r = http('GET', "$BASE/checkout.php", null, $jarC);
$csrf = csrfOf($r['body']);
$postC = [
    'csrf_token' => $csrf,
    'checkout_token' => tokenOf($r['body']),
    'saved_address_id' => (string) $savedAddrId,
    'email' => $email, 'payment_method' => 'cash_on_delivery',
];
$r = http('POST', "$BASE/checkout.php", $postC, $jarC);
check('customer saved-address order placed', $r['code'] === 302 && str_contains(locOf($r), 'order.php'));
$sessC2 = sessIdOf($jarC);
check('customer session id rotated', $sessC2 !== $sessC1);
$cartC1 = $pdo->query("SELECT * FROM kj_carts WHERE session_id='{$sessC1}'")->fetch();
check('customer converted cart preserved', $cartC1 && $cartC1['status'] === 'converted');
$orderC = $pdo->query("SELECT * FROM kj_orders WHERE user_id={$custId} ORDER BY id DESC LIMIT 1")->fetch();
check('customer order linked + snapshot ok',
    $orderC && (int) $orderC['address_id'] === $savedAddrId
    && $orderC['delivery_city'] === 'Accra');

// customer still authenticated after rotation + can add to new cart
addToCart($jarC, 9);
$sessC3 = sessIdOf($jarC);
$newCartC = $pdo->query("SELECT * FROM kj_carts WHERE session_id='{$sessC3}' AND status='active'")->fetch();
check('customer new active cart after order', $newCartC !== false);
$r = http('GET', "$BASE/account/index.php", null, $jarC);
check('customer still logged in after rotation', $r['code'] === 200 && str_contains($r['body'], 'LC'));

// ============ CONCURRENT CART CREATION ============
// Two simultaneous add requests on a fresh session: PHP session
// locking serializes them; UNIQUE(session_id) is the backstop.
$jarX = tempnam(sys_get_temp_dir(), 'lcx');
$r = http('GET', "$BASE/index.php?product=real-madrid-home-jersey-2025-26", null, $jarX);
$csrfX = csrfOf($r['body']);
$sessX = sessIdOf($jarX);
$urls = [];
for ($i = 0; $i < 2; $i++) {
    $ch = curl_init("$BASE/cart.php?action=add");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'csrf_token' => $csrfX, 'variant_id' => 10, 'quantity' => 1,
            'product_slug' => 'real-madrid-home-jersey-2025-26',
        ]),
        CURLOPT_COOKIEJAR => $jarX,
        CURLOPT_COOKIEFILE => $jarX,
        CURLOPT_TIMEOUT => 20,
    ]);
    $urls[] = $ch;
}
$mh = curl_multi_init();
foreach ($urls as $ch) { curl_multi_add_handle($mh, $ch); }
do { curl_multi_exec($mh, $running); curl_multi_select($mh); } while ($running > 0);
foreach ($urls as $ch) { curl_multi_remove_handle($mh, $ch); curl_close($ch); }
curl_multi_close($mh);
$activeForX = (int) $pdo->query("SELECT COUNT(*) FROM kj_carts WHERE session_id='{$sessX}' AND status='active'")->fetchColumn();
if ($activeForX !== 1) {
    echo "DEBUG sessX='{$sessX}' active={$activeForX}\n";
    echo "DEBUG jarX=" . @file_get_contents($jarX) . "\n";
}
check('concurrent adds yield exactly one active cart', $activeForX === 1);

// model-level: repeated getOrCreateCart returns the same cart
$cartModel = new Cart($pdo);
$id1 = $cartModel->getOrCreateCart('race-test-sess');
$id2 = $cartModel->getOrCreateCart('race-test-sess');
check('getOrCreateCart idempotent for same session', $id1 === $id2);
$pdo->exec("DELETE FROM kj_cart_items WHERE cart_id IN ({$id1})");
$pdo->exec("DELETE FROM kj_carts WHERE session_id='race-test-sess'");

// ============ CLEANUP ============
// Fixture-scoped only: orders are identified by the fixture customer
// emails used in this suite's checkouts.
$orderIds = [];
foreach ($pdo->query("SELECT id FROM kj_orders WHERE id > {$orderBaseline} AND customer_email IN ('lc-cust@example.com','guest2@example.com')") as $r) {
    $orderIds[] = (int) $r['id'];
}
if ($orderIds) {
    $in = implode(',', $orderIds);
    // Notifications/movements use SET NULL order FKs — delete first.
    $pdo->exec("DELETE FROM kj_notifications WHERE id > {$notifBase} AND order_id IN ($in)");
    $pdo->exec("DELETE FROM kj_stock_movements WHERE id > {$moveBase} AND order_id IN ($in)");
    $pdo->exec("DELETE FROM kj_order_status_history WHERE order_id IN ($in)");
    $pdo->exec("DELETE FROM kj_payments WHERE order_id IN ($in)");
    $pdo->exec("DELETE FROM kj_order_items WHERE order_id IN ($in)");
    $pdo->exec("DELETE FROM kj_orders WHERE id IN ($in)");
}
$pdo->exec("DELETE FROM kj_addresses WHERE user_id={$custId}");
$pdo->exec("DELETE FROM kj_users WHERE id={$custId}");
foreach ($stockBaseline as $vid => $qty) {
    $pdo->exec("UPDATE kj_product_variants SET stock_quantity={$qty} WHERE id={$vid}");
}
// Carts: only rows owned by this suite — fixture user, known test
// session, or PHP session ids recovered from this run's cookie jars.
$cartSessionIds = ['race-test-sess'];
foreach ([$jarG, $jarF, $jarC, $jarX] as $j) {
    if (!is_file($j)) { continue; }
    foreach (file($j) as $line) {
        $p = preg_split('/\s+/', trim($line));
        if (isset($p[5], $p[6]) && $p[5] === 'PHPSESSID' && preg_match('/^[a-zA-Z0-9,-]{20,64}$/', $p[6])) {
            $cartSessionIds[] = $p[6];
        }
    }
}
$cartSessIn = "'" . implode("','", array_map(function ($s) {
    return str_replace("'", '', $s);
}, array_unique($cartSessionIds))) . "'";
$pdo->exec("DELETE ci FROM kj_cart_items ci JOIN kj_carts c ON c.id=ci.cart_id
    WHERE c.id > {$cartBaseline} AND (c.user_id = {$custId} OR c.session_id IN ({$cartSessIn}))");
$pdo->exec("DELETE FROM kj_carts WHERE id > {$cartBaseline}
    AND (user_id = {$custId} OR session_id IN ({$cartSessIn}))");
foreach ([$jarG, $jarF, $jarC, $jarX] as $j) { @unlink($j); }

echo "\n=== CART LIFECYCLE TESTS: {$pass} passed, {$fail} failed ===\n";
