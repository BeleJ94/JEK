<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Security\SiteScope;

/** Référentiel : catégories d'articles, sites et dépôts. */
final class ReferenceRepository extends Repository
{
    public function __construct(Database $db, private readonly SiteScope $scope)
    {
        parent::__construct($db);
    }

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

    // ------------------------------------------------------------------ Sites

    /** Sites avec leur nombre de dépôts, d'utilisateurs affectés et la valeur du stock (bon et mauvais état) de leurs dépôts. */
    public function sites(bool $activeOnly = false): array
    {
        return $this->db->fetchAll(
            'SELECT s.id, s.code, s.name, s.city, s.address, s.is_active,
                    (SELECT COUNT(*) FROM warehouses w WHERE w.site_id = s.id) AS warehouses,
                    (SELECT COALESCE(SUM((sl.quantity + sl.bad_quantity) * p.cost), 0) FROM warehouses w JOIN stock_levels sl ON sl.warehouse_id = w.id
                       JOIN products p ON p.id = sl.product_id WHERE w.site_id = s.id) AS value,
                    (SELECT COUNT(*) FROM user_sites us WHERE us.site_id = s.id) AS users
               FROM sites s' . ($activeOnly ? ' WHERE s.is_active = 1' : '') . ' ORDER BY s.name'
        );
    }

    public function site(int $id): ?array
    {
        return $this->db->fetchOne('SELECT id, code, name, city, address, is_active FROM sites WHERE id = :id', ['id' => $id]);
    }

    public function siteExists(string $column, string $value, ?int $exceptId = null): bool
    {
        $column = $column === 'code' ? 'code' : 'name';

        return (bool) $this->db->fetchValue("SELECT 1 FROM sites WHERE $column = :v AND id <> :id", ['v' => $value, 'id' => $exceptId ?? 0]);
    }

    /** Un site dont un dépôt est encore actif ne peut pas être désactivé. */
    public function siteHasActiveWarehouse(int $id): bool
    {
        return (bool) $this->db->fetchValue('SELECT 1 FROM warehouses WHERE site_id = :id AND is_active = 1 LIMIT 1', ['id' => $id]);
    }

    public function createSite(array $data): int
    {
        return $this->db->insert('INSERT INTO sites (code, name, city, address, is_active) VALUES (:code, :name, :city, :address, :is_active)', $data);
    }

    public function updateSite(int $id, array $data): void
    {
        $this->db->execute('UPDATE sites SET code = :code, name = :name, city = :city, address = :address, is_active = :is_active WHERE id = :id', $data + ['id' => $id]);
    }

    // ------------------------------------------------------------------ Dépôts

    /** Tous les dépôts (Paramètres, Audit), avec leur site, le nombre d'articles en stock et la valeur du stock. */
    public function warehouses(bool $activeOnly = false): array
    {
        return $this->warehouseList($activeOnly, '1=1');
    }

    /** Dépôts affichés : ceux du site choisi, ou de tous les sites autorisés (filtres, formulaires de saisie, accueil). */
    public function scopedWarehouses(bool $activeOnly = false): array
    {
        return $this->warehouseList($activeOnly, $this->scope->sql('w.id'));
    }

    private function warehouseList(bool $activeOnly, string $scope): array
    {
        return $this->db->fetchAll(
            'SELECT w.id, w.site_id, w.code, w.name, w.city, w.is_active, st.name AS site_name, st.code AS site_code,
                    COALESCE(SUM(sl.quantity > 0), 0) AS products, COALESCE(SUM((sl.quantity + sl.bad_quantity) * p.cost), 0) AS value
               FROM warehouses w
               JOIN sites st ON st.id = w.site_id
               LEFT JOIN stock_levels sl ON sl.warehouse_id = w.id
               LEFT JOIN products p ON p.id = sl.product_id
              WHERE ' . $scope . ($activeOnly ? ' AND w.is_active = 1' : '') . ' GROUP BY w.id ORDER BY st.name, w.name'
        );
    }

    public function warehouse(int $id): ?array
    {
        return $this->db->fetchOne(
            'SELECT w.id, w.site_id, w.code, w.name, w.city, w.is_active, st.name AS site_name
               FROM warehouses w JOIN sites st ON st.id = w.site_id WHERE w.id = :id',
            ['id' => $id]
        );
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
        return $this->db->insert('INSERT INTO warehouses (site_id, code, name, city, is_active) VALUES (:site_id, :code, :name, :city, :is_active)', $data);
    }

    public function updateWarehouse(int $id, array $data): void
    {
        $this->db->execute('UPDATE warehouses SET site_id = :site_id, code = :code, name = :name, city = :city, is_active = :is_active WHERE id = :id', $data + ['id' => $id]);
    }
}
