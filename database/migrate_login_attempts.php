<?php
require_once __DIR__ . '/../app/config/database.php';

try {
    $db = new Database();
    $pdo = $db->connect();
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS kj_login_attempts (
            id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            email_hash   CHAR(64)        NOT NULL,
            ip_address   VARCHAR(45)     NOT NULL,
            attempted_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_email_time (email_hash, attempted_at),
            KEY idx_ip_time   (ip_address, attempted_at),
            KEY idx_attempted_at (attempted_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    echo "✅ kj_login_attempts table ready\n";
} catch (Throwable $e) {
    fwrite(STDERR, "❌ " . $e->getMessage() . "\n");
    exit(1);
}
