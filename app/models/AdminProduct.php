<?php

// Admin product & variant management. All writes are transactional,
// validated server-side, and use prepared statements. Product deletion
// is intentionally not supported — deactivation is the safe path because
// kj_order_items and kj_product_variants reference product rows.
class AdminProduct
{
    public const VERSIONS = ['fan', 'pro'];
    public const SIZES = ['S', 'M', 'L', 'XL', 'XXL', 'XXXL'];
    public const MAX_PER_PAGE = 100;
    public const MAX_IMAGE_BYTES = 5 * 1024 * 1024;
    public const IMAGE_DIR = __DIR__ . '/../../public/assets/images/products/';
    public const IMAGE_URL_PREFIX = 'assets/images/products/';
    private const STATUSES = ['', 'active', 'inactive'];

    private PDO $connection;

    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
    }

    public static function clampPerPage(int $perPage): int
    {
        if ($perPage < 1) {
            return 20;
        }
        return min($perPage, self::MAX_PER_PAGE);
    }

    public static function sanitizeFilters(array $get): array
    {
        $filters = [
            'search' => trim((string) ($get['search'] ?? '')),
            'category_id' => 0,
            'status' => '',
        ];
        $filters['search'] = mb_substr($filters['search'], 0, 100);

        $categoryId = (int) ($get['category_id'] ?? 0);
        if ($categoryId > 0) {
            $filters['category_id'] = $categoryId;
        }

        $status = (string) ($get['status'] ?? '');
        if (in_array($status, self::STATUSES, true)) {
            $filters['status'] = $status;
        }

        return $filters;
    }

    private function whereClause(array $filters, array &$params): string
    {
        $clauses = ['1=1'];
        if ($filters['search'] !== '') {
            $clauses[] = '(p.name LIKE :search_name OR p.slug LIKE :search_slug
                OR EXISTS (SELECT 1 FROM kj_product_variants sv
                    WHERE sv.product_id = p.id AND sv.sku LIKE :search_sku))';
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $filters['search']) . '%';
            $params[':search_name'] = $like;
            $params[':search_slug'] = $like;
            $params[':search_sku'] = $like;
        }
        if ($filters['category_id'] > 0) {
            $clauses[] = 'p.category_id = :category_id';
            $params[':category_id'] = $filters['category_id'];
        }
        if ($filters['status'] === 'active') {
            $clauses[] = 'p.is_active = 1';
        } elseif ($filters['status'] === 'inactive') {
            $clauses[] = 'p.is_active = 0';
        }
        return implode(' AND ', $clauses);
    }

    public function countProducts(array $filters): int
    {
        $params = [];
        $where = $this->whereClause($filters, $params);
        $stmt = $this->connection->prepare(
            "SELECT COUNT(*) FROM kj_products p WHERE {$where}"
        );
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    public function listProducts(array $filters, int $page, int $perPage): array
    {
        $params = [];
        $where = $this->whereClause($filters, $params);
        $offset = ($page - 1) * $perPage;

        $stmt = $this->connection->prepare("
            SELECT p.id, p.name, p.slug, p.is_active, p.created_at,
                   c.name AS category_name,
                   (SELECT i.image_path FROM kj_product_images i
                       WHERE i.product_id = p.id
                       ORDER BY i.is_primary DESC, i.sort_order ASC, i.id ASC
                       LIMIT 1) AS primary_image,
                   (SELECT COUNT(*) FROM kj_product_variants v
                       WHERE v.product_id = p.id) AS variant_count,
                   (SELECT COUNT(*) FROM kj_product_variants v
                       WHERE v.product_id = p.id AND v.is_active = 1
                         AND v.stock_quantity > 0) AS available_variants,
                   (SELECT MIN(v.price) FROM kj_product_variants v
                       WHERE v.product_id = p.id AND v.is_active = 1) AS min_price
            FROM kj_products p
            LEFT JOIN kj_categories c ON c.id = p.category_id
            WHERE {$where}
            ORDER BY p.created_at DESC, p.id DESC
            LIMIT :lim OFFSET :off
        ");
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getProduct(int $id): ?array
    {
        $stmt = $this->connection->prepare("
            SELECT p.*, c.name AS category_name, c.slug AS category_slug
            FROM kj_products p
            LEFT JOIN kj_categories c ON c.id = p.category_id
            WHERE p.id = :id
        ");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public function getVariants(int $productId): array
    {
        $stmt = $this->connection->prepare("
            SELECT * FROM kj_product_variants
            WHERE product_id = :pid
            ORDER BY FIELD(version, 'fan', 'pro'),
                     FIELD(size, 'S','M','L','XL','XXL','XXXL'), id
        ");
        $stmt->execute([':pid' => $productId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getImages(int $productId): array
    {
        $stmt = $this->connection->prepare("
            SELECT * FROM kj_product_images
            WHERE product_id = :pid
            ORDER BY is_primary DESC, sort_order ASC, id ASC
        ");
        $stmt->execute([':pid' => $productId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getCategories(): array
    {
        return $this->connection
            ->query("SELECT id, name, is_active FROM kj_categories ORDER BY name")
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    // ---------- validation helpers ----------

    public static function slugify(string $name): string
    {
        $slug = mb_strtolower(trim($name));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
        $slug = trim($slug, '-');
        return $slug === '' ? 'product' : $slug;
    }

    private function uniqueSlug(string $base, int $excludeId = 0): string
    {
        $slug = $base;
        $i = 2;
        while (true) {
            $stmt = $this->connection->prepare(
                "SELECT COUNT(*) FROM kj_products WHERE slug = :s AND id <> :id"
            );
            $stmt->execute([':s' => $slug, ':id' => $excludeId]);
            if ((int) $stmt->fetchColumn() === 0) {
                return $slug;
            }
            $slug = $base . '-' . $i;
            $i++;
        }
    }

    // Validate product fields. Returns [clean, errors].
    public static function validateProduct(array $in): array
    {
        $errors = [];
        $clean = [];

        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 200) {
            $errors[] = 'Product name is required (max 200 characters).';
        } else {
            $clean['name'] = $name;
        }

        $categoryId = (int) ($in['category_id'] ?? 0);
        $clean['category_id'] = $categoryId > 0 ? $categoryId : null;

        $description = trim((string) ($in['description'] ?? ''));
        $clean['description'] = $description === '' ? null : mb_substr($description, 0, 10000);

        $isActive = !empty($in['is_active']) ? 1 : 0;
        $clean['is_active'] = $isActive;

        return [$clean, $errors];
    }

    // Validate a submitted variants matrix.
    // $in format: ['fan-S' => ['price'=>..,'stock'=>..,'is_active'=>..,'low_stock'=>..,'sku'=>..], ...]
    public function validateVariants(array $in, int $productId, string $productSlug): array
    {
        $errors = [];
        $variants = [];
        $seen = [];

        foreach ($in as $key => $row) {
            if (!is_array($row)) {
                continue;
            }
            // Key format: "{version}-{size}" e.g. "fan-XL"
            if (!preg_match('/^(fan|pro)-([A-Z]{1,4})$/', (string) $key, $m)) {
                continue;
            }
            [, $version, $size] = $m;
            if (!in_array($version, self::VERSIONS, true) || !in_array($size, self::SIZES, true)) {
                continue;
            }

            // Skip entirely empty rows (admin left the cell blank).
            $priceRaw = trim((string) ($row['price'] ?? ''));
            $stockRaw = trim((string) ($row['stock'] ?? ''));
            if ($priceRaw === '' && $stockRaw === '') {
                continue;
            }

            $comboKey = $version . '-' . $size;
            if (isset($seen[$comboKey])) {
                $errors[] = "Duplicate variant row for {$version} / {$size}.";
                continue;
            }
            $seen[$comboKey] = true;

            $price = null;
            if ($priceRaw !== '') {
                $price = filter_var($priceRaw, FILTER_VALIDATE_FLOAT);
                if ($price === false || $price < 0 || $price > 999999.99) {
                    $errors[] = "Invalid price for {$version} / {$size}.";
                    continue;
                }
                $price = round($price, 2);
            } else {
                $errors[] = "Price is required for {$version} / {$size}.";
                continue;
            }

            $stock = 0;
            if ($stockRaw !== '') {
                $stock = filter_var($stockRaw, FILTER_VALIDATE_INT);
                if ($stock === false || $stock < 0 || $stock > 4294967295) {
                    $errors[] = "Invalid stock quantity for {$version} / {$size}.";
                    continue;
                }
            }

            $lowStock = isset($row['low_stock']) && $row['low_stock'] !== ''
                ? filter_var($row['low_stock'], FILTER_VALIDATE_INT) : 5;
            if ($lowStock === false || $lowStock < 0 || $lowStock > 65535) {
                $lowStock = 5;
            }

            $sku = trim((string) ($row['sku'] ?? ''));
            if ($sku === '') {
                $sku = $productSlug . '-' . $version . '-' . strtolower($size);
            }
            $sku = mb_substr($sku, 0, 100);

            $variants[] = [
                'version' => $version,
                'size' => $size,
                'sku' => $sku,
                'price' => $price,
                'stock_quantity' => $stock,
                'is_active' => !empty($row['is_active']) ? 1 : 0,
                'low_stock_threshold' => $lowStock,
            ];
        }

        if ($variants === [] && $errors === []) {
            $errors[] = 'At least one variant (version + size + price) is required.';
        }

        // SKU uniqueness across all products.
        if ($variants !== []) {
            $skus = array_column($variants, 'sku');
            $placeholders = [];
            $params = [':pid' => $productId];
            foreach ($skus as $i => $sku) {
                $key = ':sku' . $i;
                $placeholders[] = $key;
                $params[$key] = $sku;
            }
            $inClause = implode(',', $placeholders);
            $stmt = $this->connection->prepare(
                "SELECT sku FROM kj_product_variants
                 WHERE sku IN ({$inClause}) AND product_id <> :pid"
            );
            $stmt->execute($params);
            $taken = array_flip($stmt->fetchAll(PDO::FETCH_COLUMN));
            foreach ($variants as $v) {
                if (isset($taken[$v['sku']])) {
                    $errors[] = "SKU '{$v['sku']}' is already in use.";
                }
            }
        }

        return [$variants, $errors];
    }

    // ---------- writes ----------

    public function createProduct(array $clean, array $variants, ?int $adminId = null): int
    {
        $slug = $this->uniqueSlug(self::slugify($clean['name']));

        $this->connection->beginTransaction();
        try {
            $stmt = $this->connection->prepare("
                INSERT INTO kj_products (category_id, name, slug, description, is_active)
                VALUES (:cid, :name, :slug, :desc, :active)
            ");
            $stmt->execute([
                ':cid' => $clean['category_id'],
                ':name' => $clean['name'],
                ':slug' => $slug,
                ':desc' => $clean['description'],
                ':active' => $clean['is_active'],
            ]);
            $productId = (int) $this->connection->lastInsertId();
            $this->insertVariants($productId, $variants, $adminId);
            $this->connection->commit();
            return $productId;
        } catch (Throwable $e) {
            $this->connection->rollBack();
            throw $e;
        }
    }

    public function updateProduct(int $id, array $clean, array $variants, ?int $adminId = null): void
    {
        $product = $this->getProduct($id);
        if ($product === null) {
            throw new RuntimeException('Product not found.');
        }

        // Slugs are permanent URL identifiers: they are assigned once
        // at creation and never change on rename, so existing customer
        // links (index.php?product=<slug>) keep working.
        $slug = $product['slug'];

        $this->connection->beginTransaction();
        try {
            $stmt = $this->connection->prepare("
                UPDATE kj_products
                SET category_id = :cid, name = :name, slug = :slug,
                    description = :desc, is_active = :active
                WHERE id = :id
            ");
            $stmt->execute([
                ':cid' => $clean['category_id'],
                ':name' => $clean['name'],
                ':slug' => $slug,
                ':desc' => $clean['description'],
                ':active' => $clean['is_active'],
                ':id' => $id,
            ]);
            $this->syncVariants($id, $variants, $adminId);
            $this->connection->commit();
        } catch (Throwable $e) {
            $this->connection->rollBack();
            throw $e;
        }
    }

    public function setActive(int $id, bool $active): bool
    {
        $stmt = $this->connection->prepare(
            "UPDATE kj_products SET is_active = :a WHERE id = :id"
        );
        return $stmt->execute([':a' => $active ? 1 : 0, ':id' => $id])
            && $stmt->rowCount() >= 0;
    }

    private function insertVariants(int $productId, array $variants, ?int $adminId = null): void
    {
        $stmt = $this->connection->prepare("
            INSERT INTO kj_product_variants
                (product_id, sku, version, size, price, stock_quantity,
                 is_active, low_stock_threshold)
            VALUES (:pid, :sku, :ver, :size, :price, :stock, :active, :low)
        ");
        foreach ($variants as $v) {
            $stmt->execute([
                ':pid' => $productId,
                ':sku' => $v['sku'],
                ':ver' => $v['version'],
                ':size' => $v['size'],
                ':price' => $v['price'],
                ':stock' => $v['stock_quantity'],
                ':active' => $v['is_active'],
                ':low' => $v['low_stock_threshold'],
            ]);
            $variantId = (int) $this->connection->lastInsertId();
            $this->recordStockMovement(
                $variantId, 0, (int) $v['stock_quantity'],
                'Initial stock', $adminId
            );
        }
    }

    // Write a kj_stock_movements row for a stock change made through
    // product management. No-op when the quantity did not change.
    // Uses the same columns/conventions as AdminInventory::setStock().
    private function recordStockMovement(
        int $variantId,
        int $previous,
        int $new,
        string $reason,
        ?int $adminId
    ): void {
        if ($previous === $new) {
            return;
        }
        $this->connection->prepare("
            INSERT INTO kj_stock_movements
                (variant_id, movement_type, quantity_change,
                 previous_quantity, new_quantity, reason, admin_user_id)
            VALUES (:vid, 'admin_adjust', :change, :prev, :new, :reason, :aid)
        ")->execute([
            ':vid' => $variantId,
            ':change' => $new - $previous,
            ':prev' => $previous,
            ':new' => $new,
            ':reason' => mb_substr($reason, 0, 255),
            ':aid' => $adminId,
        ]);
    }

    // Upsert submitted variants; deactivate (never delete) variants not
    // present in the submission so order history stays intact.
    private function syncVariants(int $productId, array $variants, ?int $adminId = null): void
    {
        $submitted = [];
        foreach ($variants as $v) {
            $submitted[$v['version'] . '-' . $v['size']] = $v;
        }

        // Deactivate variants that were removed from the matrix.
        $existing = $this->getVariants($productId);
        $deactivate = $this->connection->prepare("
            UPDATE kj_product_variants SET is_active = 0
            WHERE id = :id AND product_id = :pid
        ");
        foreach ($existing as $row) {
            $key = $row['version'] . '-' . $row['size'];
            if (!isset($submitted[$key])) {
                $deactivate->execute([':id' => $row['id'], ':pid' => $productId]);
            }
        }

        // FOR UPDATE locks the row so the previous quantity used for
        // the movement record cannot change between read and write.
        $find = $this->connection->prepare("
            SELECT id, stock_quantity FROM kj_product_variants
            WHERE product_id = :pid AND version = :ver AND size = :size
            FOR UPDATE
        ");
        $update = $this->connection->prepare("
            UPDATE kj_product_variants
            SET sku = :sku, price = :price, stock_quantity = :stock,
                is_active = :active, low_stock_threshold = :low
            WHERE id = :id
        ");
        $insert = $this->connection->prepare("
            INSERT INTO kj_product_variants
                (product_id, sku, version, size, price, stock_quantity,
                 is_active, low_stock_threshold)
            VALUES (:pid, :sku, :ver, :size, :price, :stock, :active, :low)
        ");

        foreach ($variants as $v) {
            $find->execute([
                ':pid' => $productId, ':ver' => $v['version'], ':size' => $v['size'],
            ]);
            $existingRow = $find->fetch(PDO::FETCH_ASSOC);
            if ($existingRow !== false) {
                $variantId = (int) $existingRow['id'];
                $previousStock = (int) $existingRow['stock_quantity'];
                $update->execute([
                    ':sku' => $v['sku'], ':price' => $v['price'],
                    ':stock' => $v['stock_quantity'], ':active' => $v['is_active'],
                    ':low' => $v['low_stock_threshold'], ':id' => $variantId,
                ]);
                $this->recordStockMovement(
                    $variantId, $previousStock, (int) $v['stock_quantity'],
                    'Product form stock update', $adminId
                );
            } else {
                $insert->execute([
                    ':pid' => $productId, ':sku' => $v['sku'], ':ver' => $v['version'],
                    ':size' => $v['size'], ':price' => $v['price'],
                    ':stock' => $v['stock_quantity'], ':active' => $v['is_active'],
                    ':low' => $v['low_stock_threshold'],
                ]);
                $newVariantId = (int) $this->connection->lastInsertId();
                $this->recordStockMovement(
                    $newVariantId, 0, (int) $v['stock_quantity'],
                    'Initial stock', $adminId
                );
            }
        }
    }

    // ---------- images ----------

    // Validate and store an uploaded product image.
    // Returns ['ok'=>bool, 'path'=>?string, 'error'=>?string].
    public static function handleImageUpload(array $file): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return ['ok' => false, 'path' => null, 'error' => 'no_file'];
        }
        if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
            return ['ok' => false, 'path' => null, 'error' => 'upload_failed'];
        }
        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0 || $size > self::MAX_IMAGE_BYTES) {
            return ['ok' => false, 'path' => null, 'error' => 'too_large'];
        }

        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            return ['ok' => false, 'path' => null, 'error' => 'invalid_upload'];
        }

        // Verify real content — extension/MIME alone is not trusted.
        $info = @getimagesize($tmp);
        if ($info === false) {
            return ['ok' => false, 'path' => null, 'error' => 'not_image'];
        }
        $mimeMap = [
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_WEBP => 'webp',
        ];
        $ext = $mimeMap[$info[2] ?? 0] ?? null;
        if ($ext === null) {
            return ['ok' => false, 'path' => null, 'error' => 'unsupported_type'];
        }
        // Dimension sanity limit (4096px per side).
        if (($info[0] ?? 0) > 4096 || ($info[1] ?? 0) > 4096) {
            return ['ok' => false, 'path' => null, 'error' => 'dimensions_too_large'];
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($tmp);
        $allowedMimes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        if (!isset($allowedMimes[$mime]) || $allowedMimes[$mime] !== $ext) {
            return ['ok' => false, 'path' => null, 'error' => 'mime_mismatch'];
        }

        if (!is_dir(self::IMAGE_DIR)) {
            mkdir(self::IMAGE_DIR, 0755, true);
        }

        $filename = bin2hex(random_bytes(10)) . '.' . $ext;
        $dest = self::IMAGE_DIR . $filename;
        if (!move_uploaded_file($tmp, $dest)) {
            return ['ok' => false, 'path' => null, 'error' => 'move_failed'];
        }
        @chmod($dest, 0644);

        return [
            'ok' => true,
            'path' => self::IMAGE_URL_PREFIX . $filename,
            'error' => null,
        ];
    }

    public function addImage(int $productId, string $imagePath, ?string $altText, bool $isPrimary, int $sortOrder): int
    {
        $this->connection->beginTransaction();
        try {
            if ($isPrimary) {
                $this->connection->prepare(
                    "UPDATE kj_product_images SET is_primary = 0 WHERE product_id = :pid"
                )->execute([':pid' => $productId]);
            }
            $stmt = $this->connection->prepare("
                INSERT INTO kj_product_images
                    (product_id, image_path, alt_text, is_primary, sort_order)
                VALUES (:pid, :path, :alt, :primary, :sort)
            ");
            $stmt->execute([
                ':pid' => $productId,
                ':path' => $imagePath,
                ':alt' => $altText,
                ':primary' => $isPrimary ? 1 : 0,
                ':sort' => $sortOrder,
            ]);
            $id = (int) $this->connection->lastInsertId();
            $this->connection->commit();
            return $id;
        } catch (Throwable $e) {
            $this->connection->rollBack();
            throw $e;
        }
    }

    public function setPrimaryImage(int $imageId, int $productId): void
    {
        $this->connection->beginTransaction();
        try {
            $this->connection->prepare(
                "UPDATE kj_product_images SET is_primary = 0 WHERE product_id = :pid"
            )->execute([':pid' => $productId]);
            $this->connection->prepare(
                "UPDATE kj_product_images SET is_primary = 1
                 WHERE id = :id AND product_id = :pid"
            )->execute([':id' => $imageId, ':pid' => $productId]);
            $this->connection->commit();
        } catch (Throwable $e) {
            $this->connection->rollBack();
            throw $e;
        }
    }

    public function deleteImage(int $imageId, int $productId): ?string
    {
        $stmt = $this->connection->prepare(
            "SELECT image_path, is_primary FROM kj_product_images
             WHERE id = :id AND product_id = :pid"
        );
        $stmt->execute([':id' => $imageId, ':pid' => $productId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        $this->connection->beginTransaction();
        try {
            $this->connection->prepare(
                "DELETE FROM kj_product_images WHERE id = :id"
            )->execute([':id' => $imageId]);
            if ((int) $row['is_primary'] === 1) {
                // Promote the next image so the product keeps a primary.
                $this->connection->prepare("
                    UPDATE kj_product_images SET is_primary = 1
                    WHERE product_id = :pid
                    ORDER BY sort_order ASC, id ASC
                    LIMIT 1
                ")->execute([':pid' => $productId]);
            }
            $this->connection->commit();
        } catch (Throwable $e) {
            $this->connection->rollBack();
            throw $e;
        }

        // Remove the file only if it lives under our managed directory.
        $path = (string) $row['image_path'];
        $full = realpath(self::IMAGE_DIR . basename($path));
        if ($full !== false && strpos($full, realpath(self::IMAGE_DIR)) === 0) {
            @unlink($full);
        }
        return $path;
    }
}
