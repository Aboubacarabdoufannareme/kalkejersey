<?php

require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers.php';
require_once __DIR__ . '/../../app/models/AdminAuth.php';
require_once __DIR__ . '/../../app/models/AdminReport.php';

no_store_headers();

$database = new Database();
$connection = $database->connect();

$auth = new AdminAuth($connection);
$auth->requireAdmin();

$reportModel = new AdminReport($connection);

$rangeKey = (string) ($_GET['range'] ?? '7d');
if (!in_array($rangeKey, AdminReport::RANGES, true)) {
    $rangeKey = '7d';
}
$range = AdminReport::resolveRange(
    $rangeKey,
    (string) ($_GET['from'] ?? ''),
    (string) ($_GET['to'] ?? '')
);

// ---------- CSV export ----------
$export = (string) ($_GET['export'] ?? '');
if ($export !== '') {
    $datasets = [
        'orders' => ['orders.csv', 'Orders', $reportModel->ordersForExport($range)],
        'payments' => ['payments.csv', 'Payments', $reportModel->paymentsForExport($range)],
        'refunds' => ['refunds.csv', 'Refunds', $reportModel->refundsForExport($range)],
        'products' => ['best-sellers.csv', 'Best Sellers', $reportModel->bestSellers($range, 500)],
    ];
    if (isset($datasets[$export])) {
        [$filename, $label, $rows] = $datasets[$export];

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="kj-' . $filename . '"');
        header('X-Content-Type-Options: nosniff');

        $out = fopen('php://output', 'w');
        fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF)); // UTF-8 BOM for Excel

        $csvSafe = function ($value) {
            $value = (string) $value;
            // Prevent spreadsheet formula injection.
            if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t"], true)) {
                $value = "'" . $value;
            }
            return $value;
        };

        if ($rows !== []) {
            fputcsv($out, array_map($csvSafe, array_keys($rows[0])));
            foreach ($rows as $row) {
                fputcsv($out, array_map($csvSafe, $row));
            }
        } else {
            fputcsv($out, [$label . ' — no records in selected range']);
        }
        fclose($out);
        exit;
    }
}

$revenue = $reportModel->revenueSummary($range);
$ordersByStatus = $reportModel->ordersByStatus($range);
$ordersByDay = $reportModel->ordersByDay($range);
$paymentBreakdown = $reportModel->paymentStatusBreakdown($range);
$bestSellers = $reportModel->bestSellers($range);

$rangeLabels = [
    'today' => 'Today',
    '7d' => 'Last 7 days',
    '30d' => 'Last 30 days',
    'this_month' => 'This month',
    'last_month' => 'Last month',
    'custom' => 'Custom range',
];

$flashMessages = get_flash_messages();

$pageTitle = 'Reports | KalkeJersey Admin';
$activeNav = 'reports';

require __DIR__ . '/../../app/views/admin/partials/header.php';
require __DIR__ . '/../../app/views/admin/reports.php';
require __DIR__ . '/../../app/views/admin/partials/footer.php';
