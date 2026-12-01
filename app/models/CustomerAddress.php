<?php

// Customer saved addresses (kj_addresses). Every method takes the
// authenticated customer's id and enforces ownership in SQL — an
// address id alone never grants access.
//
// Default-address policy: at most one is_default per customer,
// enforced transactionally by locking the kj_users row FOR UPDATE
// (serializes all address mutations for that customer). Deleting
// the default address promotes the most recently created remaining
// address; if none remain the customer simply has no default.
class CustomerAddress
{
    private PDO $connection;

    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
    }

    public function getAddresses(int $customerId): array
    {
        $statement = $this->connection->prepare("
            SELECT
                id,
                full_name,
                phone,
                country,
                region,
                city,
                address_line,
                delivery_notes,
                is_default
            FROM kj_addresses
            WHERE user_id = :user_id
            ORDER BY is_default DESC, id DESC
        ");
        $statement->execute(['user_id' => $customerId]);

        return $statement->fetchAll();
    }

    // Ownership-enforced single fetch. Null for missing OR foreign.
    public function getAddress(int $customerId, int $addressId): ?array
    {
        $statement = $this->connection->prepare("
            SELECT
                id,
                user_id,
                full_name,
                phone,
                country,
                region,
                city,
                address_line,
                delivery_notes,
                is_default
            FROM kj_addresses
            WHERE id = :id
              AND user_id = :user_id
            LIMIT 1
        ");
        $statement->execute(['id' => $addressId, 'user_id' => $customerId]);
        $address = $statement->fetch();

        return $address === false ? null : $address;
    }

    // Validate raw input. Returns [cleanData, errors].
    public static function validate(array $input): array
    {
        $errors = [];
        $data = [];

        $data['full_name'] = trim((string) ($input['full_name'] ?? ''));
        $data['phone'] = trim((string) ($input['phone'] ?? ''));
        $data['country'] = trim((string) ($input['country'] ?? ''));
        $data['region'] = trim((string) ($input['region'] ?? ''));
        $data['city'] = trim((string) ($input['city'] ?? ''));
        $data['address_line'] = trim((string) ($input['address_line'] ?? ''));
        $data['delivery_notes'] = trim((string) ($input['delivery_notes'] ?? ''));

        if ($data['full_name'] === '' || mb_strlen($data['full_name']) > 150) {
            $errors['full_name'] = 'Full name is required (max 150 characters).';
        }
        if ($data['phone'] === '' || mb_strlen($data['phone']) > 30) {
            $errors['phone'] = 'Phone number is required (max 30 characters).';
        }
        if ($data['country'] === '' || mb_strlen($data['country']) > 100) {
            $errors['country'] = 'Country is required (max 100 characters).';
        }
        if (mb_strlen($data['region']) > 100) {
            $errors['region'] = 'Region is too long (max 100 characters).';
        }
        if ($data['city'] === '' || mb_strlen($data['city']) > 100) {
            $errors['city'] = 'City is required (max 100 characters).';
        }
        if ($data['address_line'] === '' || mb_strlen($data['address_line']) > 255) {
            $errors['address_line'] = 'Delivery address is required (max 255 characters).';
        }
        if (mb_strlen($data['delivery_notes']) > 2000) {
            $errors['delivery_notes'] = 'Delivery notes are too long (max 2000 characters).';
        }

        return [$data, $errors];
    }

    // Serialize all address mutations for one customer by locking
    // their kj_users row. Must be called inside a transaction.
    private function lockCustomer(int $customerId): bool
    {
        $statement = $this->connection->prepare("
            SELECT id FROM kj_users WHERE id = :id FOR UPDATE
        ");
        $statement->execute(['id' => $customerId]);

        return (bool) $statement->fetch();
    }

    private function clearDefaults(int $customerId): void
    {
        $statement = $this->connection->prepare("
            UPDATE kj_addresses
            SET is_default = 0
            WHERE user_id = :user_id
              AND is_default = 1
        ");
        $statement->execute(['user_id' => $customerId]);
    }

    // Create an address. When $asDefault is true, existing defaults
    // are cleared first inside the same locked transaction.
    public function createAddress(int $customerId, array $data, bool $asDefault): array
    {
        try {
            $this->connection->beginTransaction();

            if (!$this->lockCustomer($customerId)) {
                $this->connection->rollBack();
                return $this->failure('Account not found.');
            }

            if ($asDefault) {
                $this->clearDefaults($customerId);
            }

            $statement = $this->connection->prepare("
                INSERT INTO kj_addresses (
                    user_id,
                    full_name,
                    phone,
                    country,
                    region,
                    city,
                    address_line,
                    delivery_notes,
                    is_default
                ) VALUES (
                    :user_id,
                    :full_name,
                    :phone,
                    :country,
                    :region,
                    :city,
                    :address_line,
                    :delivery_notes,
                    :is_default
                )
            ");
            $statement->execute([
                'user_id' => $customerId,
                'full_name' => $data['full_name'],
                'phone' => $data['phone'],
                'country' => $data['country'],
                'region' => $data['region'] !== '' ? $data['region'] : null,
                'city' => $data['city'],
                'address_line' => $data['address_line'],
                'delivery_notes' => $data['delivery_notes'] !== '' ? $data['delivery_notes'] : null,
                'is_default' => $asDefault ? 1 : 0,
            ]);

            $this->connection->commit();

            return ['success' => true, 'message' => 'Address saved.'];
        } catch (PDOException $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            error_log($error->getMessage());

            return $this->failure('Could not save the address. Please try again.');
        }
    }

    // Update an owned address. Ownership is enforced by the WHERE
    // clause; a foreign or missing id affects zero rows.
    public function updateAddress(int $customerId, int $addressId, array $data, bool $asDefault): array
    {
        try {
            $this->connection->beginTransaction();

            if (!$this->lockCustomer($customerId)) {
                $this->connection->rollBack();
                return $this->failure('Account not found.');
            }

            if ($asDefault) {
                $this->clearDefaults($customerId);
            }

            $statement = $this->connection->prepare("
                UPDATE kj_addresses
                SET
                    full_name = :full_name,
                    phone = :phone,
                    country = :country,
                    region = :region,
                    city = :city,
                    address_line = :address_line,
                    delivery_notes = :delivery_notes,
                    is_default = :is_default
                WHERE id = :id
                  AND user_id = :user_id
            ");
            $statement->execute([
                'full_name' => $data['full_name'],
                'phone' => $data['phone'],
                'country' => $data['country'],
                'region' => $data['region'] !== '' ? $data['region'] : null,
                'city' => $data['city'],
                'address_line' => $data['address_line'],
                'delivery_notes' => $data['delivery_notes'] !== '' ? $data['delivery_notes'] : null,
                'is_default' => $asDefault ? 1 : 0,
                'id' => $addressId,
                'user_id' => $customerId,
            ]);

            if ($statement->rowCount() === 0) {
                // Either the address is not ours or nothing changed.
                // Distinguish by an ownership-checked existence test.
                $exists = $this->connection->prepare("
                    SELECT id FROM kj_addresses
                    WHERE id = :id AND user_id = :user_id LIMIT 1
                ");
                $exists->execute(['id' => $addressId, 'user_id' => $customerId]);

                if (!$exists->fetch()) {
                    $this->connection->rollBack();
                    return $this->failure('Address not found.');
                }
            }

            $this->connection->commit();

            return ['success' => true, 'message' => 'Address updated.'];
        } catch (PDOException $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            error_log($error->getMessage());

            return $this->failure('Could not update the address. Please try again.');
        }
    }

    // Delete an owned address. If it was the default, the most
    // recently created remaining address is promoted inside the
    // same locked transaction.
    public function deleteAddress(int $customerId, int $addressId): array
    {
        try {
            $this->connection->beginTransaction();

            if (!$this->lockCustomer($customerId)) {
                $this->connection->rollBack();
                return $this->failure('Account not found.');
            }

            $address = $this->getAddress($customerId, $addressId);

            if (!$address) {
                $this->connection->rollBack();
                return $this->failure('Address not found.');
            }

            $wasDefault = (int) $address['is_default'] === 1;

            $delete = $this->connection->prepare("
                DELETE FROM kj_addresses
                WHERE id = :id AND user_id = :user_id
            ");
            $delete->execute(['id' => $addressId, 'user_id' => $customerId]);

            if ($wasDefault) {
                $promote = $this->connection->prepare("
                    UPDATE kj_addresses
                    SET is_default = 1
                    WHERE id = (
                        SELECT id FROM (
                            SELECT id FROM kj_addresses
                            WHERE user_id = :user_id
                            ORDER BY id DESC
                            LIMIT 1
                        ) AS next_addr
                    )
                ");
                $promote->execute(['user_id' => $customerId]);
            }

            $this->connection->commit();

            return ['success' => true, 'message' => 'Address deleted.'];
        } catch (PDOException $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            error_log($error->getMessage());

            return $this->failure('Could not delete the address. Please try again.');
        }
    }

    // Mark one owned address as the default, clearing all others.
    public function setDefaultAddress(int $customerId, int $addressId): array
    {
        try {
            $this->connection->beginTransaction();

            if (!$this->lockCustomer($customerId)) {
                $this->connection->rollBack();
                return $this->failure('Account not found.');
            }

            $address = $this->getAddress($customerId, $addressId);

            if (!$address) {
                $this->connection->rollBack();
                return $this->failure('Address not found.');
            }

            $this->clearDefaults($customerId);

            $set = $this->connection->prepare("
                UPDATE kj_addresses
                SET is_default = 1
                WHERE id = :id AND user_id = :user_id
            ");
            $set->execute(['id' => $addressId, 'user_id' => $customerId]);

            $this->connection->commit();

            return ['success' => true, 'message' => 'Default address updated.'];
        } catch (PDOException $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            error_log($error->getMessage());

            return $this->failure('Could not update the default address. Please try again.');
        }
    }

    private function failure(string $message): array
    {
        return ['success' => false, 'message' => $message];
    }
}
