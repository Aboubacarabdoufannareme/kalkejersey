<?php

// CLI-only administrator account creation.
// This script must never be reachable through a web server.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script can only be run from the command line.');
}

require_once __DIR__ . '/../app/config/database.php';

$database = new Database();
$connection = $database->connect();

function prompt(string $label): string
{
    echo $label;
    $line = fgets(STDIN);

    if ($line === false) {
        echo "\n";
        exit(1);
    }

    return trim($line);
}

function ask(string $label, callable $validate, string $error): ?string
{
    while (true) {
        $value = prompt($label);

        if ($validate($value)) {
            return $value;
        }

        echo "Error: {$error}\n";
    }
}

echo "KalkeJersey - Administrator Account Creation\n";
echo "(CLI only. Passwords are not echoed to logs or stored in plain text.)\n\n";

do {
    $fullName = ask(
        'Full name: ',
        fn($v) => $v !== '' && mb_strlen($v) <= 150,
        'Name is required (max 150 characters).'
    );

    $email = ask(
        'Email: ',
        function ($v) {
            return $v !== ''
                && mb_strlen($v) <= 150
                && filter_var($v, FILTER_VALIDATE_EMAIL) !== false;
        },
        'A valid email address is required (max 150 characters).'
    );

    // Check for an existing account before asking for a password.
    $existsStatement = $connection->prepare("
        SELECT id FROM kj_users WHERE email = :email LIMIT 1
    ");
    $existsStatement->execute(['email' => $email]);

    if ($existsStatement->fetch()) {
        echo "Error: An account with this email already exists.\n\n";
        continue;
    }

    $password = ask(
        'Password (min 8 characters): ',
        fn($v) => strlen($v) >= 8 && strlen($v) <= 255,
        'Password must be between 8 and 255 characters.'
    );

    $confirm = prompt('Confirm password: ');

    if ($password !== $confirm) {
        echo "Error: Passwords do not match.\n\n";
        continue;
    }

    $insertStatement = $connection->prepare("
        INSERT INTO kj_users (
            full_name,
            email,
            password_hash,
            role,
            is_active
        ) VALUES (
            :full_name,
            :email,
            :password_hash,
            'admin',
            1
        )
    ");

    $insertStatement->execute([
        'full_name' => $fullName,
        'email' => $email,
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
    ]);

    echo "\nAdministrator account created: {$email} (ID "
        . $connection->lastInsertId() . ")\n\n";

    $again = prompt('Create another administrator? [y/N] ');

    if (strtolower($again) !== 'y' && strtolower($again) !== 'yes') {
        break;
    }

    echo "\n";
} while (true);

echo "Done.\n";
