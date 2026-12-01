<?php

// Customer authentication. Completely separate from AdminAuth:
// different session keys (customer_*), different role check
// ('customer'), and logout preserves the PHP session so the
// shopping cart survives.
class CustomerAuth
{
    private PDO $connection;
    private ?array $customer = null;

    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
    }

    // Register a new customer. The role is always 'customer' —
    // it is hardcoded here and can never come from user input,
    // so registration can never create an admin account.
    //
    // Returns ['success' => bool, 'errors' => [...], 'message' => ...].
    public function register(
        string $fullName,
        string $email,
        string $phone,
        string $password,
        string $passwordConfirm
    ): array {
        $errors = [];

        $fullName = trim($fullName);
        $email = mb_strtolower(trim($email));
        $phone = trim($phone);

        if ($fullName === '' || mb_strlen($fullName) > 150) {
            $errors['full_name'] = 'Full name is required (max 150 characters).';
        }

        if ($email === ''
            || mb_strlen($email) > 150
            || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'A valid email address is required.';
        }

        if (mb_strlen($phone) > 30) {
            $errors['phone'] = 'Phone number is too long (max 30 characters).';
        }

        if (mb_strlen($password) < 8 || mb_strlen($password) > 72) {
            $errors['password'] = 'Password must be between 8 and 72 characters.';
        } elseif ($password !== $passwordConfirm) {
            $errors['password_confirm'] = 'Passwords do not match.';
        }

        if (!empty($errors)) {
            return ['success' => false, 'errors' => $errors, 'message' => 'Please fix the errors below.'];
        }

        // Email uniqueness is enforced by the UNIQUE index; the
        // pre-check gives a friendly error and the catch handles
        // the rare race between check and insert.
        $exists = $this->connection->prepare("
            SELECT id FROM kj_users WHERE email = :email LIMIT 1
        ");
        $exists->execute(['email' => $email]);

        if ($exists->fetch()) {
            return [
                'success' => false,
                'errors' => ['email' => 'An account with this email already exists.'],
                'message' => 'Registration failed.',
            ];
        }

        try {
            $statement = $this->connection->prepare("
                INSERT INTO kj_users (
                    full_name,
                    email,
                    phone,
                    password_hash,
                    role,
                    is_active
                ) VALUES (
                    :full_name,
                    :email,
                    :phone,
                    :password_hash,
                    'customer',
                    1
                )
            ");
            $statement->execute([
                'full_name' => $fullName,
                'email' => $email,
                'phone' => $phone !== '' ? $phone : null,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            ]);
        } catch (PDOException $error) {
            error_log($error->getMessage());

            if (($error->errorInfo[1] ?? null) === 1062) {
                return [
                    'success' => false,
                    'errors' => ['email' => 'An account with this email already exists.'],
                    'message' => 'Registration failed.',
                ];
            }

            return [
                'success' => false,
                'errors' => [],
                'message' => 'Registration failed. Please try again.',
            ];
        }

        return [
            'success' => true,
            'errors' => [],
            'message' => 'Account created. Please log in.',
        ];
    }

    // Verify credentials for a CUSTOMER account only.
    // Admin credentials always fail here (role check), and customer
    // credentials always fail in AdminAuth — the two systems are
    // fully separated.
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
        $statement->execute(['email' => mb_strtolower(trim($email))]);
        $user = $statement->fetch();

        if (!$user
            || $user['role'] !== 'customer'
            || !(int) $user['is_active']
            || !password_verify($password, $user['password_hash'])) {
            return false;
        }

        // Credentials verified: replace the session ID to prevent
        // fixation. The caller must migrate the cart afterwards —
        // the cart is keyed by the PHP session id.
        session_regenerate_id(true);

        $_SESSION['customer_id'] = (int) $user['id'];
        $_SESSION['customer_name'] = $user['full_name'];
        $_SESSION['customer_email'] = $user['email'];

        $this->customer = $user;

        return true;
    }

    // True when the session holds a valid, still-active customer.
    // Re-checked against the database on every request so
    // deactivated accounts lose access immediately.
    public function check(): bool
    {
        if ($this->customer !== null) {
            return true;
        }

        $id = $_SESSION['customer_id'] ?? null;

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
            || $user['role'] !== 'customer'
            || !(int) $user['is_active']) {
            $this->clearSession();

            return false;
        }

        $this->customer = $user;

        return true;
    }

    public function user(): ?array
    {
        return $this->check() ? $this->customer : null;
    }

    // Guard for customer account pages.
    public function requireCustomer(): void
    {
        if (!$this->check()) {
            flash_message('error', 'Please log in to continue.');
            header('Location: login.php');
            exit;
        }
    }

    // End ONLY the customer session. The PHP session itself and
    // the shopping cart are preserved deliberately.
    public function logout(): void
    {
        $this->customer = null;
        $this->clearSession();
    }

    private function clearSession(): void
    {
        unset(
            $_SESSION['customer_id'],
            $_SESSION['customer_name'],
            $_SESSION['customer_email']
        );
        $this->customer = null;
    }
}
