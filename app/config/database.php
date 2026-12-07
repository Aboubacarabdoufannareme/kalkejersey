
<?php

class Database
{
    private string $host = "127.0.0.1";
    private string $database = "kalkejersey_db";
    private string $username = "root";
    private string $password = "";

    public function connect(): PDO
    {
        $config = $this->resolveConfig();

        try {
            $connection = new PDO(
                "mysql:host={$config['host']};dbname={$config['name']};charset=utf8mb4",
                $config['user'],
                $config['pass']
            );

            $connection->setAttribute(
                PDO::ATTR_ERRMODE,
                PDO::ERRMODE_EXCEPTION
            );

            $connection->setAttribute(
                PDO::ATTR_DEFAULT_FETCH_MODE,
                PDO::FETCH_ASSOC
            );

            return $connection;
        } catch (PDOException $error) {
            error_log($error->getMessage());

            throw new RuntimeException(
                "Database connection failed."
            );
        }
    }

    // Resolve DB credentials. Per-setting precedence:
    //   1. DB_* environment variable (non-empty)
    //   2. config/database_cred.php 'host'/'name'/'user'/'pass' entry
    //   3. XAMPP local-development defaults (non-production only)
    //
    // When APP_ENV=production every setting must resolve to a
    // non-empty value — there is no silent fallback to the local
    // defaults. Credential values are never logged or included in
    // exception messages.
    private function resolveConfig(): array
    {
        $production = getenv('APP_ENV') === 'production';

        $file = [];
        $credFile = dirname(__DIR__, 2) . '/config/database_cred.php';
        if (is_file($credFile)) {
            $loaded = require $credFile;
            if (is_array($loaded)) {
                $file = $loaded;
            }
        }

        $pick = function (string $env, string $key) use ($file) {
            $envValue = getenv($env);
            if ($envValue !== false && $envValue !== '') {
                return $envValue;
            }
            $fileValue = $file[$key] ?? null;
            if (is_string($fileValue) && $fileValue !== '') {
                return $fileValue;
            }
            return null;
        };

        $host = $pick('DB_HOST', 'host');
        $name = $pick('DB_NAME', 'name');
        $user = $pick('DB_USER', 'user');
        $pass = $pick('DB_PASS', 'pass');

        if ($production) {
            foreach ([
                'DB_HOST' => $host,
                'DB_NAME' => $name,
                'DB_USER' => $user,
                'DB_PASS' => $pass,
            ] as $var => $value) {
                if ($value === null) {
                    error_log(
                        "KalkeJersey: required database setting {$var} is not configured."
                    );

                    throw new RuntimeException(
                        "Database connection failed."
                    );
                }
            }
        }

        return [
            'host' => $host ?? $this->host,
            'name' => $name ?? $this->database,
            'user' => $user ?? $this->username,
            'pass' => $pass ?? $this->password,
        ];
    }
}
