<?php

// Tests for Database::resolveConfig() credential resolution.
// Uses reflection to inspect the resolved config WITHOUT connecting.
// Creates a temporary config/database_cred.php with FAKE values only;
// it is gitignored and deleted in finally. No real DB is contacted.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/../app/config/database.php';

$pass = 0;
$fail = 0;

function check(string $name, bool $cond): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "PASS  $name\n";
    } else {
        $fail++;
        echo "FAIL  $name\n";
    }
}

$credFile = dirname(__DIR__) . '/config/database_cred.php';
$hadFile = is_file($credFile);

$envBackup = [];
foreach (['APP_ENV', 'DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS'] as $v) {
    $envBackup[$v] = getenv($v);
}

function clearEnv(): void
{
    foreach (['APP_ENV', 'DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS'] as $v) {
        putenv($v);
    }
}

function resolve(): array
{
    static $method = null;
    if ($method === null) {
        $method = new ReflectionMethod(Database::class, 'resolveConfig');
        $method->setAccessible(true);
    }
    return $method->invoke(new Database());
}

function resolvesTo(array $cfg, string $host, string $name, string $user, string $pass): bool
{
    return $cfg['host'] === $host
        && $cfg['name'] === $name
        && $cfg['user'] === $user
        && $cfg['pass'] === $pass;
}

try {
    // ---------- Scenario 1: pure local XAMPP defaults ----------
    clearEnv();
    if (is_file($credFile)) {
        unlink($credFile);
    }
    $cfg = resolve();
    check('local: XAMPP defaults', resolvesTo($cfg, '127.0.0.1', 'kalkejersey_db', 'root', ''));

    // ---------- Scenario 2: env vars override defaults ----------
    putenv('DB_HOST=env-host');
    putenv('DB_NAME=env_db');
    putenv('DB_USER=env_user');
    putenv('DB_PASS=env_pass');
    $cfg = resolve();
    check('env: all four override', resolvesTo($cfg, 'env-host', 'env_db', 'env_user', 'env_pass'));
    clearEnv();

    // ---------- Scenario 3: file-based fake credentials ----------
    file_put_contents($credFile, <<<'PHP'
<?php
return [
    'host' => 'file-host',
    'name' => 'file_db',
    'user' => 'file_user',
    'pass' => 'file_pass',
];
PHP
    );
    $cfg = resolve();
    check('file: all four from database_cred.php', resolvesTo($cfg, 'file-host', 'file_db', 'file_user', 'file_pass'));

    // ---------- Scenario 4: env beats file per-setting ----------
    putenv('DB_NAME=env_wins_db');
    putenv('DB_PASS='); // set-but-empty counts as missing
    $cfg = resolve();
    check('env wins per-setting', $cfg['name'] === 'env_wins_db'
        && $cfg['host'] === 'file-host'
        && $cfg['user'] === 'file_user'
        && $cfg['pass'] === 'file_pass');
    clearEnv();

    // ---------- Scenario 5: partial file falls back per-setting ----------
    file_put_contents($credFile, <<<'PHP'
<?php
return [
    'host' => 'file-host',
    'name' => 'file_db',
];
PHP
    );
    $cfg = resolve();
    check('partial file: missing keys use XAMPP defaults',
        $cfg['host'] === 'file-host' && $cfg['name'] === 'file_db'
        && $cfg['user'] === 'root' && $cfg['pass'] === '');

    // ---------- Scenario 6: APP_ENV=production, nothing configured ----------
    putenv('APP_ENV=production');
    try {
        resolve();
        check('production: throws when unconfigured', false);
    } catch (RuntimeException $e) {
        check('production: throws when unconfigured', $e->getMessage() === 'Database connection failed.');
    }

    // ---------- Scenario 7: production + complete file works ----------
    file_put_contents($credFile, <<<'PHP'
<?php
return [
    'host' => 'prod-host',
    'name' => 'prod_db',
    'user' => 'prod_user',
    'pass' => 'prod_pass',
];
PHP
    );
    $cfg = resolve();
    check('production: file credentials accepted', resolvesTo($cfg, 'prod-host', 'prod_db', 'prod_user', 'prod_pass'));

    // ---------- Scenario 8: production + partial file still throws ----------
    file_put_contents($credFile, <<<'PHP'
<?php
return [
    'host' => 'prod-host',
    'name' => 'prod_db',
    'user' => 'prod_user',
    // 'pass' deliberately missing
];
PHP
    );
    try {
        resolve();
        check('production: incomplete file throws', false);
    } catch (RuntimeException $e) {
        check('production: incomplete file throws', true);
    }

    // ---------- Scenario 9: production + env vars work ----------
    unlink($credFile);
    putenv('DB_HOST=envh'); putenv('DB_NAME=envn');
    putenv('DB_USER=envu'); putenv('DB_PASS=envp');
    $cfg = resolve();
    check('production: env credentials accepted', resolvesTo($cfg, 'envh', 'envn', 'envu', 'envp'));
    clearEnv();

    // ---------- Scenario 10: non-production + file present uses file ----------
    file_put_contents($credFile, <<<'PHP'
<?php
return ['host' => 'h', 'name' => 'n', 'user' => 'u', 'pass' => 'p'];
PHP
    );
    $cfg = resolve();
    check('non-production: file still honored', resolvesTo($cfg, 'h', 'n', 'u', 'p'));

    // ---------- Scenario 11: malformed cred file is ignored ----------
    file_put_contents($credFile, '<?php return "not-an-array";');
    $cfg = resolve();
    check('malformed file: falls back to defaults', resolvesTo($cfg, '127.0.0.1', 'kalkejersey_db', 'root', ''));

    // ---------- Scenario 12: empty-string values treated as missing ----------
    file_put_contents($credFile, <<<'PHP'
<?php
return ['host' => '', 'name' => 'n', 'user' => 'u', 'pass' => 'p'];
PHP
    );
    $cfg = resolve();
    check('empty file values: per-key fallback', $cfg['host'] === '127.0.0.1' && $cfg['name'] === 'n');
} finally {
    clearEnv();
    foreach ($envBackup as $v => $val) {
        if ($val === false) {
            putenv($v);
        } else {
            putenv("$v=$val");
        }
    }
    if (!$hadFile && is_file($credFile)) {
        unlink($credFile);
    }
}

echo "\n=== DB CONFIG TESTS: $pass passed, $fail failed ===\n";
exit($fail === 0 ? 0 : 1);
