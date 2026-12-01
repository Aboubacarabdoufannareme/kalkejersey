<?php

require_once __DIR__ . '/AdminAudit.php';

class AdminAuth
{
    private PDO $connection;
    private ?array $admin = null;

    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
    }

    // Verify credentials and start an admin session.
    // Only active accounts with role 'admin' may log in.
    public function attempt(string $email, string $password): bool
    {
        $statement = $this->connection->prepare("
            SELECT
                id,
                full_name,
                email,
                password_hash,
                role,
                is_active
            FROM kj_users
            WHERE email = :email
            LIMIT 1
        ");
        $statement->execute(['email' => $email]);
        $user = $statement->fetch();

        if (!$user
            || $user['role'] !== 'admin'
            || !(int) $user['is_active']
            || !password_verify($password, $user['password_hash'])) {
            // Audit failed administrator logins. The actor is unknown,
            // so admin_user_id stays NULL; the attempted email is kept
            // in details for the security trail. Never log passwords.
            $this->auditLogin(null, 'admin.login_failed', $email);
            return false;
        }

        // Credentials are verified: replace the session ID to prevent
        // session fixation, then store only the admin identity.
        session_regenerate_id(true);

        $_SESSION['admin_id'] = (int) $user['id'];
        $_SESSION['admin_name'] = $user['full_name'];
        $_SESSION['admin_email'] = $user['email'];

        $this->admin = $user;

        $this->connection->prepare("
            UPDATE kj_users SET last_login_at = NOW() WHERE id = :id
        ")->execute([':id' => (int) $user['id']]);

        $this->auditLogin((int) $user['id'], 'admin.login', $email);

        return true;
    }

    // True when the session holds a valid, still-active admin.
    // The account is re-checked against the database on each request
    // so deactivated or demoted admins lose access immediately.
    public function check(): bool
    {
        if ($this->admin !== null) {
            return true;
        }

        $id = $_SESSION['admin_id'] ?? null;

        if (!is_numeric($id) || (int) $id <= 0) {
            return false;
        }

        $statement = $this->connection->prepare("
            SELECT
                id,
                full_name,
                email,
                role,
                is_active
            FROM kj_users
            WHERE id = :id
            LIMIT 1
        ");
        $statement->execute(['id' => (int) $id]);
        $user = $statement->fetch();

        if (!$user
            || $user['role'] !== 'admin'
            || !(int) $user['is_active']) {
            $this->clearSession();

            return false;
        }

        $this->admin = $user;

        return true;
    }

    public function user(): ?array
    {
        return $this->check() ? $this->admin : null;
    }

    // Guard for every admin entry point: redirects to the login page
    // when there is no valid admin session.
    public function requireAdmin(): void
    {
        if (!$this->check()) {
            flash_message('error', 'Please log in to continue.');
            header('Location: login.php');
            exit;
        }
    }

    // End the admin session. Callers should follow with a redirect;
    // the session is fully destroyed so nothing survives.
    public function logout(): void
    {
        $this->admin = null;
        $_SESSION = [];

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    // Audit-trail helper. AdminAudit::log() never throws, so a logging
    // failure cannot break or fake the login outcome.
    private function auditLogin(?int $adminId, string $action, string $email): void
    {
        (new AdminAudit($this->connection))->log(
            $adminId,
            $action,
            'admin_user',
            $adminId,
            'attempted_email=' . mb_substr($email, 0, 150)
        );
    }

    private function clearSession(): void
    {
        unset(
            $_SESSION['admin_id'],
            $_SESSION['admin_name'],
            $_SESSION['admin_email']
        );
        $this->admin = null;
    }
}
