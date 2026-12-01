<?php

// Configure session security before the session starts.
// Strict mode rejects uninitialized session IDs supplied by the client.
ini_set('session.use_strict_mode', '1');

// Secure flag is enabled only for real HTTPS requests. We deliberately
// ignore X-Forwarded-Proto because there is no trusted proxy configured.
$isHttps = !empty($_SERVER['HTTPS'])
    && strtolower((string) $_SERVER['HTTPS']) !== 'off';

session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'domain' => '',
    'secure' => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);

// Start the PHP session once, before any output.
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Generate (or reuse) the CSRF token for this session.
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

// Hidden input field containing the CSRF token.
function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="'
        . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8')
        . '">';
}

// Verify the CSRF token sent with a POST request.
function csrf_verify(): bool
{
    $token = $_POST['csrf_token'] ?? '';

    return is_string($token)
        && !empty($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}

// Prevent browsers and shared caches from storing responses that
// may contain admin/customer PII. Call before any output on pages
// that render private data.
function no_store_headers(): void
{
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
}

// Store a one-time flash message for the next page load.
function flash_message(string $type, string $message): void
{
    $_SESSION['flash'][] = [
        'type' => $type,
        'message' => $message,
    ];
}

// Return and clear all pending flash messages.
function get_flash_messages(): array
{
    $messages = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);

    return $messages;
}
