<?php

// CLI-only migration: administrator management support.
// - kj_users.last_login_at: displayed in the admin list.
// - kj_admin_activity: audit log for admin account actions.
// Safe to re-run. Never reachable through a web server.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script can only be run from the command line.');
}

require_once __DIR__ . '/../app/config/database.php';

$connection = (new Database())->connect();
$connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// 1. last_login_at on kj_users.
$col = $connection->query("
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'kj_users'
      AND COLUMN_NAME = 'last_login_at'
")->fetchColumn();

if (!(int) $col) {
    $connection->exec("
        ALTER TABLE kj_users
        ADD COLUMN last_login_at DATETIME NULL AFTER is_active
    ");
    echo "kj_users.last_login_at added.\n";
} else {
    echo "kj_users.last_login_at already exists.\n";
}

// 2. kj_admin_activity audit table.
$connection->exec("
    CREATE TABLE IF NOT EXISTS kj_admin_activity (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        admin_user_id BIGINT UNSIGNED NOT NULL,
        action VARCHAR(100) NOT NULL,
        target_type VARCHAR(50) NULL,
        target_id BIGINT UNSIGNED NULL,
        details TEXT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_kj_aa_admin (admin_user_id),
        KEY idx_kj_aa_created (created_at),
        CONSTRAINT fk_kj_aa_admin FOREIGN KEY (admin_user_id)
            REFERENCES kj_users (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");
echo "kj_admin_activity ready.\n";

echo "Admin management schema migration complete.\n";
