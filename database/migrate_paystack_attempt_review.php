<?php

// CLI-only migration: add 'review_required' to
// kj_paystack_attempts.status. Used when Paystack server-side
// verification confirms a charge succeeded but the attempt could not
// settle (order already paid, payment already settled, amount or
// currency mismatch, closed order). These attempts represent money
// that may have been collected twice or unexpectedly and MUST be
// investigated by an administrator — they are not ordinary failures.
//
// Idempotent — safe to re-run. Never deletes or modifies existing
// rows. Never reachable through a web server.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script can only be run from the command line.');
}

require_once __DIR__ . '/../app/config/database.php';

$connection = (new Database())->connect();
$connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$check = $connection->prepare("
    SELECT COUNT(*)
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'kj_paystack_attempts'
");
$check->execute();
if ((int) $check->fetchColumn() === 0) {
    exit("kj_paystack_attempts does not exist — run migrate_paystack_attempts.php first.\n");
}

$column = $connection->prepare("
    SELECT COLUMN_TYPE
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'kj_paystack_attempts'
      AND COLUMN_NAME = 'status'
");
$column->execute();
$columnType = (string) $column->fetchColumn();

if (!str_starts_with($columnType, 'enum(')) {
    exit("kj_paystack_attempts.status is missing or not an ENUM — aborting.\n");
}

if (!preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", $columnType, $m)) {
    exit("Could not parse kj_paystack_attempts.status ENUM — aborting.\n");
}
$existingValues = $m[1];

if (in_array('review_required', $existingValues, true)) {
    echo "kj_paystack_attempts.status already includes 'review_required' — skipped.\n";
} else {
    $newValues = array_merge($existingValues, ['review_required']);
    $enumList = implode(',', array_map(
        static fn (string $v): string => "'" . str_replace("'", "''", $v) . "'",
        $newValues
    ));

    // MODIFY only widens the ENUM; no rows are touched.
    $connection->exec("
        ALTER TABLE kj_paystack_attempts
        MODIFY COLUMN status ENUM({$enumList}) NOT NULL DEFAULT 'initialized'
    ");
    echo "Added 'review_required' to kj_paystack_attempts.status "
        . '(' . implode(', ', $newValues) . ").\n";
}

echo "\n--- verification ---\n";
$verify = $connection->query("
    SELECT COLUMN_TYPE
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'kj_paystack_attempts'
      AND COLUMN_NAME = 'status'
");
echo "status: " . $verify->fetchColumn() . "\n";

$attempts = $connection->query("SELECT COUNT(*) FROM kj_paystack_attempts")->fetchColumn();
echo "kj_paystack_attempts row count (unchanged): {$attempts}\n";

echo "Review-required migration complete.\n";
