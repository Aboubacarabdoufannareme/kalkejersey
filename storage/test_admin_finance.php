<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

// Tests: AdminReport revenue math, AdminRefund lifecycle,
// CustomRequest quotations + order conversion, Notification inbox.
// CLI only; all rows temporary and deleted at the end.

require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/models/AdminReport.php';
require_once __DIR__ . '/../app/models/AdminRefund.php';
require_once __DIR__ . '/../app/models/AdminAudit.php';
require_once __DIR__ . '/../app/models/CustomRequest.php';
require_once __DIR__ . '/../app/models/Notification.php';

$pdo = (new Database())->connect();
$report = new AdminReport($pdo);
$refundModel = new AdminRefund($pdo);
$requestModel = new CustomRequest($pdo);
$notifications = new Notification($pdo);

$pass = 0;
$fail = 0;
function check(string $label, bool $ok): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS  {$label}\n"; }
    else { $fail++; echo "FAIL  {$label}\n"; }
}

// ---------- setup ----------
$adminEmail = 'fin-admin@test.local';
$custEmail = 'fin-customer@test.local';
$prodSlug = 'kj-t-fin-prod';
$hash = password_hash('x', PASSWORD_DEFAULT);

foreach ([$adminEmail, $custEmail] as $e) {
    $pdo->prepare("DELETE FROM kj_users WHERE email = :e")->execute([':e' => $e]);
}
$pdo->exec("DELETE FROM kj_products WHERE slug = '{$prodSlug}'");
$pdo->exec("DELETE FROM kj_custom_requests WHERE customer_email IN ('fin-customer@test.local','guest@test.local')");
// Pre-clean leftovers from any earlier crashed run.
$leftover = $pdo->query("SELECT id FROM kj_orders WHERE order_number LIKE 'KJ-T-FIN-%'")->fetchAll(PDO::FETCH_COLUMN);
if ($leftover) {
    $in = implode(',', array_map('intval', $leftover));
    $pdo->exec("DELETE FROM kj_refunds WHERE order_id IN ({$in})");
    $pdo->exec("DELETE FROM kj_payments WHERE order_id IN ({$in})");
    $pdo->exec("DELETE FROM kj_order_status_history WHERE order_id IN ({$in})");
    $pdo->exec("DELETE FROM kj_order_items WHERE order_id IN ({$in})");
    $pdo->exec("DELETE FROM kj_orders WHERE id IN ({$in})");
}

$pdo->prepare("INSERT INTO kj_users (full_name, email, password_hash, role, is_active)
    VALUES ('Fin Admin', :e, :h, 'admin', 1)")->execute([':e' => $adminEmail, ':h' => $hash]);
$adminId = (int) $pdo->lastInsertId();

$pdo->prepare("INSERT INTO kj_users (full_name, email, phone, password_hash, role, is_active)
    VALUES ('Fin Customer', :e, '0243', :h, 'customer', 1)")->execute([':e' => $custEmail, ':h' => $hash]);
$customerId = (int) $pdo->lastInsertId();

$pdo->prepare("INSERT INTO kj_products (name, slug, is_active) VALUES ('Fin Jersey', :s, 1)")
    ->execute([':s' => $prodSlug]);
$productId = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO kj_product_variants (product_id, sku, version, size, price, stock_quantity, is_active)
    VALUES (:p, 'KJ-FIN-SKU', 'fan', 'M', 120.00, 50, 1)")->execute([':p' => $productId]);
$variantId = (int) $pdo->lastInsertId();

$orderIds = [];
$reqIds = [];
$notifBase = (int) $pdo->query("SELECT COALESCE(MAX(id),0) FROM kj_notifications")->fetchColumn();
$moveBase = (int) $pdo->query("SELECT COALESCE(MAX(id),0) FROM kj_stock_movements")->fetchColumn();

// Revenue baselines MUST be captured before any fixture payment exists.
// revenueSummary() aggregates ALL of today's payments, including real
// customer orders, so assertions compare deltas against this baseline.
$rangeToday = AdminReport::resolveRange('today');
$revBase = $report->revenueSummary($rangeToday);
function mkOrder(PDO $pdo, string $num, int $uid, float $total, string $payStatus, string $orderStatus = 'delivered'): int
{
    $pdo->prepare("INSERT INTO kj_orders
        (order_number, user_id, customer_name, customer_email, customer_phone,
         delivery_country, delivery_city, delivery_address, currency,
         subtotal, shipping_fee, customization_fee, total_amount,
         order_status, payment_status, created_at)
        VALUES (:n, :u, 'Fin Customer', 'fin-customer@test.local', '0243',
         'Ghana', 'Accra', '1 Test St', 'GHS', :sub, 50.00, 0.00, :tot,
         :os, :ps, NOW())")
        ->execute([':n' => $num, ':u' => $uid, ':sub' => $total - 50, ':tot' => $total,
                   ':os' => $orderStatus, ':ps' => $payStatus]);
    return (int) $pdo->lastInsertId();
}
function mkPayment(PDO $pdo, int $orderId, float $amount, string $status): int
{
    $pdo->prepare("INSERT INTO kj_payments
        (order_id, payment_method, amount, currency, payment_status)
        VALUES (:o, 'mobile_money', :a, 'GHS', :s)")
        ->execute([':o' => $orderId, ':a' => $amount, ':s' => $status]);
    return (int) $pdo->lastInsertId();
}

$o1 = mkOrder($pdo, 'KJ-T-FIN-1', $customerId, 170.00, 'paid');
$orderIds[] = $o1;
$p1 = mkPayment($pdo, $o1, 170.00, 'successful');
$o2 = mkOrder($pdo, 'KJ-T-FIN-2', $customerId, 220.00, 'pending');
$orderIds[] = $o2;
$p2 = mkPayment($pdo, $o2, 220.00, 'pending');
$o3 = mkOrder($pdo, 'KJ-T-FIN-3', $customerId, 100.00, 'failed');
$orderIds[] = $o3;
$p3 = mkPayment($pdo, $o3, 100.00, 'failed');

// ---------- reports ----------
$rev = $report->revenueSummary($rangeToday);
// Deltas vs $revBase: real orders/payments created today must not
// affect these assertions.
check('revenue paid only counts successful',
    abs(($rev['paid_revenue'] - $revBase['paid_revenue']) - 170.00) < 0.001);
check('revenue pending tracked separately',
    abs(($rev['pending_payments'] - $revBase['pending_payments']) - 220.00) < 0.001);
check('revenue failed tracked separately',
    abs(($rev['failed_payments'] - $revBase['failed_payments']) - 100.00) < 0.001);
check('net revenue = paid before refunds',
    abs(($rev['net_revenue'] - $revBase['net_revenue']) - 170.00) < 0.001);

$byStatus = $report->ordersByStatus($rangeToday);
check('orders by status runs', is_array($byStatus) && count($byStatus) >= 1);

$best = $report->bestSellers($rangeToday);
check('best sellers runs on empty items', is_array($best));

// ---------- refunds ----------
check('refundable remaining full', $refundModel->refundableRemaining($p1) === '170.00');

[$ok, $msg, $rid1] = $refundModel->createRefund($p1, '200.00', 'over-refund test', $adminId);
check('over-refund rejected', $ok === false);

[$ok2, $msg2, $rid2] = $refundModel->createRefund($p1, '70.00', 'partial refund', $adminId);
check('partial refund created', $ok2 === true && $rid2 > 0);

check('remaining after partial', $refundModel->refundableRemaining($p1) === '100.00');

// pending refund blocks further commits up to reserved amount
[$ok3, $msg3] = $refundModel->createRefund($p1, '100.01', 'exceeds remaining', $adminId);
check('reserved amount blocks over-commit', $ok3 === false);

// failed refund frees the reservation
[$ok4, $msg4] = $refundModel->advanceRefund($rid2, 'failed', null, $adminId);
check('refund marked failed', $ok4 === true);
check('remaining restored after failure', $refundModel->refundableRemaining($p1) === '170.00');

// invalid transition: failed -> completed
[$ok5] = $refundModel->advanceRefund($rid2, 'completed', null, $adminId);
check('failed refund cannot complete', $ok5 === false);

// non-successful payment cannot be refunded
[$ok6] = $refundModel->createRefund($p3, '10.00', 'test', $adminId);
check('failed payment not refundable', $ok6 === false);
[$ok7] = $refundModel->createRefund($p2, '10.00', 'test', $adminId);
check('pending payment not refundable', $ok7 === false);

// full refund flow: 170 completed -> payment+order refunded
[$ok8, , $rid3] = $refundModel->createRefund($p1, '170.00', 'full refund', $adminId);
check('full refund created', $ok8 === true);
[$ok9] = $refundModel->advanceRefund($rid3, 'processing', 'MOMO-REF-1', $adminId);
check('refund processing', $ok9 === true);
$payStatus = $pdo->query("SELECT payment_status FROM kj_payments WHERE id={$p1}")->fetchColumn();
check('payment still successful while processing', $payStatus === 'successful');
[$ok10] = $refundModel->advanceRefund($rid3, 'completed', null, $adminId);
check('refund completed', $ok10 === true);
$payStatus2 = $pdo->query("SELECT payment_status FROM kj_payments WHERE id={$p1}")->fetchColumn();
$orderPay = $pdo->query("SELECT payment_status FROM kj_orders WHERE id={$o1}")->fetchColumn();
check('payment marked refunded after full refund', $payStatus2 === 'refunded');
check('order payment_status refunded after full refund', $orderPay === 'refunded');
check('remaining zero after full refund', $refundModel->refundableRemaining($p1) === '0.00');

// net revenue now reflects refund — deltas vs baseline again
$rev2 = $report->revenueSummary($rangeToday);
// completed refunds today: 170.00 (rid3). p1 is now 'refunded' so it
// drops out of the successful bucket entirely: paid delta returns to 0.
check('refunded payment excluded from paid revenue',
    abs(($rev2['paid_revenue'] - $revBase['paid_revenue']) - 0.00) < 0.001);
check('refunded amount reported',
    abs(($rev2['refunded_amount'] - $revBase['refunded_amount']) - 170.00) < 0.001);
check('net revenue zero after full refund',
    abs(($rev2['net_revenue'] - $revBase['net_revenue']) - 0.00) < 0.001);

// ---------- notifications ----------
// markAdminRead() flips read_at on EVERY unread admin notification,
// including real ones. Snapshot pre-existing unread ids and restore
// them afterwards so the test leaves legitimate state untouched.
$preUnreadAdmin = $pdo->query(
    "SELECT id FROM kj_notifications
     WHERE channel='in_app' AND recipient='admin' AND read_at IS NULL"
)->fetchAll(PDO::FETCH_COLUMN);
$before = $notifications->unreadAdminCount();
$notifications->notifyAdmins('Test subject', 'Test message', $o1);
check('admin notification created', $notifications->unreadAdminCount() === $before + 1);
$list = $notifications->listAdminNotifications(5);
check('admin notification listed', $list[0]['subject'] === 'Test subject');
$notifications->markAdminRead();
check('admin notifications marked read', $notifications->unreadAdminCount() === 0);
if ($preUnreadAdmin) {
    $inPre = implode(',', array_map('intval', $preUnreadAdmin));
    $pdo->exec("UPDATE kj_notifications SET read_at = NULL WHERE id IN ({$inPre})");
}

$notifications->notifyCustomer($customerId, $custEmail, 'Cust subj', 'Cust msg', $o1);
check('customer unread count', $notifications->unreadCustomerCount($customerId) === 1);
$custNotifs = $notifications->listCustomerNotifications($customerId, 5);
check('customer notification scoped to user', $custNotifs[0]['subject'] === 'Cust subj');
$notifications->markCustomerRead($customerId);
check('customer notifications marked read', $notifications->unreadCustomerCount($customerId) === 0);

// ---------- custom request quotes ----------
$reqResult = $requestModel->createRequest($customerId, [
    'full_name' => 'Fin Customer', 'email' => $custEmail, 'phone' => '0243',
    'jersey_type' => 'home', 'team_name' => 'Test FC', 'player_name' => 'Player One',
    'jersey_number' => '9', 'size' => 'L', 'quantity' => 2, 'instructions' => '',
]);
check('custom request created', $reqResult['success'] === true);
$reqId = (int) $pdo->query("SELECT id FROM kj_custom_requests WHERE request_number='" . $reqResult['request_number'] . "'")->fetchColumn();
$reqIds[] = $reqId;

[$qOk, $qMsg, $quoteId] = $requestModel->sendQuote($reqId, '250.00', 'Includes names', $adminId);
check('quote sent', $qOk === true && $quoteId > 0);
$reqAfter = $requestModel->getRequest($reqId);
check('request status quoted', $reqAfter['status'] === 'quoted' && (float) $reqAfter['quoted_price'] === 250.00);

// pending quote visible to customer
$pending = $requestModel->getPendingQuotesForCustomer($customerId);
check('pending quote visible to customer', isset($pending[$reqId]));

// wrong customer cannot respond
[$badResp] = $requestModel->respondToQuote($reqId, 'accepted', $customerId + 9999);
check('quote response ownership enforced', $badResp === false);

[$accOk, $accMsg] = $requestModel->respondToQuote($reqId, 'accepted', $customerId);
check('customer accepted quote', $accOk === true);
$pendingAfter = $requestModel->getPendingQuotesForCustomer($customerId);
check('accepted quote no longer pending', !isset($pendingAfter[$reqId]));

// duplicate response rejected
[$dupResp] = $requestModel->respondToQuote($reqId, 'rejected', $customerId);
check('second response rejected', $dupResp === false);

// convert to order
$delivery = [
    'country' => 'Ghana', 'region' => '', 'city' => 'Accra',
    'address' => '10 Test Ave', 'notes' => '', 'shipping_fee' => 50.0,
    'customer_phone' => '0243',
];
[$cOk, $cMsg, $newOrderId] = $requestModel->convertToOrder($reqId, $delivery, $adminId);
check('quote converted to order', $cOk === true && $newOrderId > 0);
$orderIds[] = $newOrderId;

$convReq = $requestModel->getRequest($reqId);
check('request linked to order', (int) $convReq['converted_order_id'] === $newOrderId
    && $convReq['status'] === 'completed');

$newOrder = $pdo->query("SELECT * FROM kj_orders WHERE id={$newOrderId}")->fetch(PDO::FETCH_ASSOC);
check('order totals correct', abs((float) $newOrder['subtotal'] - 500.00) < 0.001
    && abs((float) $newOrder['total_amount'] - 550.00) < 0.001
    && $newOrder['payment_status'] === 'unpaid' && $newOrder['order_status'] === 'pending');

$items = $pdo->query("SELECT * FROM kj_order_items WHERE order_id={$newOrderId}")->fetchAll(PDO::FETCH_ASSOC);
check('custom order item created', count($items) === 1 && $items[0]['variant_id'] === null
    && (float) $items[0]['unit_price'] === 250.00 && (int) $items[0]['quantity'] === 2);

// duplicate conversion blocked
[$cOk2] = $requestModel->convertToOrder($reqId, $delivery, $adminId);
check('duplicate conversion blocked', $cOk2 === false);

// unaccepted quote cannot convert
$reqResult2 = $requestModel->createRequest(null, [
    'full_name' => 'Guest', 'email' => 'guest@test.local', 'phone' => '0200',
    'jersey_type' => 'away', 'team_name' => 'Other FC', 'player_name' => '',
    'jersey_number' => '', 'size' => 'M', 'quantity' => 1, 'instructions' => '',
]);
$reqId2 = (int) $pdo->query("SELECT id FROM kj_custom_requests WHERE request_number='" . $reqResult2['request_number'] . "'")->fetchColumn();
$reqIds[] = $reqId2;
$requestModel->sendQuote($reqId2, '100.00', '', $adminId);
[$cOk3] = $requestModel->convertToOrder($reqId2, $delivery, $adminId);
check('unaccepted quote cannot convert', $cOk3 === false);

// re-quote supersedes
[$qOk2, , $quoteId2] = $requestModel->sendQuote($reqId2, '120.00', 'Revised', $adminId);
$quotes2 = $requestModel->getQuotes($reqId2);
$statusCount = [];
foreach ($quotes2 as $q) { $statusCount[$q['status']] = ($statusCount[$q['status']] ?? 0) + 1; }
check('re-quote supersedes old', ($statusCount['superseded'] ?? 0) === 1 && ($statusCount['sent'] ?? 0) === 1);

// ---------- cleanup ----------
// Fixture-scoped only. Notifications/movements use SET NULL order FKs,
// so remove fixture-linked rows BEFORE deleting the orders.
$inOrders = $orderIds ? implode(',', array_map('intval', $orderIds)) : '0';
$inReqs = $reqIds ? implode(',', array_map('intval', $reqIds)) : '0';
$notifConds = ["user_id = {$customerId}"];
foreach ([$reqResult['request_number'] ?? '', $reqResult2['request_number'] ?? ''] as $rn) {
    if ($rn !== '') { $notifConds[] = "message LIKE '%{$rn}%'"; }
}
if ($orderIds) { $notifConds[] = "order_id IN ({$inOrders})"; }
$pdo->exec("DELETE FROM kj_notifications WHERE id > {$notifBase} AND (" . implode(' OR ', $notifConds) . ")");
$pdo->exec("DELETE FROM kj_stock_movements WHERE id > {$moveBase} AND (
    order_id IN ({$inOrders})
    OR variant_id IN (SELECT id FROM kj_product_variants WHERE product_id = {$productId})
    OR admin_user_id = {$adminId})");
$pdo->exec("DELETE FROM kj_refunds WHERE order_id IN ({$inOrders})");
$pdo->exec("DELETE FROM kj_payments WHERE order_id IN ({$inOrders})");
$pdo->exec("DELETE FROM kj_order_status_history WHERE order_id IN ({$inOrders})");
$pdo->exec("DELETE FROM kj_order_items WHERE order_id IN ({$inOrders})");
$pdo->exec("DELETE FROM kj_orders WHERE id IN ({$inOrders})");
$pdo->exec("DELETE FROM kj_custom_request_quotes WHERE request_id IN ({$inReqs})");
$pdo->exec("DELETE FROM kj_custom_requests WHERE id IN ({$inReqs})");
$pdo->exec("DELETE FROM kj_product_variants WHERE product_id = {$productId}");
$pdo->exec("DELETE FROM kj_products WHERE id = {$productId}");
// admin_activity rows cascade on user delete — no explicit cleanup needed.
$pdo->prepare("DELETE FROM kj_users WHERE email IN (:a,:b)")->execute([':a' => $adminEmail, ':b' => $custEmail]);

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
