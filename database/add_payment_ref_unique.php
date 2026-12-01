<?php

// CLI-only migration: adds a composite unique index on
// kj_payments(payment_provider, transaction_reference) so the same
// provider/reference pair can never be recorded twice.
// Safe to re-run. Rows with NULL provider/reference are unaffected —
// MySQL treats NULLs as distinct in unique indexes.
// Never reachable through a web server.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script can only be run from the command line.');
}

require_once __DIR__ . '/../app/config/database.php';

$connection = (new Database())->connect();

$check = $connection->prepare("
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'kj_payments'
      AND INDEX_NAME = 'uq_kj_payments_provider_ref'
");
$check->execute();

if ((int) $check->fetchColumn() > 0) {
    echo "uq_kj_payments_provider_ref already exists — nothing to do.\n";
    exit(0);
}

// payment_provider varchar(100) + transaction_reference varchar(150)
// at utf8mb4 = 400 + 600 bytes = 1000 bytes, well under the 3072-byte
// InnoDB index limit. No table rebuild concern at this size.
$connection->exec("
    ALTER TABLE kj_payments
    ADD UNIQUE KEY uq_kj_payments_provider_ref
        (payment_provider, transaction_reference)
");

echo "uq_kj_payments_provider_ref created on kj_payments.\n";
