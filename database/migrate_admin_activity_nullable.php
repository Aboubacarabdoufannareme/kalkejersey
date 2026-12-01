<?php

// CLI-only migration: allow kj_admin_activity.admin_user_id to be NULL
// so failed administrator logins (no authenticated actor) can be
// audited. Successful actions still record the acting admin's id.
// Safe to re-run. Never reachable through a web server.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script can only be run from the command line.');
}

require_once __DIR__ . '/../app/config/database.php';

$connection = (new Database())->connect();
$connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$nullable = $connection->query("
    SELECT IS_NULLABLE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'kj_admin_activity'
      AND COLUMN_NAME = 'admin_user_id'
")->fetchColumn();

if ($nullable === 'YES') {
    echo "kj_admin_activity.admin_user_id already nullable — nothing to do.\n";
    exit(0);
}

$connection->exec("
    ALTER TABLE kj_admin_activity
    MODIFY admin_user_id BIGINT UNSIGNED NULL
");
echo "kj_admin_activity.admin_user_id is now nullable.\n";
echo "Admin activity migration complete.\n";
