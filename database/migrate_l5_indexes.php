<?php

// CLI-only migration: add the two indexes identified by the audit.
//  - kj_payments.created_at: dashboard pending-payments list and
//    revenue reports filter/order on p.created_at.
//  - kj_notifications (recipient, read_at): admin/customer unread
//    counts and inbox listings filter recipient + read_at IS NULL.
// Idempotent — safe to re-run. Never reachable through a web server.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script can only be run from the command line.');
}

require_once __DIR__ . '/../app/config/database.php';

$connection = (new Database())->connect();
$connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function indexExists(PDO $pdo, string $table, string $index): bool
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND INDEX_NAME = :i
    ");
    $stmt->execute([':t' => $table, ':i' => $index]);
    return (int) $stmt->fetchColumn() > 0;
}

$targets = [
    ['kj_payments', 'idx_kj_payments_created', 'created_at'],
    ['kj_notifications', 'idx_kj_notifications_recipient_read', 'recipient, read_at'],
];

foreach ($targets as [$table, $index, $cols]) {
    if (indexExists($connection, $table, $index)) {
        echo "{$table}.{$index} already exists — skipped.\n";
        continue;
    }
    // Column list is a fixed literal from $targets, never user input.
    $connection->exec("ALTER TABLE {$table} ADD INDEX {$index} ({$cols})");
    echo "Created {$table}.{$index} ({$cols}).\n";
}

echo "Index migration complete.\n";
