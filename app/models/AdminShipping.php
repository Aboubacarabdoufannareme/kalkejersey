<?php

// Admin shipping management: zones and rates CRUD.
// IMPORTANT: the approved Ghana rates (Accra GHS 50, elsewhere GHS 100)
// are data, not code — admins can edit them, but this module never
// changes them automatically. Zone/rate resolution at checkout is
// unchanged (Order::resolveShippingRate).
class AdminShipping
{
    private PDO $connection;

    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
    }

    public function listZones(): array
    {
        return $this->connection->query("
            SELECT z.*,
                   (SELECT COUNT(*) FROM kj_shipping_rates r WHERE r.zone_id = z.id) AS rate_count
            FROM kj_shipping_zones z
            ORDER BY z.is_active DESC, z.country, z.zone_name
        ")->fetchAll(PDO::FETCH_ASSOC);
    }

    public function listRates(): array
    {
        return $this->connection->query("
            SELECT r.*, z.zone_name, z.country, z.region, z.city
            FROM kj_shipping_rates r
            JOIN kj_shipping_zones z ON z.id = r.zone_id
            ORDER BY z.zone_name, r.delivery_method, r.id
        ")->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getZone(int $id): ?array
    {
        $stmt = $this->connection->prepare("SELECT * FROM kj_shipping_zones WHERE id = :id");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public function getRate(int $id): ?array
    {
        $stmt = $this->connection->prepare("SELECT * FROM kj_shipping_rates WHERE id = :id");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    // ---------- validation ----------

    // Returns [clean, errors].
    public static function validateZone(array $in): array
    {
        $errors = [];
        $clean = [];

        $name = trim((string) ($in['zone_name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 150) {
            $errors[] = 'Zone name is required (max 150 characters).';
        } else {
            $clean['zone_name'] = $name;
        }

        $country = trim((string) ($in['country'] ?? ''));
        if ($country === '' || mb_strlen($country) > 100) {
            $errors[] = 'Country is required (max 100 characters).';
        } else {
            $clean['country'] = $country;
        }

        $code = strtoupper(trim((string) ($in['country_code'] ?? '')));
        $clean['country_code'] = preg_match('/^[A-Z]{2}$/', $code) ? $code : null;
        if ($code !== '' && $clean['country_code'] === null) {
            $errors[] = 'Country code must be a 2-letter ISO code (e.g. GH).';
        }

        foreach (['region', 'city'] as $field) {
            $val = trim((string) ($in[$field] ?? ''));
            $clean[$field] = $val === '' ? null : mb_substr($val, 0, 100);
        }

        $currency = strtoupper(trim((string) ($in['currency'] ?? 'GHS')));
        $clean['currency'] = preg_match('/^[A-Z]{3}$/', $currency) ? $currency : 'GHS';

        $clean['is_active'] = !empty($in['is_active']) ? 1 : 0;

        return [$clean, $errors];
    }

    // Returns [clean, errors].
    public static function validateRate(array $in): array
    {
        $errors = [];
        $clean = [];

        $zoneId = (int) ($in['zone_id'] ?? 0);
        if ($zoneId <= 0) {
            $errors[] = 'A shipping zone is required.';
        } else {
            $clean['zone_id'] = $zoneId;
        }

        $method = trim((string) ($in['delivery_method'] ?? ''));
        if ($method === '' || mb_strlen($method) > 100) {
            $errors[] = 'Delivery method is required (max 100 characters).';
        } else {
            $clean['delivery_method'] = $method;
        }

        $provider = trim((string) ($in['delivery_provider'] ?? ''));
        $clean['delivery_provider'] = $provider === '' ? null : mb_substr($provider, 0, 100);

        $fee = filter_var($in['shipping_fee'] ?? null, FILTER_VALIDATE_FLOAT);
        if ($fee === false || $fee < 0 || $fee > 999999.99) {
            $errors[] = 'Shipping fee must be a valid amount (0 – 999,999.99).';
        } else {
            $clean['shipping_fee'] = round($fee, 2);
        }

        $currency = strtoupper(trim((string) ($in['currency'] ?? 'GHS')));
        $clean['currency'] = preg_match('/^[A-Z]{3}$/', $currency) ? $currency : 'GHS';

        foreach (['estimated_min_days', 'estimated_max_days'] as $field) {
            $raw = trim((string) ($in[$field] ?? ''));
            if ($raw === '') {
                $clean[$field] = null;
            } else {
                $days = filter_var($raw, FILTER_VALIDATE_INT);
                if ($days === false || $days < 0 || $days > 365) {
                    $errors[] = 'Estimated days must be a whole number between 0 and 365.';
                } else {
                    $clean[$field] = $days;
                }
            }
        }
        if (isset($clean['estimated_min_days'], $clean['estimated_max_days'])
            && $clean['estimated_min_days'] !== null
            && $clean['estimated_max_days'] !== null
            && $clean['estimated_max_days'] < $clean['estimated_min_days']) {
            $errors[] = 'Estimated max days cannot be less than min days.';
        }

        $clean['is_active'] = !empty($in['is_active']) ? 1 : 0;

        return [$clean, $errors];
    }

    // Exact-duplicate guard: same normalized country/region/city.
    // Returns the conflicting zone name or null.
    public function findZoneDuplicate(array $clean, int $excludeId = 0): ?string
    {
        $stmt = $this->connection->prepare("
            SELECT zone_name FROM kj_shipping_zones
            WHERE id <> :id
              AND LOWER(country) = LOWER(:country)
              AND COALESCE(UPPER(country_code),'') = COALESCE(UPPER(:code),'')
              AND COALESCE(LOWER(region),'') = COALESCE(LOWER(:region),'')
              AND COALESCE(LOWER(city),'') = COALESCE(LOWER(:city),'')
            LIMIT 1
        ");
        $stmt->execute([
            ':id' => $excludeId,
            ':country' => $clean['country'],
            ':code' => $clean['country_code'] ?? '',
            ':region' => $clean['region'] ?? '',
            ':city' => $clean['city'] ?? '',
        ]);
        $name = $stmt->fetchColumn();
        return $name === false ? null : (string) $name;
    }

    // ---------- writes ----------

    public function createZone(array $clean): int
    {
        $stmt = $this->connection->prepare("
            INSERT INTO kj_shipping_zones
                (zone_name, country, country_code, region, city, currency, is_active)
            VALUES (:name, :country, :code, :region, :city, :currency, :active)
        ");
        $stmt->execute([
            ':name' => $clean['zone_name'],
            ':country' => $clean['country'],
            ':code' => $clean['country_code'],
            ':region' => $clean['region'],
            ':city' => $clean['city'],
            ':currency' => $clean['currency'],
            ':active' => $clean['is_active'],
        ]);
        return (int) $this->connection->lastInsertId();
    }

    public function updateZone(int $id, array $clean): void
    {
        $stmt = $this->connection->prepare("
            UPDATE kj_shipping_zones
            SET zone_name = :name, country = :country, country_code = :code,
                region = :region, city = :city, currency = :currency,
                is_active = :active
            WHERE id = :id
        ");
        $stmt->execute([
            ':name' => $clean['zone_name'],
            ':country' => $clean['country'],
            ':code' => $clean['country_code'],
            ':region' => $clean['region'],
            ':city' => $clean['city'],
            ':currency' => $clean['currency'],
            ':active' => $clean['is_active'],
            ':id' => $id,
        ]);
    }

    public function setZoneActive(int $id, bool $active): void
    {
        $this->connection->prepare(
            "UPDATE kj_shipping_zones SET is_active = :a WHERE id = :id"
        )->execute([':a' => $active ? 1 : 0, ':id' => $id]);
    }

    public function createRate(array $clean): int
    {
        $stmt = $this->connection->prepare("
            INSERT INTO kj_shipping_rates
                (zone_id, delivery_method, delivery_provider, shipping_fee,
                 currency, estimated_min_days, estimated_max_days, is_active)
            VALUES (:zone, :method, :provider, :fee, :currency, :min, :max, :active)
        ");
        $stmt->execute([
            ':zone' => $clean['zone_id'],
            ':method' => $clean['delivery_method'],
            ':provider' => $clean['delivery_provider'],
            ':fee' => $clean['shipping_fee'],
            ':currency' => $clean['currency'],
            ':min' => $clean['estimated_min_days'],
            ':max' => $clean['estimated_max_days'],
            ':active' => $clean['is_active'],
        ]);
        return (int) $this->connection->lastInsertId();
    }

    public function updateRate(int $id, array $clean): void
    {
        $stmt = $this->connection->prepare("
            UPDATE kj_shipping_rates
            SET zone_id = :zone, delivery_method = :method,
                delivery_provider = :provider, shipping_fee = :fee,
                currency = :currency, estimated_min_days = :min,
                estimated_max_days = :max, is_active = :active
            WHERE id = :id
        ");
        $stmt->execute([
            ':zone' => $clean['zone_id'],
            ':method' => $clean['delivery_method'],
            ':provider' => $clean['delivery_provider'],
            ':fee' => $clean['shipping_fee'],
            ':currency' => $clean['currency'],
            ':min' => $clean['estimated_min_days'],
            ':max' => $clean['estimated_max_days'],
            ':active' => $clean['is_active'],
            ':id' => $id,
        ]);
    }

    public function setRateActive(int $id, bool $active): void
    {
        $this->connection->prepare(
            "UPDATE kj_shipping_rates SET is_active = :a WHERE id = :id"
        )->execute([':a' => $active ? 1 : 0, ':id' => $id]);
    }
}
