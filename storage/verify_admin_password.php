<?php
// CLI-only check: does a typed password match a stored account?
// Prints ONLY pass/fail diagnostics — never the hash or password.
// Usage: php storage/verify_admin_password.php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../app/config/database.php';

function prompt(string $label): string
{
    echo $label;
    $line = fgets(STDIN);
    return $line === false ? '' : trim($line);
}

$email = prompt('Email: ');
$password = prompt('Password: ');

$pdo = (new Database())->connect();
$s = $pdo->prepare("
    SELECT id, full_name, role, is_active, password_hash
    FROM kj_users WHERE email = :e LIMIT 1
");
$s->execute(['e' => $email]);
$u = $s->fetch();

if (!$u) {
    echo "RESULT: no account with that email\n";
    exit(1);
}
echo "Account: {$u['full_name']} | role={$u['role']} | active={$u['is_active']}\n";

if ($u['role'] !== 'admin') {
    echo "RESULT: account is NOT an admin (role={$u['role']})\n";
    exit(1);
}
if (!(int) $u['is_active']) {
    echo "RESULT: admin account is INACTIVE\n";
    exit(1);
}

echo password_verify($password, $u['password_hash'])
    ? "RESULT: PASSWORD MATCHES — login should succeed\n"
    : "RESULT: password does NOT match the stored hash\n";
exit(0);
