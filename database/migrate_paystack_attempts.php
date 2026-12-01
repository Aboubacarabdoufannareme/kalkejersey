<?php

// CLI-only migration: Paystack payment-attempt tracking.
// kj_paystack_attempts records every hosted-checkout attempt against
// an existing kj_payments row. A payment may have many attempts
// (customer retries), each with its own unique Paystack reference —
// earlier references are never overwritten.
//
// Idempotent — safe to re-run. Never deletes or modifies existing
// orders, payments, refunds or events. Never reachable via web.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script can only be run from the command line.');
}

require_once __DIR__ . '/../app/config/database.php';

$connection = (new Database())->connect();
$connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// ---------- verify prerequisites ----------

foreach (['kj_payments', 'kj_orders'] as $table) {
    $check = $connection->prepare("
        SELECT COUNT(*)
        FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t
    ");
    $check->execute([':t' => $table]);
    if ((int) $check->fetchColumn() === 0) {
        exit("{$table} does not exist — run the base schema first.\n");
    }
}

// ---------- kj_paystack_attempts ----------

$connection->exec("
    CREATE TABLE IF NOT EXISTS kj_paystack_attempts (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        payment_id BIGINT UNSIGNED NOT NULL,
        order_id BIGINT UNSIGNED NOT NULL,
        reference VARCHAR(150) NOT NULL,
        amount_pesewas INT UNSIGNED NOT NULL,
        currency CHAR(3) NOT NULL DEFAULT 'GHS',
        status ENUM('initialized','pending','successful','failed','abandoned')
            NOT NULL DEFAULT 'initialized',
        provider_reference VARCHAR(64) DEFAULT NULL,
        access_code VARCHAR(100) DEFAULT NULL,
        authorization_url VARCHAR(500) DEFAULT NULL,
        metadata TEXT DEFAULT NULL,
        error_message VARCHAR(255) DEFAULT NULL,
        settled_at DATETIME DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_kj_paystack_attempts_reference (reference),
        KEY idx_kj_paystack_attempts_payment (payment_id),
        KEY idx_kj_paystack_attempts_order (order_id),
        KEY idx_kj_paystack_attempts_status (status),
        KEY idx_kj_paystack_attempts_created (created_at),
        CONSTRAINT fk_kj_paystack_attempts_payment
            FOREIGN KEY (payment_id) REFERENCES kj_payments (id)
            ON DELETE CASCADE,
        CONSTRAINT fk_kj_paystack_attempts_order
            FOREIGN KEY (order_id) REFERENCES kj_orders (id)
            ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");
echo "kj_paystack_attempts ready.\n";

// ---------- post-migration verification (read-only) ----------

echo "\n--- verification ---\n";

$indexes = $connection->query("
    SELECT INDEX_NAME, NON_UNIQUE,
           GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'kj_paystack_attempts'
    GROUP BY INDEX_NAME, NON_UNIQUE
");
foreach ($indexes->fetchAll() as $idx) {
    $kind = ((int) $idx['NON_UNIQUE'] === 0) ? 'UNIQUE' : 'INDEX';
    echo "kj_paystack_attempts {$kind} {$idx['INDEX_NAME']}: {$idx['cols']}\n";
}

$fks = $connection->query("
    SELECT CONSTRAINT_NAME, REFERENCED_TABLE_NAME
    FROM information_schema.KEY_COLUMN_USAGE
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'kj_paystack_attempts'
      AND REFERENCED_TABLE_NAME IS NOT NULL
");
foreach ($fks->fetchAll() as $fk) {
    echo "kj_paystack_attempts FK {$fk['CONSTRAINT_NAME']} -> {$fk['REFERENCED_TABLE_NAME']}\n";
}

$payments = $connection->query("SELECT COUNT(*) FROM kj_payments")->fetchColumn();
echo "kj_payments row count (unchanged): {$payments}\n";

echo "Paystack attempts migration complete.\n";
