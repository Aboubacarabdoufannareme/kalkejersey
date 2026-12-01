<?php

// CLI-only migration: inventory management schema.
// - kj_stock_movements: audit trail for every stock change.
// - kj_product_variants.low_stock_threshold: per-variant alert threshold.
// - UNIQUE (product_id, version, size) on kj_product_variants.
// Safe to re-run. Aborts loudly if duplicate variant combos exist.
// Never reachable through a web server.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script can only be run from the command line.');
}

require_once __DIR__ . '/../app/config/database.php';

$connection = (new Database())->connect();
$connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// 1. Duplicate check before adding the unique key.
$dupes = $connection->query("
    SELECT product_id, version, UPPER(size) AS norm_size, COUNT(*) AS c
    FROM kj_product_variants
    GROUP BY product_id, version, norm_size
    HAVING c > 1
")->fetchAll(PDO::FETCH_ASSOC);

if ($dupes) {
    fwrite(STDERR, "Duplicate (product_id, version, size) combos found — resolve before migrating:\n");
    foreach ($dupes as $d) {
        fwrite(STDERR, json_encode($d) . "\n");
    }
    exit(1);
}

// 2. kj_stock_movements table.
$connection->exec("
    CREATE TABLE IF NOT EXISTS kj_stock_movements (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        variant_id BIGINT UNSIGNED NOT NULL,
        movement_type ENUM('order','cancel_restore','admin_adjust','correction') NOT NULL,
        quantity_change INT NOT NULL,
        previous_quantity INT UNSIGNED NOT NULL,
        new_quantity INT UNSIGNED NOT NULL,
        reason VARCHAR(255) NULL,
        admin_user_id BIGINT UNSIGNED NULL,
        order_id BIGINT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_kj_sm_variant (variant_id),
        KEY idx_kj_sm_created (created_at),
        KEY idx_kj_sm_order (order_id),
        CONSTRAINT fk_kj_sm_variant FOREIGN KEY (variant_id)
            REFERENCES kj_product_variants (id) ON DELETE CASCADE,
        CONSTRAINT fk_kj_sm_admin FOREIGN KEY (admin_user_id)
            REFERENCES kj_users (id) ON DELETE SET NULL,
        CONSTRAINT fk_kj_sm_order FOREIGN KEY (order_id)
            REFERENCES kj_orders (id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");
echo "kj_stock_movements ready.\n";

// 3. low_stock_threshold column.
$col = $connection->query("
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'kj_product_variants'
      AND COLUMN_NAME = 'low_stock_threshold'
")->fetchColumn();

if (!(int) $col) {
    $connection->exec("
        ALTER TABLE kj_product_variants
        ADD COLUMN low_stock_threshold SMALLINT UNSIGNED NOT NULL DEFAULT 5
            AFTER stock_quantity
    ");
    echo "low_stock_threshold column added.\n";
} else {
    echo "low_stock_threshold already exists.\n";
}

// 4. Unique (product_id, version, size) — size normalized to uppercase.
$idx = $connection->query("
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'kj_product_variants'
      AND INDEX_NAME = 'uq_kj_variant_product_version_size'
")->fetchColumn();

if (!(int) $idx) {
    // Normalize existing sizes to uppercase so 's' and 'S' cannot collide.
    $connection->exec("UPDATE kj_product_variants SET size = UPPER(size)");
    $connection->exec("
        ALTER TABLE kj_product_variants
        ADD UNIQUE KEY uq_kj_variant_product_version_size (product_id, version, size)
    ");
    echo "uq_kj_variant_product_version_size added.\n";
} else {
    echo "uq_kj_variant_product_version_size already exists.\n";
}

echo "Inventory schema migration complete.\n";
