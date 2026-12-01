
<?php

class Database
{
    private string $host = "127.0.0.1";
    private string $database = "kalkejersey_db";
    private string $username = "root";
    private string $password = "";

    public function connect(): PDO
    {
        // Production must be explicitly declared via APP_ENV and provide
        // every DB_* variable. Never infer production from missing values:
        // without APP_ENV=production we are in local development and use
        // the XAMPP fallbacks below.
        if (getenv('APP_ENV') === 'production') {
            foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS'] as $var) {
                $value = getenv($var);

                if ($value === false || $value === '') {
                    error_log("KalkeJersey: required environment variable {$var} is not set.");

                    throw new RuntimeException(
                        "Database connection failed."
                    );
                }
            }
        }

        // Environment variables override the local development defaults.
        $host = getenv('DB_HOST') ?: $this->host;
        $name = getenv('DB_NAME') ?: $this->database;
        $user = getenv('DB_USER') ?: $this->username;
        $pass = getenv('DB_PASS');
        $pass = $pass === false ? $this->password : $pass;

        try {
            $connection = new PDO(
                "mysql:host={$host};dbname={$name};charset=utf8mb4",
                $user,
                $pass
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
}
