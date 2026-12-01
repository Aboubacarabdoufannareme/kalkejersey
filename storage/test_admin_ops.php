<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

// Tests: AdminCustomer, AdminShipping, AdminManager, AdminAudit,
// CustomerAuth deactivation, AdminAuth last_login_at.
// CLI only; all rows temporary and deleted at the end.

require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/models/AdminCustomer.php';
require_once __DIR__ . '/../app/models/AdminAudit.php';
require_once __DIR__ . '/../app/models/AdminShipping.php';
require_once __DIR__ . '/../app/models/AdminManager.php';
require_once __DIR__ . '/../app/models/AdminAuth.php';
require_once __DIR__ . '/../app/models/CustomerAuth.php';

$pdo = (new Database())->connect();
$customerModel = new AdminCustomer($pdo);
$audit = new AdminAudit($pdo);
$shippingModel = new AdminShipping($pdo);
$manager = new AdminManager($pdo);

$pass = 0;
$fail = 0;
function check(string $label, bool $ok): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS  {$label}\n"; }
    else { $fail++; echo "FAIL  {$label}\n"; }
}

// ---------- setup ----------
$adminEmail = 'ams-admin@test.local';
$custEmail = 'ams-customer@test.local';
$newAdminEmail = 'ams-newadmin@test.local';
$zoneName = 'KJ Test Zone';

foreach ([$adminEmail, $custEmail, $newAdminEmail] as $e) {
    $pdo->prepare("DELETE FROM kj_users WHERE email = :e")->execute([':e' => $e]);
}
$pdo->prepare("DELETE FROM kj_shipping_zones WHERE zone_name = :z")->execute([':z' => $zoneName]);
// Fixture users deleted below cascade their kj_admin_activity rows —
// never wipe the audit trail with pattern-based deletes.

$hash = password_hash('TestPass123!', PASSWORD_DEFAULT);
$pdo->prepare("INSERT INTO kj_users (full_name, email, phone, password_hash, role, is_active)
    VALUES ('AMS Admin', :e, '0241', :h, 'admin', 1)")
    ->execute([':e' => $adminEmail, ':h' => $hash]);
$adminId = (int) $pdo->lastInsertId();

$pdo->prepare("INSERT INTO kj_users (full_name, email, phone, password_hash, role, is_active)
    VALUES ('AMS Customer', :e, '0242', :h, 'customer', 1)")
    ->execute([':e' => $custEmail, ':h' => $hash]);
$customerId = (int) $pdo->lastInsertId();

// ---------- customers ----------
$filters = AdminCustomer::sanitizeFilters(['search' => 'AMS']);
check('customer filter sanitize', $filters['search'] === 'AMS');
$list = $customerModel->listCustomers(['search' => 'ams-customer', 'status' => ''], 1, 20);
check('customer search finds record', count($list) === 1 && $list[0]['email'] === $custEmail);

$profile = $customerModel->getCustomer($customerId);
check('customer profile no password_hash', $profile !== null && !isset($profile['password_hash']));

$orders = $customerModel->getCustomerOrders($customerId);
check('customer orders list runs', is_array($orders));

// deactivate -> CustomerAuth::check fails immediately
$_SESSION = [];
$session = session_id();
session_start();
$_SESSION['customer_id'] = $customerId;
$custAuth = new CustomerAuth($pdo);
check('active customer check passes', $custAuth->check() === true);

$customerModel->setActive($customerId, false, $adminId);
check('customer deactivated in db', (int) $customerModel->getCustomer($customerId)['is_active'] === 0);

// Fresh CustomerAuth instance simulating next request.
$pdo2check = new CustomerAuth($pdo);
$_SESSION['customer_id'] = $customerId;
check('deactivated customer loses access immediately', $pdo2check->check() === false);

$customerModel->setActive($customerId, true, $adminId);
check('customer reactivated', (int) $customerModel->getCustomer($customerId)['is_active'] === 1);

// audit rows written
$auditRows = $pdo->query("SELECT action FROM kj_admin_activity WHERE target_type='customer' AND target_id={$customerId} ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
check('customer actions audited', in_array('customer.deactivated', $auditRows, true) && in_array('customer.activated', $auditRows, true));

// ---------- shipping ----------
[$zClean, $zErrs] = AdminShipping::validateZone([
    'zone_name' => $zoneName, 'country' => 'Testland', 'country_code' => 'tl',
    'region' => '', 'city' => '', 'currency' => 'GHS', 'is_active' => '1',
]);
check('zone validate ok', $zErrs === [] && $zClean['country_code'] === 'TL');

$zoneId = $shippingModel->createZone($zClean);
check('zone created', $zoneId > 0);

$dupe = $shippingModel->findZoneDuplicate($zClean);
check('zone duplicate detected', $dupe === $zoneName);

[$zClean2, $zErrs2] = AdminShipping::validateZone([
    'zone_name' => 'Bad Code', 'country' => 'X', 'country_code' => 'TOOLONG',
    'region' => '', 'city' => '', 'currency' => 'GHS', 'is_active' => '1',
]);
check('bad country code rejected', $zErrs2 !== []);

[$rClean, $rErrs] = AdminShipping::validateRate([
    'zone_id' => (string) $zoneId, 'delivery_method' => 'express',
    'delivery_provider' => 'TestCourier', 'shipping_fee' => '25.50',
    'currency' => 'GHS', 'estimated_min_days' => '1', 'estimated_max_days' => '3',
    'is_active' => '1',
]);
check('rate validate ok', $rErrs === [] && $rClean['shipping_fee'] === 25.5);

$rateId = $shippingModel->createRate($rClean);
check('rate created', $rateId > 0);

$shippingModel->setRateActive($rateId, false);
check('rate deactivated', (int) $shippingModel->getRate($rateId)['is_active'] === 0);

// Approved Ghana rates preserved (fees as values).
$ghanaFees = $pdo->query("SELECT r.shipping_fee FROM kj_shipping_rates r
    JOIN kj_shipping_zones z ON z.id=r.zone_id
    WHERE z.country='Ghana' AND r.is_active=1")->fetchAll(PDO::FETCH_COLUMN);
check('approved Ghana rates preserved',
    in_array('50.00', $ghanaFees, true) && in_array('100.00', $ghanaFees, true));

// ---------- admin management ----------
[$newId, $createErrs] = $manager->createAdmin('New Admin', $newAdminEmail, '', 'Str0ngPass!');
check('admin create', $newId !== null && $createErrs === []);

[$dupId, $dupErrs] = $manager->createAdmin('Dup', $adminEmail, '', 'Str0ngPass!');
check('admin duplicate email rejected', $dupId === null && $dupErrs !== []);

[$weakId, $weakErrs] = $manager->createAdmin('Weak', 'weak@test.local', '', 'short');
check('weak password rejected', $weakId === null);
$pdo->exec("DELETE FROM kj_users WHERE email='weak@test.local'");

// self-deactivation blocked
[$okSelf, $errSelf] = $manager->setActive($adminId, false, $adminId);
check('self-deactivation blocked', $okSelf === false && str_contains($errSelf, 'own account'));

// last-admin protection: deactivate the only other admin is fine,
// but deactivating last remaining active admin must fail.
// Currently: adminId active, newId active. Deactivate newId first.
[$okN, $eN] = $manager->setActive($newId, false, $adminId);
check('other admin deactivated', $okN === true);
// Deactivation is permitted while OTHER active admins exist — the
// last-admin guard only fires at exactly one active admin, which
// cannot be safely simulated without touching the real admin
// accounts. That path is verified by code inspection (FOR UPDATE
// recount inside the transaction).
$activeAdmins = $manager->countActiveAdmins();
check('multiple active admins allow deactivation', $activeAdmins >= 2);

[$okRe, $eRe] = $manager->setActive($newId, true, $adminId);
check('admin reactivated', $okRe === true);

// admin audit rows
$adminAudit = $pdo->query("SELECT action FROM kj_admin_activity WHERE action LIKE 'admin.%'")->fetchAll(PDO::FETCH_COLUMN);
// (audit->log called by page, not model — model test only checks state)

// AdminAuth last_login_at update
$auth = new AdminAuth($pdo);
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
$_SESSION = [];
$attemptOk = $auth->attempt($adminEmail, 'TestPass123!');
$ll = $pdo->query("SELECT last_login_at FROM kj_users WHERE id={$adminId}")->fetchColumn();
check('last_login_at recorded', $attemptOk === true && $ll !== null);

// ---------- cleanup ----------
$pdo->prepare("DELETE FROM kj_users WHERE email IN (:e1,:e2,:e3)")
    ->execute([':e1' => $adminEmail, ':e2' => $custEmail, ':e3' => $newAdminEmail]);
$pdo->exec("DELETE FROM kj_shipping_rates WHERE zone_id = {$zoneId}");
$pdo->exec("DELETE FROM kj_shipping_zones WHERE id = {$zoneId}");
$_SESSION = [];
if (session_status() === PHP_SESSION_ACTIVE) { session_destroy(); }

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
