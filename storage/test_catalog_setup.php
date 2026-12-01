<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

// Temporary catalog test data. Usage: php test_catalog_setup.php create|cleanup
require_once __DIR__ . '/../app/config/database.php';

$pdo = (new Database())->connect();
$mode = $argv[1] ?? 'create';

if ($mode === 'cleanup') {
    $pdo->exec("DELETE v FROM kj_product_variants v JOIN kj_products p ON v.product_id=p.id WHERE p.slug LIKE 'zz-cat-%'");
    $pdo->exec("DELETE FROM kj_products WHERE slug LIKE 'zz-cat-%'");
    echo "cleaned\n";
    exit;
}

// 14 active temp products + 1 inactive, distributed across categories.
$specs = [
    // slug suffix, name, category_id, price, active
    ['01', 'ZZ Catalog Test Alpha', 1, 50.00, 1],
    ['02', 'ZZ Catalog Test Bravo', 1, 150.00, 1],
    ['03', 'ZZ Catalog Test Charlie', 1, 80.00, 1],
    ['04', 'ZZ Catalog Test Delta', 1, 200.00, 1],
    ['05', 'ZZ Catalog Test Echo 100% Real', 1, 120.00, 1],
    ['06', 'ZZ Catalog Test Foxtrot_Special', 1, 90.00, 1],
    ['07', 'ZZ Catalog Test Golf', 2, 60.00, 1],
    ['08', 'ZZ Catalog Test Hotel', 2, 70.00, 1],
    ['09', 'ZZ Catalog Test India', 2, 110.00, 1],
    ['10', 'ZZ Catalog Test Juliett', 3, 85.00, 1],
    ['11', 'ZZ Catalog Test Kilo', 3, 95.00, 1],
    ['12', 'ZZ Catalog Test Lima', 3, 105.00, 1],
    ['13', 'ZZ Catalog Test Mike', 4, 75.00, 1],
    ['14', 'ZZ Catalog Test November', 4, 115.00, 1],
    ['15', 'ZZ Catalog Test Oscar Inactive', 1, 10.00, 0],
];

$insP = $pdo->prepare("INSERT INTO kj_products (category_id, name, slug, description, is_active)
    VALUES (:c, :n, :s, 'Temporary catalog test product', :a)");
$insV = $pdo->prepare("INSERT INTO kj_product_variants (product_id, sku, version, size, price, stock_quantity, is_active)
    VALUES (:p, :sku, 'fan', 'M', :price, 5, 1)");

foreach ($specs as [$num, $name, $cat, $price, $active]) {
    $slug = 'zz-cat-' . strtolower($num);
    $insP->execute(['c' => $cat, 'n' => $name, 's' => $slug, 'a' => $active]);
    $pid = (int) $pdo->lastInsertId();
    $insV->execute(['p' => $pid, 'sku' => 'ZZ-CAT-' . $num, 'price' => $price]);
}

echo "created " . count($specs) . " products\n";
