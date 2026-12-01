<?php

// CLI-only migration: refund workflow support.
// kj_refunds records every refund attempt (full or partial) against a
// payment. Status lifecycle: pending -> processing -> completed/failed.
// Safe to re-run. Never reachable through a web server.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script can only be run from the command line.');
}

require_once __DIR__ . '/../app/config/database.php';

$connection = (new Database())->connect();
$connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$connection->exec("
    CREATE TABLE IF NOT EXISTS kj_refunds (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        payment_id BIGINT UNSIGNED NOT NULL,
        order_id BIGINT UNSIGNED NOT NULL,
        amount DECIMAL(10,2) NOT NULL,
        reason VARCHAR(255) NOT NULL,
        status ENUM('pending','processing','completed','failed','cancelled')
            NOT NULL DEFAULT 'pending',
        provider_reference VARCHAR(150) NULL,
        initiated_by BIGINT UNSIGNED NOT NULL,
        processed_at DATETIME NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_kj_ref_payment (payment_id),
        KEY idx_kj_ref_order (order_id),
        KEY idx_kj_ref_status (status),
        CONSTRAINT fk_kj_ref_payment FOREIGN KEY (payment_id)
            REFERENCES kj_payments (id) ON DELETE CASCADE,
        CONSTRAINT fk_kj_ref_order FOREIGN KEY (order_id)
            REFERENCES kj_orders (id) ON DELETE CASCADE,
        CONSTRAINT fk_kj_ref_admin FOREIGN KEY (initiated_by)
            REFERENCES kj_users (id) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");
echo "kj_refunds ready.\n";

echo "Refund schema migration complete.\n";
