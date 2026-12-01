
<?php

class Product
{
    private const CATALOG_PER_PAGE = 12;

    // Strict sorting whitelist — keys are the only accepted ?sort=
    // values; the SQL fragments are fixed strings, never user input.
    private const CATALOG_SORTS = [
        'newest' => 'p.created_at DESC, p.id DESC',
        'price_asc' => 'starting_price ASC, p.id ASC',
        'price_desc' => 'starting_price DESC, p.id DESC',
        'name' => 'p.name ASC, p.id ASC',
    ];

    private PDO $connection;

    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
    }

    public static function catalogPerPage(): int
    {
        return self::CATALOG_PER_PAGE;
    }

    // Sanitize raw GET input into safe catalog filter values.
    // Category slugs must look like slugs; existence/active status
    // is enforced by the SQL join, not trusted from the URL.
    public static function sanitizeCatalogFilters(array $get): array
    {
        $filters = [
            'category' => '',
            'q' => '',
            'sort' => 'newest',
            'page' => 1,
        ];

        $category = trim((string) ($get['category'] ?? ''));
        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $category) === 1) {
            $filters['category'] = $category;
        }

        $q = trim((string) ($get['q'] ?? ''));
        if (mb_strlen($q) <= 100) {
            $filters['q'] = $q;
        }

        $sort = trim((string) ($get['sort'] ?? ''));
        if (isset(self::CATALOG_SORTS[$sort])) {
            $filters['sort'] = $sort;
        }

        $page = filter_var($get['page'] ?? 1, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        $filters['page'] = $page === false ? 1 : $page;

        return $filters;
    }

    // Shared WHERE clause + bound params for count and listing.
    // Only active products in active categories (or no category)
    // are ever returned.
    private function buildCatalogWhere(array $filters): array
    {
        $conditions = [
            'p.is_active = 1',
            '(c.id IS NULL OR c.is_active = 1)',
        ];
        $params = [];

        if ($filters['category'] !== '') {
            $conditions[] = 'c.slug = :category';
            $params['category'] = $filters['category'];
        }

        if ($filters['q'] !== '') {
            // Escape LIKE wildcards so user input matches literally.
            $params['q'] = '%'
                . addcslashes($filters['q'], '%_\\')
                . '%';
            $conditions[] = 'p.name LIKE :q';
        }

        return ['WHERE ' . implode(' AND ', $conditions), $params];
    }

    private const CATALOG_FROM = "
        FROM kj_products p
        LEFT JOIN kj_categories c
            ON p.category_id = c.id
    ";

    private const CATALOG_SELECT = "
        SELECT
            p.id,
            p.name,
            p.slug,
            p.description,
            c.name AS category_name,

            (
                SELECT MIN(v.price)
                FROM kj_product_variants v
                WHERE v.product_id = p.id
                AND v.is_active = 1
            ) AS starting_price,

            (
                SELECT COALESCE(SUM(v.stock_quantity), 0)
                FROM kj_product_variants v
                WHERE v.product_id = p.id
                AND v.is_active = 1
            ) AS total_stock,

            (
                SELECT pi.image_path
                FROM kj_product_images pi
                WHERE pi.product_id = p.id
                ORDER BY pi.is_primary DESC, pi.sort_order ASC
                LIMIT 1
            ) AS image_path
    ";

    public function countCatalog(array $filters): int
    {
        [$where, $params] = $this->buildCatalogWhere($filters);

        $statement = $this->connection->prepare(
            'SELECT COUNT(*) ' . self::CATALOG_FROM . ' ' . $where
        );
        $statement->execute($params);

        return (int) $statement->fetchColumn();
    }

    // Filtered, sorted, paginated catalog listing. $filters and
    // $page come from sanitizeCatalogFilters(); nothing user-supplied
    // is interpolated into SQL.
    public function getCatalog(array $filters, int $page): array
    {
        [$where, $params] = $this->buildCatalogWhere($filters);

        $perPage = self::CATALOG_PER_PAGE;
        $params['limit'] = $perPage;
        $params['offset'] = ($page - 1) * $perPage;

        $orderBy = self::CATALOG_SORTS[$filters['sort']] ?? self::CATALOG_SORTS['newest'];

        $statement = $this->connection->prepare(
            self::CATALOG_SELECT . ' ' . self::CATALOG_FROM . ' ' . $where
            . ' ORDER BY ' . $orderBy
            . ' LIMIT :limit OFFSET :offset'
        );

        foreach ($params as $key => $value) {
            $statement->bindValue(
                ":{$key}",
                $value,
                is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR
            );
        }

        $statement->execute();

        return $statement->fetchAll();
    }


    public function getActiveProducts(): array
    {
        $sql = "
            SELECT
                p.id,
                p.name,
                p.slug,
                p.description,
                c.name AS category_name,

                (
                    SELECT MIN(v.price)
                    FROM kj_product_variants v
                    WHERE v.product_id = p.id
                    AND v.is_active = 1
                ) AS starting_price,

                (
                    SELECT COALESCE(SUM(v.stock_quantity), 0)
                    FROM kj_product_variants v
                    WHERE v.product_id = p.id
                    AND v.is_active = 1
                ) AS total_stock,

                (
                    SELECT pi.image_path
                    FROM kj_product_images pi
                    WHERE pi.product_id = p.id
                    ORDER BY pi.is_primary DESC, pi.sort_order ASC
                    LIMIT 1
                ) AS image_path

            FROM kj_products p

            LEFT JOIN kj_categories c
                ON p.category_id = c.id

            WHERE p.is_active = 1

            ORDER BY p.created_at DESC
        ";

        $statement = $this->connection->prepare($sql);
        $statement->execute();

        return $statement->fetchAll();
    }
    public function getProductBySlug(string $slug): ?array
    {
        $sql = "
        SELECT
            p.id,
            p.name,
            p.slug,
            p.description,
            c.name AS category_name,
            (
                SELECT pi.image_path
                FROM kj_product_images pi
                WHERE pi.product_id = p.id
                ORDER BY pi.is_primary DESC, pi.sort_order ASC
                LIMIT 1
            ) AS image_path
        FROM kj_products p
        LEFT JOIN kj_categories c
            ON p.category_id = c.id
        WHERE p.slug = :slug
        AND p.is_active = 1
        LIMIT 1
    ";

        $statement = $this->connection->prepare($sql);
        $statement->execute(['slug' => $slug]);

        $product = $statement->fetch();

        return $product ?: null;
    }
    public function getProductVariants(int $productId): array
    {
        $sql = "
        SELECT
            id,
            sku,
            version,
            size,
            price,
            stock_quantity
        FROM kj_product_variants
        WHERE product_id = :product_id
        AND is_active = 1
        ORDER BY
            CASE version
                WHEN 'fan' THEN 1
                WHEN 'pro' THEN 2
                ELSE 3
            END,
            FIELD(size, 'S', 'M', 'L', 'XL', 'XXL', 'XXXL')
    ";

        $statement = $this->connection->prepare($sql);
        $statement->execute(['product_id' => $productId]);

        return $statement->fetchAll();
    }
}
