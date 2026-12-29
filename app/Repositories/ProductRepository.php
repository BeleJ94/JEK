<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\DataTableRequest;
use App\Core\Database;
use App\Security\SiteScope;

/**
 * Articles et leur stock. La quantité d'un article est la somme de ses niveaux par dépôt (stock_levels),
 * ou son niveau dans un seul dépôt quand la liste est filtrée sur ce dépôt. Seuls comptent les dépôts du site choisi
 * (ou des sites autorisés) : App\Security\SiteScope.
 * « quantity » est le stock en bon état (celui qui compte pour les alertes et la valeur du stock), dont « reserved_quantity »
 * est retenu pour des clients (« available » = non réservé) ; « bad_quantity » est le stock en mauvais état, valorisé à part.
 */
final class ProductRepository extends Repository
{
    public function __construct(Database $db, private readonly SiteScope $scope)
    {
        parent::__construct($db);
    }

    public const SORTABLE = [
        'sku' => 'p.sku',
        'name' => 'p.name',
        'category_name' => 'c.name',
        'quantity' => 'quantity',
        'reserved_quantity' => 'reserved_quantity',
        'available' => 'available',
        'bad_quantity' => 'bad_quantity',
        'good_value' => 'good_value',
        'bad_value' => 'bad_value',
        'sale_value' => 'sale_value',
        'bad_sale_value' => 'bad_sale_value',
        'alert_threshold' => 'p.alert_threshold',
        'cost' => 'p.cost',
        'price' => 'p.price',
        'value' => 'value',
        'is_active' => 'p.is_active',
    ];

    /** État du stock d'un article par rapport à son seuil d'alerte (alias s = quantités, p = articles). */
    private const LEVELS = [
        'out' => 'COALESCE(s.quantity, 0) <= 0',
        'low' => 'COALESCE(s.quantity, 0) > 0 AND COALESCE(s.quantity, 0) <= p.alert_threshold',
        'ok' => 'COALESCE(s.quantity, 0) > p.alert_threshold AND COALESCE(s.quantity, 0) > 0',
    ];

    /**
     * Sous-requête des quantités par article : dépôts retenus par $scope (condition sur warehouse_id, cf. SiteScope::sql),
     * restreints à un seul dépôt avec $warehouseId.
     */
    public static function quantities(?int $warehouseId, string $scope = '1=1'): string
    {
        return '(SELECT product_id, SUM(quantity) AS quantity, SUM(bad_quantity) AS bad_quantity, SUM(reserved_quantity) AS reserved_quantity FROM stock_levels'
            . ' WHERE ' . $scope . ($warehouseId !== null ? ' AND warehouse_id = ' . $warehouseId : '') . ' GROUP BY product_id) s';
    }

    /** Quantités par article sur les dépôts affichés (site choisi). */
    private function scoped(?int $warehouseId = null): string
    {
        return self::quantities($warehouseId, $this->scope->sql('warehouse_id'));
    }

    /** Filtres : category_id, warehouse_id, level (out | low | ok), state (active | inactive), condition (bad : articles ayant du mauvais état). */
    public function datatable(DataTableRequest $dt, array $filters): array
    {
        $where = [];
        $params = [];
        if (!empty($filters['category_id'])) {
            $where[] = 'p.category_id = :category';
            $params['category'] = (int) $filters['category_id'];
        }
        if (isset(self::LEVELS[$filters['level'] ?? ''])) {
            $where[] = '(' . self::LEVELS[$filters['level']] . ') AND p.is_active = 1';
        }
        if (in_array($filters['state'] ?? null, ['active', 'inactive'], true)) {
            $where[] = 'p.is_active = ' . ($filters['state'] === 'active' ? 1 : 0);
        }
        if (($filters['condition'] ?? null) === 'bad') {
            $where[] = 'COALESCE(s.bad_quantity, 0) > 0';
        }
        $warehouse = !empty($filters['warehouse_id']) ? (int) $filters['warehouse_id'] : null;

        return $this->paginate(
            $dt,
            'p.id, p.sku, p.name, p.unit, p.barcode, p.cost, p.price, p.price_currency, p.price_amount, p.alert_threshold, p.is_active, c.name AS category_name,
             COALESCE(s.quantity, 0) AS quantity, (COALESCE(s.quantity, 0) + COALESCE(s.bad_quantity, 0)) * p.cost AS value, COALESCE(s.quantity, 0) * p.cost AS good_value,
             COALESCE(s.quantity, 0) + COALESCE(s.bad_quantity, 0) AS total_quantity, COALESCE(s.quantity, 0) * COALESCE(p.price, 0) AS sale_value,
             COALESCE(s.reserved_quantity, 0) AS reserved_quantity, COALESCE(s.quantity, 0) - COALESCE(s.reserved_quantity, 0) AS available,
             COALESCE(s.bad_quantity, 0) AS bad_quantity, COALESCE(s.bad_quantity, 0) * p.cost AS bad_value,
             COALESCE(s.bad_quantity, 0) * COALESCE(p.price, 0) AS bad_sale_value',
            'products p LEFT JOIN categories c ON c.id = p.category_id LEFT JOIN ' . $this->scoped($warehouse) . ' ON s.product_id = p.id',
            [],
            [],
            $where,
            $params,
            ['p.sku', 'p.name', 'p.barcode', 'c.name'],
        );
    }

    public function find(int $id): ?array
    {
        return $this->db->fetchOne(
            'SELECT p.id, p.sku, p.name, p.category_id, p.unit, p.barcode, p.cost, p.price, p.price_currency, p.price_amount, p.tax_enabled, p.tax_rate, p.alert_threshold, p.notes, p.is_active, p.created_at,
                    c.name AS category_name, COALESCE(s.quantity, 0) AS quantity, COALESCE(s.bad_quantity, 0) AS bad_quantity,
                    COALESCE(s.reserved_quantity, 0) AS reserved_quantity
               FROM products p LEFT JOIN categories c ON c.id = p.category_id LEFT JOIN ' . $this->scoped() . ' ON s.product_id = p.id
              WHERE p.id = :id',
            ['id' => $id]
        );
    }

    /** Ligne de l'article verrouillée jusqu'à la fin de la transaction (coût moyen recalculé sans concurrence). */
    public function lock(int $id): ?array
    {
        return $this->db->fetchOne('SELECT id, sku, name, unit, cost, price, price_currency, price_amount, tax_enabled, tax_rate, is_active FROM products WHERE id = :id FOR UPDATE', ['id' => $id]);
    }

    /** Niveaux de l'article dans chaque dépôt actif des sites affichés (0 là où il n'a jamais été stocké), avec leur site. */
    public function levels(int $id): array
    {
        return $this->db->fetchAll(
            'SELECT w.id AS warehouse_id, w.code, w.name AS warehouse_name, w.is_active, w.site_id, st.name AS site_name,
                    COALESCE(sl.quantity, 0) AS quantity, COALESCE(sl.bad_quantity, 0) AS bad_quantity,
                    COALESCE(sl.reserved_quantity, 0) AS reserved_quantity
               FROM warehouses w JOIN sites st ON st.id = w.site_id
               LEFT JOIN stock_levels sl ON sl.warehouse_id = w.id AND sl.product_id = :id
              WHERE ' . $this->scope->sql('w.id') . ' AND (w.is_active = 1 OR COALESCE(sl.quantity, 0) <> 0 OR COALESCE(sl.bad_quantity, 0) <> 0)
              ORDER BY st.name, w.name',
            ['id' => $id]
        );
    }

    /**
     * Articles actifs proposés à la saisie d'un mouvement, avec leur stock par dépôt (dépôts des sites autorisés).
     *
     * @return list<array{id: int, sku: string, name: string, unit: string, cost: float, levels: array<int, array{good: float, bad: float, reserved: float}>}>
     */
    public function options(): array
    {
        $levels = [];
        foreach ($this->db->fetchAll('SELECT product_id, warehouse_id, quantity, bad_quantity, reserved_quantity FROM stock_levels WHERE (quantity <> 0 OR bad_quantity <> 0) AND ' . $this->scope->allowedSql('warehouse_id')) as $row) {
            $levels[(int) $row['product_id']][(int) $row['warehouse_id']] = ['good' => (float) $row['quantity'], 'bad' => (float) $row['bad_quantity'], 'reserved' => (float) $row['reserved_quantity']];
        }

        return array_map(static fn (array $p): array => [
            'id' => (int) $p['id'], 'sku' => (string) $p['sku'], 'name' => (string) $p['name'], 'unit' => (string) $p['unit'],
            'cost' => (float) $p['cost'], 'price' => $p['price'] !== null ? (float) $p['price'] : null,
            'price_currency' => (string) $p['price_currency'], 'price_amount' => $p['price_amount'] !== null ? (float) $p['price_amount'] : null, 'levels' => $levels[(int) $p['id']] ?? [],
            'tax' => (int) $p['tax_enabled'] === 1 ? (float) $p['tax_rate'] : 0.0,
            'barcode' => $p['barcode'], 'category' => $p['category'],
        ], $this->db->fetchAll('SELECT p.id, p.sku, p.name, p.unit, p.cost, p.price, p.price_currency, p.price_amount, p.tax_enabled, p.tax_rate, p.barcode, c.name AS category
                                 FROM products p LEFT JOIN categories c ON c.id = p.category_id WHERE p.is_active = 1 ORDER BY p.name'));
    }

    /** Recherche rapide (Ctrl + K) : référence, désignation ou code-barres. */
    public function search(string $term, int $limit = 8): array
    {
        [$sql, $params] = $this->searchClause(['p.sku', 'p.name', 'p.barcode'], $term);

        return $this->db->fetchAll(
            "SELECT p.id, p.sku, p.name, p.unit, p.alert_threshold, p.is_active, COALESCE(s.quantity, 0) AS quantity
               FROM products p LEFT JOIN " . $this->scoped() . " ON s.product_id = p.id
              WHERE $sql ORDER BY p.is_active DESC, p.name LIMIT " . max(1, min(20, $limit)),
            $params
        );
    }

    /**
     * bad = articles ayant du stock en mauvais état ; sale_value = bon état au prix de vente hors taxe ;
     * value = bon et mauvais état au coût d'achat (good_value + bad_value) ;
     * no_cost = articles en stock (bon ou mauvais état) sans coût d'achat, no_price = en bon état sans prix de vente : absents des valeurs.
     *
     * @return array{active: int, inactive: int, out: int, low: int, value: float, good_value: float, sale_value: float, no_cost: int, no_price: int, bad: int, bad_value: float}
     */
    public function counts(): array
    {
        $row = $this->db->fetchOne(
            'SELECT COALESCE(SUM(p.is_active = 1), 0) AS active, COALESCE(SUM(p.is_active = 0), 0) AS inactive,
                    COALESCE(SUM(p.is_active = 1 AND (' . self::LEVELS['out'] . ')), 0) AS `out`,
                    COALESCE(SUM(p.is_active = 1 AND (' . self::LEVELS['low'] . ')), 0) AS low,
                    COALESCE(SUM(COALESCE(s.quantity, 0) * p.cost), 0) AS good_value,
                    COALESCE(SUM(COALESCE(s.quantity, 0) * COALESCE(p.price, 0)), 0) AS sale_value,
                    COALESCE(SUM(COALESCE(s.quantity, 0) + COALESCE(s.bad_quantity, 0) > 0 AND p.cost <= 0), 0) AS no_cost,
                    COALESCE(SUM(COALESCE(s.quantity, 0) > 0 AND COALESCE(p.price, 0) <= 0), 0) AS no_price,
                    COALESCE(SUM(COALESCE(s.bad_quantity, 0) > 0), 0) AS bad, COALESCE(SUM(COALESCE(s.bad_quantity, 0) * p.cost), 0) AS bad_value
               FROM products p LEFT JOIN ' . $this->scoped() . ' ON s.product_id = p.id'
        ) ?? [];

        return [
            'active' => (int) ($row['active'] ?? 0), 'inactive' => (int) ($row['inactive'] ?? 0),
            'out' => (int) ($row['out'] ?? 0), 'low' => (int) ($row['low'] ?? 0), 'value' => (float) ($row['good_value'] ?? 0) + (float) ($row['bad_value'] ?? 0),
            'good_value' => (float) ($row['good_value'] ?? 0),
            'sale_value' => (float) ($row['sale_value'] ?? 0), 'no_cost' => (int) ($row['no_cost'] ?? 0), 'no_price' => (int) ($row['no_price'] ?? 0),
            'bad' => (int) ($row['bad'] ?? 0), 'bad_value' => (float) ($row['bad_value'] ?? 0),
        ];
    }

    /** Articles à réapprovisionner en priorité : en rupture d'abord, puis les plus bas par rapport à leur seuil. */
    public function toRestock(int $limit = 8): array
    {
        return $this->db->fetchAll(
            'SELECT p.id, p.sku, p.name, p.unit, p.alert_threshold, COALESCE(s.quantity, 0) AS quantity
               FROM products p LEFT JOIN ' . $this->scoped() . ' ON s.product_id = p.id
              WHERE p.is_active = 1 AND COALESCE(s.quantity, 0) <= p.alert_threshold
              ORDER BY (COALESCE(s.quantity, 0) <= 0) DESC, COALESCE(s.quantity, 0) / NULLIF(p.alert_threshold, 0), p.name
              LIMIT ' . max(1, min(50, $limit))
        );
    }

    public function exists(string $column, string $value, ?int $exceptId = null): bool
    {
        $column = $column === 'barcode' ? 'barcode' : 'sku';

        return (bool) $this->db->fetchValue("SELECT 1 FROM products WHERE $column = :v AND id <> :id", ['v' => $value, 'id' => $exceptId ?? 0]);
    }

    /** Prochaine référence automatique : ART-0001, ART-0002… */
    public function nextSku(): string
    {
        $last = (int) $this->db->fetchValue("SELECT COALESCE(MAX(CAST(SUBSTRING(sku, 5) AS UNSIGNED)), 0) FROM products WHERE sku REGEXP '^ART-[0-9]+$'");

        return sprintf('ART-%04d', $last + 1);
    }

    public function hasMovements(int $id): bool
    {
        return (bool) $this->db->fetchValue('SELECT EXISTS (SELECT 1 FROM stock_movements WHERE product_id = :id) OR EXISTS (SELECT 1 FROM stock_request_lines WHERE product_id = :id2)', ['id' => $id, 'id2' => $id]);
    }

    public function create(array $data): int
    {
        return $this->db->insert(
            'INSERT INTO products (sku, name, category_id, unit, barcode, cost, price, price_currency, price_amount, tax_enabled, tax_rate, alert_threshold, notes, is_active)
             VALUES (:sku, :name, :category_id, :unit, :barcode, :cost, :price, :price_currency, :price_amount, :tax_enabled, :tax_rate, :alert_threshold, :notes, :is_active)',
            self::params($data)
        );
    }

    public function update(int $id, array $data): void
    {
        $this->db->execute(
            'UPDATE products SET sku = :sku, name = :name, category_id = :category_id, unit = :unit, barcode = :barcode, cost = :cost,
                    price = :price, price_currency = :price_currency, price_amount = :price_amount, tax_enabled = :tax_enabled, tax_rate = :tax_rate, alert_threshold = :alert_threshold, notes = :notes, is_active = :is_active
              WHERE id = :id',
            self::params($data) + ['id' => $id]
        );
    }

    public function setCost(int $id, float $cost): void
    {
        $this->db->execute('UPDATE products SET cost = :cost WHERE id = :id', ['cost' => round($cost, 4), 'id' => $id]);
    }

    /** Équivalent en dollars des prix fixés dans une monnaie, à $perUsd unités pour 1 dollar. @return int nombre d'articles concernés */
    public function refreshPrices(string $currency, float $perUsd): int
    {
        $this->db->execute('UPDATE products SET price = ROUND(price_amount / :per, 6) WHERE price_currency = :c AND price_amount IS NOT NULL', ['per' => $perUsd, 'c' => $currency]);

        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM products WHERE price_currency = :c AND price_amount IS NOT NULL', ['c' => $currency]);
    }

    public function setActive(int $id, bool $active): void
    {
        $this->db->execute('UPDATE products SET is_active = :a WHERE id = :id', ['a' => $active ? 1 : 0, 'id' => $id]);
    }

    public function delete(int $id): void
    {
        $this->db->execute('DELETE FROM products WHERE id = :id', ['id' => $id]);
    }

    private static function params(array $data): array
    {
        return [
            'sku' => $data['sku'], 'name' => $data['name'], 'category_id' => $data['category_id'] ?? null, 'unit' => $data['unit'],
            'barcode' => $data['barcode'] ?? null, 'cost' => $data['cost'] ?? 0, 'price' => $data['price'] ?? null,
            'price_currency' => $data['price_currency'] ?? 'USD', 'price_amount' => $data['price_amount'] ?? null,
            'tax_enabled' => !empty($data['tax_enabled']) ? 1 : 0, 'tax_rate' => $data['tax_rate'] ?? 0,
            'alert_threshold' => $data['alert_threshold'] ?? 0, 'notes' => $data['notes'] ?? null, 'is_active' => !empty($data['is_active']) ? 1 : 0,
        ];
    }
}
