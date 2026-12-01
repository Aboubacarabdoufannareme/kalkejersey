<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

// Stage D tests: CustomerAddress model + checkout integration.
// CLI only. Creates temp customers/addresses/orders and cleans up.

require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/helpers.php';
require_once __DIR__ . '/../app/models/CustomerAuth.php';
require_once __DIR__ . '/../app/models/CustomerAddress.php';
require_once __DIR__ . '/../app/models/Order.php';

$pdo = (new Database())->connect();
$addr = new CustomerAddress($pdo);
$auth = new CustomerAuth($pdo);

// Baselines for cleanup: stock levels and highest cart id.
$stockBaseline = [];
foreach ($pdo->query("SELECT id, stock_quantity FROM kj_product_variants") as $v) {
    $stockBaseline[(int) $v['id']] = (int) $v['stock_quantity'];
}
$cartBaseline = (int) $pdo->query("SELECT COALESCE(MAX(id),0) FROM kj_carts")->fetchColumn();
$notifBase = (int) $pdo->query("SELECT COALESCE(MAX(id),0) FROM kj_notifications")->fetchColumn();
$moveBase = (int) $pdo->query("SELECT COALESCE(MAX(id),0) FROM kj_stock_movements")->fetchColumn();

$pass = 0; $fail = 0;
function check(string $label, bool $ok): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS  {$label}\n"; }
    else { $fail++; echo "FAIL  {$label}\n"; }
}

$emailA = 'sd-a@example.com';
$emailB = 'sd-b@example.com';
$pdo->exec("DELETE FROM kj_users WHERE email IN ('{$emailA}','{$emailB}')");

$hash = password_hash('TestPass123', PASSWORD_DEFAULT);
$pdo->prepare("INSERT INTO kj_users (full_name,email,password_hash,role,is_active) VALUES ('Addr A','{$emailA}',:h,'customer',1)")
    ->execute(['h' => $hash]);
$idA = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO kj_users (full_name,email,password_hash,role,is_active) VALUES ('Addr B','{$emailB}',:h,'customer',1)")
    ->execute(['h' => $hash]);
$idB = (int) $pdo->lastInsertId();

$valid = [
    'full_name' => 'Addr A', 'phone' => '0244000001',
    'country' => 'Ghana', 'region' => '', 'city' => 'Accra',
    'address_line' => '12 Oxford Street', 'delivery_notes' => '',
];

// ---------- validation ----------
[$d, $e] = CustomerAddress::validate([]);
check('validate rejects empty required fields', $e !== []);
[$d, $e] = CustomerAddress::validate($valid);
check('validate accepts good data', $e === [] && $d['city'] === 'Accra');

// ---------- create ----------
$r = $addr->createAddress($idA, $d, true);
check('create default address', $r['success'] === true);
$addrA1 = (int) $pdo->query("SELECT id FROM kj_addresses WHERE user_id={$idA} ORDER BY id LIMIT 1")->fetchColumn();
check('first address is default', (int) $pdo->query("SELECT is_default FROM kj_addresses WHERE id={$addrA1}")->fetchColumn() === 1);

$r = $addr->createAddress($idA, array_merge($d, ['city' => 'Kumasi', 'address_line' => '5 Lake Road']), false);
check('create second address', $r['success'] === true);
$addrA2 = (int) $pdo->query("SELECT id FROM kj_addresses WHERE user_id={$idA} ORDER BY id DESC LIMIT 1")->fetchColumn();

$r = $addr->createAddress($idB, array_merge($d, ['full_name' => 'Addr B']), false);
check('customer B creates address', $r['success'] === true);
$addrB1 = (int) $pdo->query("SELECT id FROM kj_addresses WHERE user_id={$idB} LIMIT 1")->fetchColumn();

check('getAddresses returns own only', count($addr->getAddresses($idA)) === 2
    && count($addr->getAddresses($idB)) === 1);
check('getAddress own ok', $addr->getAddress($idA, $addrA1) !== null);
check('getAddress foreign returns null', $addr->getAddress($idA, $addrB1) === null);
check('getAddress missing returns null', $addr->getAddress($idA, 999999) === null);

// ---------- set default (atomic single default) ----------
$r = $addr->setDefaultAddress($idA, $addrA2);
check('setDefault succeeds', $r['success'] === true);
check('old default cleared', (int) $pdo->query("SELECT is_default FROM kj_addresses WHERE id={$addrA1}")->fetchColumn() === 0);
check('new default set', (int) $pdo->query("SELECT is_default FROM kj_addresses WHERE id={$addrA2}")->fetchColumn() === 1);
check('exactly one default for A', (int) $pdo->query("SELECT COUNT(*) FROM kj_addresses WHERE user_id={$idA} AND is_default=1")->fetchColumn() === 1);

// rapid sequential switches still leave one default
$addr->setDefaultAddress($idA, $addrA1);
$addr->setDefaultAddress($idA, $addrA2);
check('concurrent-style switches keep one default', (int) $pdo->query("SELECT COUNT(*) FROM kj_addresses WHERE user_id={$idA} AND is_default=1")->fetchColumn() === 1);

// ---------- ownership on mutations ----------
check('setDefault foreign fails', $addr->setDefaultAddress($idA, $addrB1)['success'] === false);
check('update foreign fails', $addr->updateAddress($idA, $addrB1, $d, false)['success'] === false);
check('delete foreign fails', $addr->deleteAddress($idA, $addrB1)['success'] === false);
check('foreign address untouched', $addr->getAddress($idB, $addrB1) !== null);

// ---------- update own ----------
$r = $addr->updateAddress($idA, $addrA1, array_merge($d, ['city' => 'Tema']), false);
check('update own address', $r['success'] === true
    && $addr->getAddress($idA, $addrA1)['city'] === 'Tema');
// restoring city for later checkout test
$addr->updateAddress($idA, $addrA1, $d, false);

// ---------- delete default promotes newest remaining ----------
// A2 is default; create A3 then delete A2 -> A3 (newest) promoted.
$addr->createAddress($idA, array_merge($d, ['address_line' => '9 Ring Road']), true); // clears A2 default, A3 default
$addrA3 = (int) $pdo->query("SELECT id FROM kj_addresses WHERE user_id={$idA} ORDER BY id DESC LIMIT 1")->fetchColumn();
$addr->deleteAddress($idA, $addrA3); // delete the default
$defaults = $pdo->query("SELECT id FROM kj_addresses WHERE user_id={$idA} AND is_default=1")->fetchAll(PDO::FETCH_COLUMN);
check('delete default promotes newest remaining', count($defaults) === 1 && (int) $defaults[0] === $addrA2);

// delete remaining -> no default left
$addr->deleteAddress($idA, $addrA1);
$addr->deleteAddress($idA, $addrA2);
check('no default after deleting all', (int) $pdo->query("SELECT COUNT(*) FROM kj_addresses WHERE user_id={$idA}")->fetchColumn() === 0);

// recreate clean pair for HTTP tests
$addr->createAddress($idA, array_merge($d, ['city' => 'Accra', 'address_line' => '12 Oxford Street']), true); // GH Accra -> 50.00
$httpAddrA = (int) $pdo->query("SELECT id FROM kj_addresses WHERE user_id={$idA} ORDER BY id DESC LIMIT 1")->fetchColumn();
$addr->createAddress($idA, array_merge($d, ['city' => 'Kumasi', 'address_line' => '5 Lake Road']), false);
$httpAddrA2 = (int) $pdo->query("SELECT id FROM kj_addresses WHERE user_id={$idA} ORDER BY id DESC LIMIT 1")->fetchColumn();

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
    // checkout_token input spans multiple lines in the view
    return preg_match('/name="checkout_token"[^>]*value="([a-f0-9]+)"/s', $html, $m) ? $m[1] : '';
}
function locOf(array $r): string
{
    return preg_match('/^Location:\s*(\S+)/mi', $r['head'], $m) ? trim($m[1]) : '';
}

$jarA = tempnam(sys_get_temp_dir(), 'cja');
$jarB = tempnam(sys_get_temp_dir(), 'cjb');
$jarG = tempnam(sys_get_temp_dir(), 'cjg1');

// login customer A via HTTP
$r = http('GET', "$BASE/account/login.php", null, $jarA);
$csrf = csrfOf($r['body']);
check('login page has csrf', $csrf !== '');
$r = http('POST', "$BASE/account/login.php", [
    'csrf_token' => $csrf, 'email' => $emailA, 'password' => 'TestPass123',
], $jarA);
check('HTTP login A', $r['code'] === 302 && str_contains(locOf($r), 'index.php'));

// login B (for cross-customer attack)
$r = http('GET', "$BASE/account/login.php", null, $jarB);
$csrfB = csrfOf($r['body']);
$r = http('POST', "$BASE/account/login.php", [
    'csrf_token' => $csrfB, 'email' => $emailB, 'password' => 'TestPass123',
], $jarB);

// checkout page shows saved addresses for A
$r = http('GET', "$BASE/checkout.php", null, $jarA);
check('checkout redirects empty cart to cart.php', str_contains(locOf($r), 'cart.php'));

// seed a cart for A: add variant 1 via cart.php?action=add
$r = http('GET', "$BASE/index.php?product=real-madrid-home-jersey-2025-26", null, $jarA);
$csrf = csrfOf($r['body']);
$r = http('POST', "$BASE/cart.php?action=add", [
    'csrf_token' => $csrf, 'variant_id' => 1, 'quantity' => 1,
    'product_slug' => 'real-madrid-home-jersey-2025-26',
], $jarA);
check('add to cart A', $r['code'] === 302);

$r = http('GET', "$BASE/checkout.php", null, $jarA);
check('checkout page loads for A', $r['code'] === 200);
check('saved-address radio present', str_contains($r['body'], 'saved_address_id'));
check('saved address options listed',
    str_contains($r['body'], 'name="saved_address_id"')
    && str_contains($r['body'], 'Addr A'));
$ctok = tokenOf($r['body']);
$csrf = csrfOf($r['body']);

// POST checkout selecting saved address A1 (Accra -> 50.00)
$r = http('POST', "$BASE/checkout.php", [
    'csrf_token' => $csrf, 'checkout_token' => $ctok,
    'saved_address_id' => (string) $httpAddrA,
    'email' => $emailA, 'payment_method' => 'cash_on_delivery',
], $jarA);
check('checkout with saved address redirects to order', $r['code'] === 302 && str_contains(locOf($r), 'order.php'));

$orderA = $pdo->query("SELECT * FROM kj_orders WHERE user_id={$idA} ORDER BY id DESC LIMIT 1")->fetch();
check('order created for customer A', $orderA !== false);
if ($orderA) {
    check('order address_id set', (int) $orderA['address_id'] === $httpAddrA);
    check('order delivery snapshot = saved address',
        $orderA['customer_name'] === 'Addr A'
        && $orderA['delivery_city'] === 'Accra'
        && $orderA['delivery_address'] === '12 Oxford Street'
        && $orderA['customer_phone'] === '0244000001');
    check('shipping fee resolved for Accra (50.00)', (float) $orderA['shipping_fee'] === 50.00);
    check('total = 120 + 50', (float) $orderA['total_amount'] === 170.00);
}
$orderIdA = $orderA ? (int) $orderA['id'] : 0;

// NOTE: kj_carts.session_id is UNIQUE and a converted cart keeps the
// session id, so a session cannot start a second cart. Logout +
// login regenerates the PHP session id (pre-existing behavior).
$r = http('GET', "$BASE/account/index.php", null, $jarA);
$csrfOut = csrfOf($r['body']);
http('POST', "$BASE/account/logout.php", ['csrf_token' => $csrfOut], $jarA);
$r = http('GET', "$BASE/account/login.php", null, $jarA);
$csrfB2 = csrfOf($r['body']);
http('POST', "$BASE/account/login.php", [
    'csrf_token' => $csrfB2, 'email' => $emailA, 'password' => 'TestPass123',
], $jarA);

// --- cross-customer address attack: A uses B's address id ---
// fresh cart for A
$r = http('GET', "$BASE/index.php?product=real-madrid-home-jersey-2025-26", null, $jarA);
$csrf = csrfOf($r['body']);
http('POST', "$BASE/cart.php?action=add", [
    'csrf_token' => $csrf, 'variant_id' => 2, 'quantity' => 1,
    'product_slug' => 'real-madrid-home-jersey-2025-26',
], $jarA);
$r = http('GET', "$BASE/checkout.php", null, $jarA);
$ctok = tokenOf($r['body']); $csrf = csrfOf($r['body']);
$r = http('POST', "$BASE/checkout.php", [
    'csrf_token' => $csrf, 'checkout_token' => $ctok,
    'saved_address_id' => (string) $addrB1, // B's address!
    'full_name' => 'Manual Entry', 'email' => $emailA, 'phone' => '0555',
    'country' => 'Ghana', 'region' => '', 'city' => 'Accra',
    'delivery_address' => '1 Manual Way', 'payment_method' => 'cash_on_delivery',
], $jarA);
$lastOrder = $pdo->query("SELECT * FROM kj_orders WHERE user_id={$idA} ORDER BY id DESC LIMIT 1")->fetch();
check('foreign saved_address_id ignored (manual used, address_id NULL)',
    $lastOrder && $lastOrder['id'] != $orderIdA
    && $lastOrder['address_id'] === null
    && $lastOrder['delivery_address'] === '1 Manual Way'
    && $lastOrder['customer_name'] === 'Manual Entry');
$orderIdA2 = $lastOrder ? (int) $lastOrder['id'] : 0;

// --- snapshot preserved: edit saved address after order ---
$addr->updateAddress($idA, $httpAddrA, array_merge($valid, ['city' => 'Tamale', 'address_line' => '99 Changed Rd']), false);
$snap = $pdo->query("SELECT delivery_city, delivery_address FROM kj_orders WHERE id={$orderIdA}")->fetch();
check('order snapshot unchanged after address edit',
    $snap['delivery_city'] === 'Accra' && $snap['delivery_address'] === '12 Oxford Street');
$addr->updateAddress($idA, $httpAddrA, array_merge($valid, ['city' => 'Accra', 'address_line' => '12 Oxford Street']), false);

// --- guest checkout unchanged (fresh jar: guest session got a
// converted cart too, and guests cannot re-login) ---
$jarG2 = tempnam(sys_get_temp_dir(), 'cjg2');
$jarGuestOld = $jarG;
$jarG = $jarG2;
$r = http('GET', "$BASE/index.php?product=real-madrid-home-jersey-2025-26", null, $jarG);
$csrf = csrfOf($r['body']);
http('POST', "$BASE/cart.php?action=add", [
    'csrf_token' => $csrf, 'variant_id' => 3, 'quantity' => 1,
    'product_slug' => 'real-madrid-home-jersey-2025-26',
], $jarG);
$r = http('GET', "$BASE/checkout.php", null, $jarG);
check('guest checkout has no saved-address UI', !str_contains($r['body'], 'saved_address_id'));
$ctok = tokenOf($r['body']); $csrf = csrfOf($r['body']);
$r = http('POST', "$BASE/checkout.php", [
    'csrf_token' => $csrf, 'checkout_token' => $ctok,
    'full_name' => 'Guest Buyer', 'email' => 'guest@example.com', 'phone' => '0200',
    'country' => 'Ghana', 'region' => '', 'city' => 'Kumasi',
    'delivery_address' => '7 Guest Lane', 'payment_method' => 'cash_on_delivery',
], $jarG);
$guestOrder = $pdo->query("SELECT * FROM kj_orders WHERE user_id IS NULL ORDER BY id DESC LIMIT 1")->fetch();
check('guest order placed user_id NULL address_id NULL',
    $guestOrder && $guestOrder['user_id'] === null && $guestOrder['address_id'] === null
    && (float) $guestOrder['shipping_fee'] === 100.00); // Kumasi -> wildcard 100

// --- shipping zone still enforced via saved address ---
// A's second saved address is Kumasi; order with it -> 100.00
// (logout + login again: previous order converted that session's cart)
$r = http('GET', "$BASE/account/index.php", null, $jarA);
$csrfOut = csrfOf($r['body']);
http('POST', "$BASE/account/logout.php", ['csrf_token' => $csrfOut], $jarA);
$r = http('GET', "$BASE/account/login.php", null, $jarA);
$csrfB3 = csrfOf($r['body']);
http('POST', "$BASE/account/login.php", [
    'csrf_token' => $csrfB3, 'email' => $emailA, 'password' => 'TestPass123',
], $jarA);
$r = http('GET', "$BASE/index.php?product=real-madrid-home-jersey-2025-26", null, $jarA);
$csrf = csrfOf($r['body']);
http('POST', "$BASE/cart.php?action=add", [
    'csrf_token' => $csrf, 'variant_id' => 4, 'quantity' => 1,
    'product_slug' => 'real-madrid-home-jersey-2025-26',
], $jarA);
$r = http('GET', "$BASE/checkout.php", null, $jarA);
$ctok = tokenOf($r['body']); $csrf = csrfOf($r['body']);
$r = http('POST', "$BASE/checkout.php", [
    'csrf_token' => $csrf, 'checkout_token' => $ctok,
    'saved_address_id' => (string) $httpAddrA2,
    'email' => $emailA, 'payment_method' => 'cash_on_delivery',
], $jarA);
$kumasiOrder = $pdo->query("SELECT * FROM kj_orders WHERE user_id={$idA} AND delivery_city='Kumasi' ORDER BY id DESC LIMIT 1")->fetch();
check('saved Kumasi address resolves 100.00 fee',
    $kumasiOrder && (float) $kumasiOrder['shipping_fee'] === 100.00
    && (int) $kumasiOrder['address_id'] === $httpAddrA2);
$orderIdA3 = $kumasiOrder ? (int) $kumasiOrder['id'] : 0;

// --- unauthenticated access to addresses page ---
$r = http('GET', "$BASE/account/addresses.php", null, tempnam(sys_get_temp_dir(), 'cju'));
check('addresses.php requires login', $r['code'] === 302 && str_contains(locOf($r), 'login.php'));

// --- cleanup ---
$orderIds = array_filter([$orderIdA, $orderIdA2, $orderIdA3, $guestOrder ? (int) $guestOrder['id'] : 0]);
$in = $orderIds ? implode(',', $orderIds) : '0';
// Notifications/movements use SET NULL order FKs — delete fixture-linked
// rows before the orders they reference.
if ($orderIds) {
    $pdo->exec("DELETE FROM kj_notifications WHERE id > {$notifBase} AND order_id IN ({$in})");
    $pdo->exec("DELETE FROM kj_stock_movements WHERE id > {$moveBase} AND order_id IN ({$in})");
    $pdo->exec("DELETE FROM kj_order_status_history WHERE order_id IN ({$in})");
    $pdo->exec("DELETE FROM kj_payments WHERE order_id IN ({$in})");
    $pdo->exec("DELETE FROM kj_order_items WHERE order_id IN ({$in})");
    $pdo->exec("DELETE FROM kj_orders WHERE id IN ({$in})");
}
$pdo->exec("DELETE FROM kj_addresses WHERE user_id IN ({$idA},{$idB})");
$pdo->exec("DELETE FROM kj_users WHERE id IN ({$idA},{$idB})");
// restore stock deducted by test orders
foreach ($stockBaseline as $vid => $qty) {
    $pdo->exec("UPDATE kj_product_variants SET stock_quantity={$qty} WHERE id={$vid}");
}
// Carts: only rows owned by this suite — fixture users or PHP session
// ids recovered from this run's cookie jars.
$cartSessionIds = [];
foreach ([$jarA, $jarB, $jarG, $jarGuestOld] as $j) {
    if (!is_file($j)) { continue; }
    foreach (file($j) as $line) {
        $p = preg_split('/\s+/', trim($line));
        if (isset($p[5], $p[6]) && $p[5] === 'PHPSESSID' && preg_match('/^[a-zA-Z0-9,-]{20,64}$/', $p[6])) {
            $cartSessionIds[] = $p[6];
        }
    }
}
if ($cartSessionIds) {
    $cartSessIn = "'" . implode("','", array_map(function ($s) {
        return str_replace("'", '', $s);
    }, array_unique($cartSessionIds))) . "'";
    $pdo->exec("DELETE ci FROM kj_cart_items ci JOIN kj_carts c ON c.id=ci.cart_id
        WHERE c.id > {$cartBaseline} AND (c.user_id IN ({$idA},{$idB}) OR c.session_id IN ({$cartSessIn}))");
    $pdo->exec("DELETE FROM kj_carts WHERE id > {$cartBaseline}
        AND (user_id IN ({$idA},{$idB}) OR session_id IN ({$cartSessIn}))");
}
foreach ([$jarA, $jarB, $jarG, $jarGuestOld] as $j) { @unlink($j); }

echo "\n=== STAGE D TESTS: {$pass} passed, {$fail} failed ===\n";
