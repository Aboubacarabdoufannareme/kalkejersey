<?php

// CLI-only migration: Paystack integration support.
//  1. Adds 'paystack' to kj_payments.payment_method ENUM. Existing
//     values are preserved — the new list is built from the live
//     COLUMN_TYPE so nothing is ever dropped.
//  2. Creates kj_paystack_events for webhook/callback deduplication
//     and audit. dedupe_key is UNIQUE so a replayed event can never
//     be processed twice.
// Idempotent — safe to re-run. Never deletes or modifies existing
// orders, payments or refunds. Never reachable through a web server.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script can only be run from the command line.');
}

require_once __DIR__ . '/../app/config/database.php';

$connection = (new Database())->connect();
$connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// ---------- verify existing schema ----------

$paymentTable = $connection->prepare("
    SELECT COUNT(*)
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'kj_payments'
");
$paymentTable->execute();

if ((int) $paymentTable->fetchColumn() === 0) {
    exit("kj_payments does not exist — run the base schema first.\n");
}

$column = $connection->prepare("
    SELECT COLUMN_TYPE
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'kj_payments'
      AND COLUMN_NAME = 'payment_method'
");
$column->execute();
$columnType = $column->fetchColumn();

if ($columnType === false || !str_starts_with($columnType, 'enum(')) {
    exit("kj_payments.payment_method is missing or not an ENUM — aborting.\n");
}

// Parse the live enum values, e.g. enum('momo','card',...) — the
// values come from our own schema, never from request input.
if (!preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", $columnType, $m)) {
    exit("Could not parse kj_payments.payment_method ENUM — aborting.\n");
}
$existingValues = $m[1];

// ---------- 1. payment_method ENUM ----------

if (in_array('paystack', $existingValues, true)) {
    echo "kj_payments.payment_method already includes 'paystack' — skipped.\n";
} else {
    $newValues = array_merge($existingValues, ['paystack']);
    $enumList = implode(',', array_map(
        static fn (string $v): string => "'" . str_replace("'", "''", $v) . "'",
        $newValues
    ));

    // MODIFY only widens the ENUM; no rows are touched.
    $connection->exec("
        ALTER TABLE kj_payments
        MODIFY COLUMN payment_method ENUM({$enumList}) NOT NULL
    ");
    echo "Added 'paystack' to kj_payments.payment_method "
        . '(' . implode(', ', $newValues) . ").\n";
}

// ---------- 2. kj_paystack_events ----------

$connection->exec("
    CREATE TABLE IF NOT EXISTS kj_paystack_events (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        dedupe_key VARCHAR(191) NOT NULL,
        event VARCHAR(50) NOT NULL,
        reference VARCHAR(150) DEFAULT NULL,
        payload TEXT DEFAULT NULL,
        status ENUM('received','processed','failed','ignored')
            NOT NULL DEFAULT 'received',
        processed_at DATETIME DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_kj_paystack_events_dedupe (dedupe_key),
        KEY idx_kj_paystack_events_reference (reference),
        KEY idx_kj_paystack_events_status (status),
        KEY idx_kj_paystack_events_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");
echo "kj_paystack_events ready.\n";

// ---------- post-migration verification (read-only) ----------

echo "\n--- verification ---\n";

$verify = $connection->query("
    SELECT COLUMN_TYPE
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'kj_payments'
      AND COLUMN_NAME = 'payment_method'
");
echo "payment_method: " . $verify->fetchColumn() . "\n";

$indexes = $connection->query("
    SELECT INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'kj_paystack_events'
    GROUP BY INDEX_NAME
");
foreach ($indexes->fetchAll() as $idx) {
    echo "kj_paystack_events index {$idx['INDEX_NAME']}: {$idx['cols']}\n";
}

$payments = $connection->query("SELECT COUNT(*) FROM kj_payments")->fetchColumn();
echo "kj_payments row count (unchanged): {$payments}\n";

echo "Paystack migration complete.\n";
