<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../app/services/Paystack.php';

try {
    $p = new Paystack();
    echo "✅ Paystack initialized\n";
    // Show which key it's using without leaking the full secret
    if (method_exists($p, 'getPublicKey')) {
        echo "Public key prefix: " . substr($p->getPublicKey(), 0, 12) . "...\n";
    }
} catch (Throwable $e) {
    echo "❌ Paystack failed: " . $e->getMessage() . "\n";
    echo "File: " . $e->getFile() . ":" . $e->getLine() . "\n";
}
