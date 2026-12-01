<?php

require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers.php';
require_once __DIR__ . '/../../app/models/AdminAuth.php';

no_store_headers();

$database = new Database();
$connection = $database->connect();

$auth = new AdminAuth($connection);

// Logout is a state change: POST + CSRF only.
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify()) {
    header('Location: index.php');
    exit;
}

$auth->logout();

header('Location: login.php');
exit;
