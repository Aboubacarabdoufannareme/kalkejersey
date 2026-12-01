
<?php

class Category
{
    private PDO $connection;

    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
    }

    public function getActiveCategories(): array
    {
        $sql = "SELECT id, name, slug, description
                FROM kj_categories
                WHERE is_active = 1
                ORDER BY name ASC";

        $statement = $this->connection->prepare($sql);
        $statement->execute();

        return $statement->fetchAll();
    }
}
