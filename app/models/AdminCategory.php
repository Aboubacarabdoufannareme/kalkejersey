<?php

// Admin category management. Categories are never hard-deleted while
// products reference them — deactivation hides the category and its
// products from the storefront without breaking relations.
class AdminCategory
{
    private PDO $connection;

    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
    }

    public function listCategories(): array
    {
        return $this->connection->query("
            SELECT c.*,
                   (SELECT COUNT(*) FROM kj_products p WHERE p.category_id = c.id) AS product_count,
                   (SELECT COUNT(*) FROM kj_products p
                       WHERE p.category_id = c.id AND p.is_active = 1) AS active_product_count
            FROM kj_categories c
            ORDER BY c.name
        ")->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getCategory(int $id): ?array
    {
        $stmt = $this->connection->prepare(
            "SELECT * FROM kj_categories WHERE id = :id"
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public static function slugify(string $name): string
    {
        $slug = mb_strtolower(trim($name));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
        return trim($slug, '-') ?: 'category';
    }

    private function uniqueSlug(string $base, int $excludeId = 0): string
    {
        $slug = $base;
        $i = 2;
        while (true) {
            $stmt = $this->connection->prepare(
                "SELECT COUNT(*) FROM kj_categories WHERE slug = :s AND id <> :id"
            );
            $stmt->execute([':s' => $slug, ':id' => $excludeId]);
            if ((int) $stmt->fetchColumn() === 0) {
                return $slug;
            }
            $slug = $base . '-' . $i;
            $i++;
        }
    }

    // Returns [clean, errors].
    public static function validate(array $in): array
    {
        $errors = [];
        $clean = [];

        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            $errors[] = 'Category name is required (max 100 characters).';
        } else {
            $clean['name'] = $name;
        }

        $description = trim((string) ($in['description'] ?? ''));
        $clean['description'] = $description === '' ? null : mb_substr($description, 0, 10000);

        $clean['is_active'] = !empty($in['is_active']) ? 1 : 0;

        return [$clean, $errors];
    }

    public function create(array $clean): int
    {
        $slug = $this->uniqueSlug(self::slugify($clean['name']));
        $stmt = $this->connection->prepare("
            INSERT INTO kj_categories (name, slug, description, is_active)
            VALUES (:name, :slug, :desc, :active)
        ");
        $stmt->execute([
            ':name' => $clean['name'],
            ':slug' => $slug,
            ':desc' => $clean['description'],
            ':active' => $clean['is_active'],
        ]);
        return (int) $this->connection->lastInsertId();
    }

    public function update(int $id, array $clean): void
    {
        $existing = $this->getCategory($id);
        if ($existing === null) {
            throw new RuntimeException('Category not found.');
        }
        // Slugs are permanent URL identifiers (shop.php?category=<slug>):
        // assigned once at creation, never changed on rename.
        $slug = $existing['slug'];
        $stmt = $this->connection->prepare("
            UPDATE kj_categories
            SET name = :name, slug = :slug, description = :desc, is_active = :active
            WHERE id = :id
        ");
        $stmt->execute([
            ':name' => $clean['name'],
            ':slug' => $slug,
            ':desc' => $clean['description'],
            ':active' => $clean['is_active'],
            ':id' => $id,
        ]);
    }

    public function setActive(int $id, bool $active): void
    {
        $this->connection->prepare(
            "UPDATE kj_categories SET is_active = :a WHERE id = :id"
        )->execute([':a' => $active ? 1 : 0, ':id' => $id]);
    }
}
