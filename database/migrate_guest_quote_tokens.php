<?php

// CLI-only migration: secure guest response tokens for custom-request
// quotations. Guest requests (user_id IS NULL) cannot use the
// authenticated account workflow, so each sent quotation gets a
// single-use, expiring token. Only the SHA-256 hash is stored — the
// raw token exists only in the response URL shown to the admin.
// Safe to re-run. Never reachable through a web server.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script can only be run from the command line.');
}

require_once __DIR__ . '/../app/config/database.php';

$connection = (new Database())->connect();
$connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$connection->exec("
    CREATE TABLE IF NOT EXISTS kj_quote_guest_tokens (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        quote_id BIGINT UNSIGNED NOT NULL,
        request_id BIGINT UNSIGNED NOT NULL,
        token_hash CHAR(64) NOT NULL,
        expires_at DATETIME NOT NULL,
        used_at DATETIME NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_kj_qgt_hash (token_hash),
        KEY idx_kj_qgt_quote (quote_id),
        KEY idx_kj_qgt_request (request_id),
        CONSTRAINT fk_kj_qgt_quote FOREIGN KEY (quote_id)
            REFERENCES kj_custom_request_quotes (id) ON DELETE CASCADE,
        CONSTRAINT fk_kj_qgt_request FOREIGN KEY (request_id)
            REFERENCES kj_custom_requests (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");
echo "kj_quote_guest_tokens ready.\n";
echo "Guest quote token migration complete.\n";
