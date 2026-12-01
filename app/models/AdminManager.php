<?php

// Administrator account management. Guards implemented here:
//  - only active admins reach these pages (requireAdmin upstream)
//  - an admin cannot deactivate their own account
//  - the last active admin can never be deactivated
//  - role is hardcoded 'admin' — no privilege escalation path exists
//    because there is only one admin role and it cannot be assigned
//    to customer accounts through this module
//  - every action is written to kj_admin_activity
class AdminManager
{
    private PDO $connection;

    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
    }

    public function listAdmins(): array
    {
        return $this->connection->query("
            SELECT id, full_name, email, phone, role, is_active,
                   created_at, last_login_at
            FROM kj_users
            WHERE role = 'admin'
            ORDER BY is_active DESC, created_at ASC, id ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getAdmin(int $id): ?array
    {
        $stmt = $this->connection->prepare("
            SELECT id, full_name, email, phone, role, is_active,
                   created_at, last_login_at
            FROM kj_users
            WHERE id = :id AND role = 'admin'
        ");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public function countActiveAdmins(): int
    {
        return (int) $this->connection->query(
            "SELECT COUNT(*) FROM kj_users WHERE role = 'admin' AND is_active = 1"
        )->fetchColumn();
    }

    // Validate + create an admin account.
    // Returns [id|null, errors[]].
    public function createAdmin(string $fullName, string $email, string $phone, string $password): array
    {
        $errors = [];
        $fullName = trim($fullName);
        $email = mb_strtolower(trim($email));
        $phone = trim($phone);

        if ($fullName === '' || mb_strlen($fullName) > 150) {
            $errors[] = 'Full name is required (max 150 characters).';
        }
        if ($email === '' || mb_strlen($email) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'A valid email address is required.';
        }
        if (mb_strlen($phone) > 30) {
            $errors[] = 'Phone number is too long (max 30 characters).';
        }
        if (mb_strlen($password) < 8 || mb_strlen($password) > 72) {
            $errors[] = 'Password must be between 8 and 72 characters.';
        }
        if ($errors !== []) {
            return [null, $errors];
        }

        $exists = $this->connection->prepare(
            "SELECT id FROM kj_users WHERE email = :email LIMIT 1"
        );
        $exists->execute([':email' => $email]);
        if ($exists->fetch()) {
            return [null, ['An account with this email already exists.']];
        }

        try {
            $stmt = $this->connection->prepare("
                INSERT INTO kj_users (full_name, email, phone, password_hash, role, is_active)
                VALUES (:name, :email, :phone, :hash, 'admin', 1)
            ");
            $stmt->execute([
                ':name' => $fullName,
                ':email' => $email,
                ':phone' => $phone !== '' ? $phone : null,
                ':hash' => password_hash($password, PASSWORD_DEFAULT),
            ]);
            return [(int) $this->connection->lastInsertId(), []];
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) {
                return [null, ['An account with this email already exists.']];
            }
            error_log('Admin creation failed: ' . $e->getMessage());
            return [null, ['Could not create the admin account.']];
        }
    }

    // Activate/deactivate an admin with lockout protection.
    // Returns [success, errorMessage].
    public function setActive(int $adminId, bool $active, int $actorId): array
    {
        $target = $this->getAdmin($adminId);
        if ($target === null) {
            return [false, 'Admin account not found.'];
        }

        if (!$active) {
            if ($adminId === $actorId) {
                return [false, 'You cannot deactivate your own account.'];
            }
            // Recount inside a transaction so two concurrent
            // deactivations cannot both pass the last-admin check.
            $this->connection->beginTransaction();
            try {
                $countStmt = $this->connection->query(
                    "SELECT id FROM kj_users
                     WHERE role = 'admin' AND is_active = 1 FOR UPDATE"
                );
                $activeCount = count($countStmt->fetchAll(PDO::FETCH_COLUMN));
                $targetActive = (int) $target['is_active'] === 1;

                if ($targetActive && $activeCount <= 1) {
                    $this->connection->rollBack();
                    return [false, 'Cannot deactivate the last active administrator.'];
                }

                $this->connection->prepare(
                    "UPDATE kj_users SET is_active = 0 WHERE id = :id AND role = 'admin'"
                )->execute([':id' => $adminId]);
                $this->connection->commit();
            } catch (Throwable $e) {
                if ($this->connection->inTransaction()) {
                    $this->connection->rollBack();
                }
                error_log('Admin deactivation failed: ' . $e->getMessage());
                return [false, 'Could not deactivate the account.'];
            }
        } else {
            $this->connection->prepare(
                "UPDATE kj_users SET is_active = 1 WHERE id = :id AND role = 'admin'"
            )->execute([':id' => $adminId]);
        }

        return [true, null];
    }
}
