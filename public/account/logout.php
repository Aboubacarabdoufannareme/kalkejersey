<?php

require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers.php';
require_once __DIR__ . '/../../app/models/CustomerAuth.php';

no_store_headers();

$database = new Database();
$connection = $database->connect();

$auth = new CustomerAuth($connection);

// Logout is a state change: POST + CSRF only. GET requests are
// ignored entirely so link prefetchers cannot sign anyone out.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_verify()) {
    $auth->logout();
    flash_message('success', 'You have been logged out.');
}

header('Location: ../index.php');
exit;
