<?php

// CLI-only migration: custom-request quotations + in-app notifications.
// - kj_custom_requests: quotation fields + converted order link.
// - kj_custom_request_quotes: immutable quotation history.
// - kj_notifications: 'in_app' channel + read_at for inbox tracking.
// Safe to re-run. Never reachable through a web server.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script can only be run from the command line.');
}

require_once __DIR__ . '/../app/config/database.php';

$connection = (new Database())->connect();
$connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$hasColumn = function (string $table, string $column) use ($connection): bool {
    $stmt = $connection->prepare("
        SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?
    ");
    $stmt->execute([$table, $column]);
    return (int) $stmt->fetchColumn() > 0;
};

// 1. Quotation columns on kj_custom_requests.
$cols = [
    'quoted_price'       => "DECIMAL(10,2) NULL",
    'quoted_description' => "TEXT NULL",
    'quoted_by'          => "BIGINT UNSIGNED NULL",
    'quoted_at'          => "DATETIME NULL",
    'converted_order_id' => "BIGINT UNSIGNED NULL",
];
foreach ($cols as $name => $def) {
    if (!$hasColumn('kj_custom_requests', $name)) {
        $connection->exec("ALTER TABLE kj_custom_requests ADD COLUMN {$name} {$def}");
        echo "kj_custom_requests.{$name} added.\n";
    }
}

// FK for quoted_by and converted_order_id (added separately so re-runs are safe).
$fks = $connection->query("
    SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'kj_custom_requests'
      AND CONSTRAINT_TYPE = 'FOREIGN KEY'
")->fetchAll(PDO::FETCH_COLUMN);

if (!in_array('fk_kj_cr_quoted_by', $fks, true)) {
    $connection->exec("
        ALTER TABLE kj_custom_requests
        ADD CONSTRAINT fk_kj_cr_quoted_by FOREIGN KEY (quoted_by)
            REFERENCES kj_users (id) ON DELETE SET NULL
    ");
    echo "fk_kj_cr_quoted_by added.\n";
}
if (!in_array('fk_kj_cr_order', $fks, true)) {
    $connection->exec("
        ALTER TABLE kj_custom_requests
        ADD CONSTRAINT fk_kj_cr_order FOREIGN KEY (converted_order_id)
            REFERENCES kj_orders (id) ON DELETE SET NULL
    ");
    echo "fk_kj_cr_order added.\n";
}

// 2. Quotation history table.
$connection->exec("
    CREATE TABLE IF NOT EXISTS kj_custom_request_quotes (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        request_id BIGINT UNSIGNED NOT NULL,
        quoted_price DECIMAL(10,2) NOT NULL,
        description TEXT NULL,
        status ENUM('sent','accepted','rejected','superseded') NOT NULL DEFAULT 'sent',
        quoted_by BIGINT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        responded_at DATETIME NULL,
        PRIMARY KEY (id),
        KEY idx_kj_cq_request (request_id),
        CONSTRAINT fk_kj_cq_request FOREIGN KEY (request_id)
            REFERENCES kj_custom_requests (id) ON DELETE CASCADE,
        CONSTRAINT fk_kj_cq_admin FOREIGN KEY (quoted_by)
            REFERENCES kj_users (id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");
echo "kj_custom_request_quotes ready.\n";

// 3. kj_notifications: in_app channel + read_at.
$channel = $connection->query("
    SELECT COLUMN_TYPE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'kj_notifications'
      AND COLUMN_NAME = 'channel'
")->fetchColumn();
if (is_string($channel) && strpos($channel, "'in_app'") === false) {
    $connection->exec("
        ALTER TABLE kj_notifications
        MODIFY COLUMN channel ENUM('email','whatsapp','in_app') NOT NULL
    ");
    echo "kj_notifications.channel extended.\n";
} else {
    echo "kj_notifications.channel already supports in_app.\n";
}

if (!$hasColumn('kj_notifications', 'read_at')) {
    $connection->exec("
        ALTER TABLE kj_notifications
        ADD COLUMN read_at DATETIME NULL AFTER sent_at
    ");
    echo "kj_notifications.read_at added.\n";
} else {
    echo "kj_notifications.read_at already exists.\n";
}

echo "Quotes/notifications schema migration complete.\n";
