<?php

// Database-backed login throttle.
//
// Policy: 5 failed attempts within a 15-minute window, per normalized
// email AND per IP address, triggers a 15-minute cooldown. Blocked
// attempts are NOT recorded, so the cooldown always expires 15 minutes
// after the last recorded failure — accounts can never be locked
// permanently and attackers cannot extend the window indefinitely.
//
// Only a SHA-256 hash of the normalized email is stored — never the
// email itself and never any password material.
class LoginThrottle
{
    private const MAX_ATTEMPTS = 5;
    private const WINDOW_MINUTES = 15;
    private const RETENTION_HOURS = 24;

    private PDO $connection;

    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
    }

    public function isBlocked(string $email, string $ip): bool
    {
        $statement = $this->connection->prepare("
            SELECT
                SUM(email_hash = :email_hash) AS email_failures,
                SUM(ip_address = :ip_address) AS ip_failures
            FROM kj_login_attempts
            WHERE attempted_at > (
                NOW() - INTERVAL :window_minute MINUTE
            )
        ");

        $statement->bindValue(
            'email_hash',
            $this->emailHash($email),
            PDO::PARAM_STR
        );
        $statement->bindValue('ip_address', $ip, PDO::PARAM_STR);
        $statement->bindValue(
            'window_minute',
            self::WINDOW_MINUTES,
            PDO::PARAM_INT
        );
        $statement->execute();

        $counts = $statement->fetch();

        if (!$counts) {
            return false;
        }

        return (int) $counts['email_failures'] >= self::MAX_ATTEMPTS
            || (int) $counts['ip_failures'] >= self::MAX_ATTEMPTS;
    }

    public function recordFailure(string $email, string $ip): void
    {
        $statement = $this->connection->prepare("
            INSERT INTO kj_login_attempts (
                email_hash,
                ip_address
            ) VALUES (
                :email_hash,
                :ip_address
            )
        ");

        $statement->execute([
            'email_hash' => $this->emailHash($email),
            'ip_address' => $ip,
        ]);

        $this->prune();
    }

    // Called after a successful login: resets both counters that
    // belong to this login context.
    public function clear(string $email, string $ip): void
    {
        $statement = $this->connection->prepare("
            DELETE FROM kj_login_attempts
            WHERE email_hash = :email_hash
               OR ip_address = :ip_address
        ");

        $statement->execute([
            'email_hash' => $this->emailHash($email),
            'ip_address' => $ip,
        ]);
    }

    // Drop rows older than the retention period so the table stays
    // small. Runs on each recorded failure.
    private function prune(): void
    {
        $statement = $this->connection->prepare("
            DELETE FROM kj_login_attempts
            WHERE attempted_at < (
                NOW() - INTERVAL :retention_hour HOUR
            )
        ");

        $statement->bindValue(
            'retention_hour',
            self::RETENTION_HOURS,
            PDO::PARAM_INT
        );
        $statement->execute();
    }

    // Deterministic, non-reversible identifier for the normalized
    // email address. Normalization: trim + lowercase.
    private function emailHash(string $email): string
    {
        return hash('sha256', mb_strtolower(trim($email)));
    }
}
