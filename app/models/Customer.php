<?php

// Customer profile and password management.
// Only ever updates full_name, email, phone and password_hash —
// role, is_active and id are never writable through this model.
class Customer
{
    private PDO $connection;

    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
    }

    // Profile fields only — the password hash is never selected.
    public function getProfile(int $customerId): ?array
    {
        $statement = $this->connection->prepare("
            SELECT id, full_name, email, phone
            FROM kj_users
            WHERE id = :id
            LIMIT 1
        ");
        $statement->execute(['id' => $customerId]);
        $user = $statement->fetch();

        return $user === false ? null : $user;
    }

    // Update name/email/phone. Email must stay unique across all
    // users except this customer. Returns a result array with
    // field-level 'errors' for the form.
    public function updateProfile(
        int $customerId,
        string $fullName,
        string $email,
        string $phone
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

        if (!empty($errors)) {
            return ['success' => false, 'errors' => $errors, 'message' => 'Please fix the errors below.'];
        }

        // Friendly pre-check; the UNIQUE index + 1062 catch below
        // cover the race between this check and the UPDATE.
        $exists = $this->connection->prepare("
            SELECT id FROM kj_users
            WHERE email = :email AND id != :id
            LIMIT 1
        ");
        $exists->execute(['email' => $email, 'id' => $customerId]);

        if ($exists->fetch()) {
            return [
                'success' => false,
                'errors' => ['email' => 'This email is already in use.'],
                'message' => 'Profile was not updated.',
            ];
        }

        try {
            $statement = $this->connection->prepare("
                UPDATE kj_users
                SET full_name = :full_name,
                    email = :email,
                    phone = :phone
                WHERE id = :id
            ");
            $statement->execute([
                'full_name' => $fullName,
                'email' => $email,
                'phone' => $phone !== '' ? $phone : null,
                'id' => $customerId,
            ]);
        } catch (PDOException $error) {
            error_log($error->getMessage());

            if (($error->errorInfo[1] ?? null) === 1062) {
                return [
                    'success' => false,
                    'errors' => ['email' => 'This email is already in use.'],
                    'message' => 'Profile was not updated.',
                ];
            }

            return [
                'success' => false,
                'errors' => [],
                'message' => 'Could not update your profile. Please try again.',
            ];
        }

        return [
            'success' => true,
            'errors' => [],
            'message' => 'Profile updated successfully.',
        ];
    }

    // Change password. The current password must verify against the
    // stored hash before anything is written. Returns result array.
    public function changePassword(
        int $customerId,
        string $currentPassword,
        string $newPassword,
        string $passwordConfirm
    ): array {
        $errors = [];

        if (mb_strlen($newPassword) < 8 || mb_strlen($newPassword) > 72) {
            $errors['new_password'] = 'New password must be between 8 and 72 characters.';
        } elseif ($newPassword !== $passwordConfirm) {
            $errors['password_confirm'] = 'Passwords do not match.';
        }

        if (!empty($errors)) {
            return ['success' => false, 'errors' => $errors, 'message' => 'Please fix the errors below.'];
        }

        $statement = $this->connection->prepare("
            SELECT password_hash
            FROM kj_users
            WHERE id = :id
            LIMIT 1
        ");
        $statement->execute(['id' => $customerId]);
        $hash = $statement->fetchColumn();

        if ($hash === false
            || !password_verify($currentPassword, (string) $hash)) {
            return [
                'success' => false,
                'errors' => ['current_password' => 'Your current password is incorrect.'],
                'message' => 'Password was not changed.',
            ];
        }

        try {
            $update = $this->connection->prepare("
                UPDATE kj_users
                SET password_hash = :password_hash
                WHERE id = :id
            ");
            $update->execute([
                'password_hash' => password_hash($newPassword, PASSWORD_DEFAULT),
                'id' => $customerId,
            ]);
        } catch (PDOException $error) {
            error_log($error->getMessage());

            return [
                'success' => false,
                'errors' => [],
                'message' => 'Could not change your password. Please try again.',
            ];
        }

        return [
            'success' => true,
            'errors' => [],
            'message' => 'Password changed successfully.',
        ];
    }
}
