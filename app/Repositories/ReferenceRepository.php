<?php

declare(strict_types=1);

namespace App\Repositories;

/** Référentiel : catégories d'articles et dépôts. */
final class ReferenceRepository extends Repository
{
    // ------------------------------------------------------------------ Catégories

    /** Catégories avec leur nombre d'articles. */
    public function categories(bool $activeOnly = false): array
    {
        return $this->db->fetchAll(
            'SELECT c.id, c.name, c.is_active, (SELECT COUNT(*) FROM products p WHERE p.category_id = c.id) AS products
               FROM categories c' . ($activeOnly ? ' WHERE c.is_active = 1' : '') . ' ORDER BY c.name'
        );
    }

    public function category(int $id): ?array
    {
        return $this->db->fetchOne('SELECT id, name, is_active FROM categories WHERE id = :id', ['id' => $id]);
    }

    public function categoryNameExists(string $name, ?int $exceptId = null): bool
    {
        return (bool) $this->db->fetchValue('SELECT 1 FROM categories WHERE name = :n AND id <> :id', ['n' => $name, 'id' => $exceptId ?? 0]);
    }

    public function createCategory(array $data): int
    {
        return $this->db->insert('INSERT INTO categories (name, is_active) VALUES (:name, :is_active)', $data);
    }

    public function updateCategory(int $id, array $data): void
    {
        $this->db->execute('UPDATE categories SET name = :name, is_active = :is_active WHERE id = :id', $data + ['id' => $id]);
    }

    // ------------------------------------------------------------------ Dépôts

    /** Dépôts avec le nombre d'articles en stock et, pour qui peut la voir, la valeur du stock. */
    public function warehouses(bool $activeOnly = false): array
    {
        return $this->db->fetchAll(
            'SELECT w.id, w.code, w.name, w.city, w.is_active,
                    COALESCE(SUM(sl.quantity > 0), 0) AS products, COALESCE(SUM(sl.quantity * p.cost), 0) AS value
               FROM warehouses w
               LEFT JOIN stock_levels sl ON sl.warehouse_id = w.id
               LEFT JOIN products p ON p.id = sl.product_id'
            . ($activeOnly ? ' WHERE w.is_active = 1' : '') . ' GROUP BY w.id ORDER BY w.name'
        );
    }

    public function warehouse(int $id): ?array
    {
        return $this->db->fetchOne('SELECT id, code, name, city, is_active FROM warehouses WHERE id = :id', ['id' => $id]);
    }

    public function warehouseExists(string $column, string $value, ?int $exceptId = null): bool
    {
        $column = $column === 'code' ? 'code' : 'name';

        return (bool) $this->db->fetchValue("SELECT 1 FROM warehouses WHERE $column = :v AND id <> :id", ['v' => $value, 'id' => $exceptId ?? 0]);
    }

    /** Un dépôt qui contient du stock ne peut pas être désactivé. */
    public function warehouseHasStock(int $id): bool
    {
        return (bool) $this->db->fetchValue('SELECT 1 FROM stock_levels WHERE warehouse_id = :id AND (quantity <> 0 OR bad_quantity <> 0) LIMIT 1', ['id' => $id]);
    }

    public function createWarehouse(array $data): int
    {
        return $this->db->insert('INSERT INTO warehouses (code, name, city, is_active) VALUES (:code, :name, :city, :is_active)', $data);
    }

    public function updateWarehouse(int $id, array $data): void
    {
        $this->db->execute('UPDATE warehouses SET code = :code, name = :name, city = :city, is_active = :is_active WHERE id = :id', $data + ['id' => $id]);
    }
}
