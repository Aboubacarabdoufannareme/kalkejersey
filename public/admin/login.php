<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers.php';
require_once __DIR__ . '/../../app/models/AdminAuth.php';
require_once __DIR__ . '/../../app/models/LoginThrottle.php';

no_store_headers();

$database = new Database();
$connection = $database->connect();

$auth = new AdminAuth($connection);
$throttle = new LoginThrottle($connection);

// Client IP comes only from REMOTE_ADDR. Forwarded headers such as
// X-Forwarded-For are ignored because no trusted proxy is configured.
$clientIp = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');

// Already signed in: go straight to the dashboard.
if ($auth->check()) {
    header('Location: index.php');
    exit;
}

$errors = [];
$old = ['email' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        flash_message('error', 'Your session expired. Please try again.');
        header('Location: login.php');
        exit;
    }

    $old['email'] = trim((string) ($_POST['email'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    if ($old['email'] === ''
        || mb_strlen($old['email']) > 150
        || !filter_var($old['email'], FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'A valid email address is required.';
    }

    if ($password === '') {
        $errors['password'] = 'Password is required.';
    }

    if (empty($errors)) {
        if ($throttle->isBlocked($old['email'], $clientIp)) {
            // Checked before password verification so a blocked
            // context reveals nothing and cannot be used as an oracle.
            $errors['login'] = 'Too many login attempts. Please try again later.';
        } elseif ($auth->attempt($old['email'], $password)) {
            $throttle->clear($old['email'], $clientIp);

            header('Location: index.php');
            exit;
        } else {
            $throttle->recordFailure($old['email'], $clientIp);

            // Generic message: never reveal which part failed.
            $errors['login'] = 'Invalid email or password.';
        }
    }
}

$flashMessages = get_flash_messages();

$pageTitle = 'Admin Login | KalkeJersey';
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title><?= htmlspecialchars($pageTitle) ?></title>

    <link rel="stylesheet" href="../assets/css/style.css">
</head>

<body>

    <a class="skip-link" href="#main-content">Skip to main content</a>

    <main id="main-content">
        <?php require __DIR__ . '/../../app/views/admin/login.php'; ?>
    </main>

</body>

</html>
