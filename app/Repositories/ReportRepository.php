<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\DataTableRequest;
use App\Core\Database;
use App\Security\SiteScope;

/**
 * Rapports. Les rapports « bon état » et « mauvais état » lisent la liste des articles (ProductRepository) ; ceux-ci
 * agrègent les mouvements et les réservations. Chaque requête agrégée est une table dérivée « r », paginée comme une liste.
 * Les dates et identifiants insérés dans le SQL sont validés ici (date AAAA-MM-JJ, entier). Tous se limitent aux dépôts
 * affichés (site choisi, ou sites autorisés : App\Security\SiteScope).
 */
final class ReportRepository extends Repository
{
    public function __construct(Database $db, private readonly SiteScope $scope)
    {
        parent::__construct($db);
    }

    /** Approvisionnements, vue Détail : une ligne par arrivage. */
    public const SUPPLY_LINES_SORTABLE = [
        'moved_on' => 'r.moved_on',
        'voucher_reference' => 'r.voucher_reference',
        'supplier_name' => 'r.supplier_name',
        'product_name' => 'r.product_name',
        'warehouse_name' => 'r.warehouse_name',
        'quantity' => 'r.quantity',
        'state' => 'r.state',
        'amount' => 'r.amount',
    ];

    public const SUPPLY_SORTABLE = [
        'supplier_name' => 'r.supplier_name',
        'product_name' => 'r.product_name',
        'entries' => 'r.entries',
        'quantity' => 'r.quantity',
        'bad_quantity' => 'r.bad_quantity',
        'amount' => 'r.amount',
        'last_entry' => 'r.last_entry',
    ];

    public const MOVEMENTS_SORTABLE = [
        'sku' => 'r.sku',
        'name' => 'r.name',
        'category_name' => 'r.category_name',
        'opening' => 'r.opening',
        'qty_in' => 'r.qty_in',
        'qty_out' => 'r.qty_out',
        'transfers' => 'r.transfers',
        'adjusted' => 'r.adjusted',
        'downgraded' => 'r.downgraded',
        'closing' => 'r.closing',
    ];

    public const RESERVATIONS_SORTABLE = [
        'sku' => 'r.sku',
        'name' => 'r.name',
        'category_name' => 'r.category_name',
        'quantity' => 'r.quantity',
        'reserved_unpaid' => 'r.reserved_unpaid',
        'reserved_paid' => 'r.reserved_paid',
        'available' => 'r.available',
        'reserved_amount' => 'r.reserved_amount',
    ];

    // ------------------------------------------------------------------ État du stock (bon / mauvais état)

    /**
     * Totaux du stock par état, pour un dépôt et une catégorie éventuels.
     *
     * @return array{good_items: int, good_value: float, good_sale_value: float, bad_sale_value: float, out: int, low: int, reserved_items: int, free_items: int, bad_items: int, bad_value: float}
     */
    public function stockTotals(array $filters): array
    {
        [$where, $params] = self::category($filters, 'p');
        $row = $this->db->fetchOne(
            'SELECT COALESCE(SUM(COALESCE(s.quantity, 0) > 0), 0) AS good_items, COALESCE(SUM(COALESCE(s.quantity, 0) * p.cost), 0) AS good_value,
                    COALESCE(SUM(COALESCE(s.quantity, 0) * COALESCE(p.price, 0)), 0) AS good_sale_value, COALESCE(SUM(COALESCE(s.bad_quantity, 0) * COALESCE(p.price, 0)), 0) AS bad_sale_value,
                    COALESCE(SUM(p.is_active = 1 AND COALESCE(s.quantity, 0) <= 0), 0) AS `out`,
                    COALESCE(SUM(p.is_active = 1 AND COALESCE(s.quantity, 0) > 0 AND COALESCE(s.quantity, 0) <= p.alert_threshold), 0) AS low,
                    COALESCE(SUM(COALESCE(s.reserved_quantity, 0) > 0), 0) AS reserved_items,
                    COALESCE(SUM(COALESCE(s.quantity, 0) - COALESCE(s.reserved_quantity, 0) > 0), 0) AS free_items,
                    COALESCE(SUM(COALESCE(s.bad_quantity, 0) > 0), 0) AS bad_items, COALESCE(SUM(COALESCE(s.bad_quantity, 0) * p.cost), 0) AS bad_value
               FROM products p LEFT JOIN ' . ProductRepository::quantities(self::id($filters, 'warehouse_id'), $this->scope->sql('warehouse_id')) . ' ON s.product_id = p.id
              WHERE ' . implode(' AND ', $where ?: ['1=1']),
            $params
        ) ?? [];

        return [
            'good_items' => (int) ($row['good_items'] ?? 0), 'good_value' => (float) ($row['good_value'] ?? 0),
            'good_sale_value' => (float) ($row['good_sale_value'] ?? 0), 'bad_sale_value' => (float) ($row['bad_sale_value'] ?? 0),
            'out' => (int) ($row['out'] ?? 0), 'low' => (int) ($row['low'] ?? 0), 'reserved_items' => (int) ($row['reserved_items'] ?? 0),
            'free_items' => (int) ($row['free_items'] ?? 0),
            'bad_items' => (int) ($row['bad_items'] ?? 0), 'bad_value' => (float) ($row['bad_value'] ?? 0),
        ];
    }

    /** Mouvements ayant touché le mauvais état sur la période : nombre de déclassements et valeur déclassée. */
    public function downgradeTotals(array $filters): array
    {
        [$where, $params] = $this->movementConditions($filters);
        $row = $this->db->fetchOne(
            "SELECT COALESCE(SUM(m.type = 'downgrade'), 0) AS n, COALESCE(SUM(IF(m.type = 'downgrade', m.quantity * COALESCE(m.unit_cost, 0), 0)), 0) AS value
               FROM stock_movements m JOIN products p ON p.id = m.product_id WHERE " . implode(' AND ', $where ?: ['1=1']),
            $params
        ) ?? [];

        return ['count' => (int) ($row['n'] ?? 0), 'value' => (float) ($row['value'] ?? 0)];
    }

    // ------------------------------------------------------------------ Approvisionnements

    /** Entrées d'achat de la période, regroupées par fournisseur et par article. Filtres : from, to, supplier_id, warehouse_id, category_id. */
    public function supply(DataTableRequest $dt, array $filters): array
    {
        [$where, $params] = $this->supplyConditions($filters);
        $sub = "(SELECT CONCAT(COALESCE(m.supplier_id, 0), '-', m.product_id) AS id, m.supplier_id, COALESCE(s.name, '') AS supplier_name,
                        m.product_id, p.sku, p.name AS product_name, p.unit, COUNT(*) AS entries, SUM(m.quantity) AS quantity,
                        SUM(IF(m.state = 'bad', m.quantity, 0)) AS bad_quantity, SUM(m.quantity * COALESCE(m.unit_cost, 0)) AS amount, MAX(m.moved_on) AS last_entry
                   FROM stock_movements m JOIN products p ON p.id = m.product_id LEFT JOIN suppliers s ON s.id = m.supplier_id
                  WHERE " . implode(' AND ', $where) . ' GROUP BY m.supplier_id, m.product_id) r';

        return $this->paginate($dt, 'r.*', $sub, [], $params, [], [], ['r.supplier_name', 'r.sku', 'r.product_name']);
    }

    /** Détail des entrées d'achat de la période : une ligne par arrivage et par article. Mêmes filtres, plus product_id et no_supplier. */
    public function supplyLines(DataTableRequest $dt, array $filters): array
    {
        [$where, $params] = $this->supplyConditions($filters);
        $sub = "(SELECT m.id, m.moved_on, m.reference, m.voucher_id, COALESCE(v.reference, '') AS voucher_reference, m.document, COALESCE(s.name, '') AS supplier_name,
                        m.product_id, p.sku, p.name AS product_name, p.unit, w.name AS warehouse_name, m.quantity, m.state, m.quantity * COALESCE(m.unit_cost, 0) AS amount
                   FROM stock_movements m JOIN products p ON p.id = m.product_id JOIN warehouses w ON w.id = m.warehouse_id
                        LEFT JOIN stock_vouchers v ON v.id = m.voucher_id LEFT JOIN suppliers s ON s.id = m.supplier_id
                  WHERE " . implode(' AND ', $where) . ') r';

        return $this->paginate($dt, 'r.*', $sub, [], $params, [], [], ['r.voucher_reference', 'r.reference', 'r.document', 'r.supplier_name', 'r.sku', 'r.product_name', 'r.warehouse_name']);
    }

    /** @return array{entries: int, amount: float, suppliers: int, products: int} */
    public function supplyTotals(array $filters): array
    {
        [$where, $params] = $this->supplyConditions($filters);
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS entries, COALESCE(SUM(m.quantity * COALESCE(m.unit_cost, 0)), 0) AS amount,
                    COUNT(DISTINCT m.supplier_id) AS suppliers, COUNT(DISTINCT m.product_id) AS products
               FROM stock_movements m JOIN products p ON p.id = m.product_id WHERE ' . implode(' AND ', $where),
            $params
        ) ?? [];

        return ['entries' => (int) ($row['entries'] ?? 0), 'amount' => (float) ($row['amount'] ?? 0), 'suppliers' => (int) ($row['suppliers'] ?? 0), 'products' => (int) ($row['products'] ?? 0)];
    }

    private function supplyConditions(array $filters): array
    {
        [$where, $params] = $this->movementConditions($filters);
        array_unshift($where, "m.type = 'in'", "m.reason = 'purchase'");
        if (($supplier = self::id($filters, 'supplier_id')) !== null) {
            $where[] = 'm.supplier_id = ' . $supplier;
        } elseif (!empty($filters['no_supplier'])) {
            $where[] = 'm.supplier_id IS NULL';
        }
        if (($product = self::id($filters, 'product_id')) !== null) {
            $where[] = 'm.product_id = ' . $product;
        }

        return [$where, $params];
    }

    // ------------------------------------------------------------------ Mouvements par article

    /**
     * Synthèse des mouvements par article sur la période : stock physique (bon + mauvais état) au début et à la fin,
     * entrées, sorties, transferts nets (utile pour un dépôt), écarts d'inventaire, et déclassements nets (changement
     * d'état, sans effet sur le stock physique). Filtres : from, to, warehouse_id, category_id.
     */
    public function movements(DataTableRequest $dt, array $filters): array
    {
        [$start, $to] = self::period($filters);
        $warehouse = self::id($filters, 'warehouse_id');
        // Effet d'un mouvement sur le stock physique du périmètre (le dépôt choisi, sinon les dépôts affichés) : un transfert
        // compte en entrée s'il arrive dans le périmètre, en sortie s'il en part, pour rien s'il y reste.
        $inside = static fn (string $column): string => $warehouse !== null ? "$column = $warehouse" : '';
        $from = $warehouse !== null ? $inside('m.warehouse_id') : $this->scope->sql('m.warehouse_id');
        $dest = $warehouse !== null ? $inside('m.to_warehouse_id') : $this->scope->sql('m.to_warehouse_id');
        $transfer = "(IF(COALESCE($dest, 0), m.quantity, 0) - IF($from, m.quantity, 0))";
        $delta = "CASE m.type WHEN 'in' THEN m.quantity WHEN 'out' THEN -m.quantity WHEN 'adjust' THEN m.quantity WHEN 'transfer' THEN $transfer ELSE 0 END";
        $in = "m.moved_on BETWEEN '$start' AND '$to'";
        $join = "m.product_id = p.id AND ($from OR COALESCE($dest, 0))";
        [$where, $params] = self::category($filters, 'p');
        $sub = "(SELECT p.id, p.sku, p.name, p.unit, c.name AS category_name,
                        COALESCE(SUM(IF(m.moved_on < '$start', $delta, 0)), 0) AS opening,
                        COALESCE(SUM(IF($in AND m.type = 'in' AND m.reason <> 'transit', m.quantity, 0)), 0) AS qty_in,
                        COALESCE(SUM(IF($in AND m.type = 'out' AND m.reason <> 'transit', m.quantity, 0)), 0) AS qty_out,
                        COALESCE(SUM(IF($in, CASE WHEN m.type = 'transfer' THEN $transfer WHEN m.reason = 'transit' THEN IF(m.type = 'in', m.quantity, -m.quantity) ELSE 0 END, 0)), 0) AS transfers,
                        COALESCE(SUM(IF($in AND m.type = 'adjust', m.quantity, 0)), 0) AS adjusted,
                        COALESCE(SUM(IF($in, CASE m.type WHEN 'downgrade' THEN m.quantity WHEN 'restore' THEN -m.quantity ELSE 0 END, 0)), 0) AS downgraded,
                        COALESCE(SUM(IF(m.moved_on <= '$to', $delta, 0)), 0) AS closing,
                        COALESCE(SUM($in), 0) AS moves
                   FROM products p LEFT JOIN categories c ON c.id = p.category_id LEFT JOIN stock_movements m ON $join
                  WHERE " . implode(' AND ', $where ?: ['1=1']) . ' GROUP BY p.id) r';

        return $this->paginate($dt, 'r.*', $sub, ['(r.opening <> 0 OR r.closing <> 0 OR r.moves > 0)'], $params, [], [], ['r.sku', 'r.name', 'r.category_name']);
    }

    /** @return array{moves: int, entries: int, exits: int, products: int, value_in: float, value_out: float} */
    public function movementTotals(array $filters): array
    {
        [$where, $params] = $this->movementConditions($filters);
        $row = $this->db->fetchOne(
            "SELECT COUNT(*) AS moves, COALESCE(SUM(m.type = 'in' AND m.reason <> 'transit'), 0) AS entries, COALESCE(SUM(m.type = 'out' AND m.reason <> 'transit'), 0) AS exits, COUNT(DISTINCT m.product_id) AS products,
                    COALESCE(SUM(IF(m.type = 'in' AND m.reason <> 'transit', m.quantity * COALESCE(m.unit_cost, 0), 0)), 0) AS value_in,
                    COALESCE(SUM(IF(m.type = 'out' AND m.reason <> 'transit', m.quantity * COALESCE(m.unit_cost, 0), 0)), 0) AS value_out
               FROM stock_movements m JOIN products p ON p.id = m.product_id WHERE " . implode(' AND ', $where ?: ['1=1']),
            $params
        ) ?? [];

        return [
            'moves' => (int) ($row['moves'] ?? 0), 'entries' => (int) ($row['entries'] ?? 0), 'exits' => (int) ($row['exits'] ?? 0),
            'products' => (int) ($row['products'] ?? 0), 'value_in' => (float) ($row['value_in'] ?? 0), 'value_out' => (float) ($row['value_out'] ?? 0),
        ];
    }

    // ------------------------------------------------------------------ Réservations par article

    /**
     * Par article : bon état en stock, réservé non payé, réservé payé, non réservé. Filtres : warehouse_id, category_id,
     * view (reserved | unpaid | paid | free).
     */
    public function reservations(DataTableRequest $dt, array $filters): array
    {
        $warehouse = self::id($filters, 'warehouse_id');
        [$where, $params] = self::category($filters, 'p');
        $where[] = '(COALESCE(s.quantity, 0) <> 0 OR o.product_id IS NOT NULL)';
        $sub = "(SELECT p.id, p.sku, p.name, p.unit, c.name AS category_name, COALESCE(s.quantity, 0) AS quantity,
                        COALESCE(o.unpaid, 0) AS reserved_unpaid, COALESCE(o.paid, 0) AS reserved_paid,
                        COALESCE(s.quantity, 0) - COALESCE(o.unpaid, 0) - COALESCE(o.paid, 0) AS available, COALESCE(o.amount, 0) AS reserved_amount
                   FROM products p LEFT JOIN categories c ON c.id = p.category_id
                   LEFT JOIN " . ProductRepository::quantities($warehouse, $this->scope->sql('warehouse_id')) . " ON s.product_id = p.id
                   LEFT JOIN (SELECT l.product_id, SUM(IF(r.paid_on IS NULL, l.quantity - l.delivered_quantity, 0)) AS unpaid,
                                     SUM(IF(r.paid_on IS NOT NULL, l.quantity - l.delivered_quantity, 0)) AS paid,
                                     SUM(ROUND(ROUND((l.quantity - l.delivered_quantity) * l.unit_price * (1 - l.discount / 100), 2) * (1 + l.tax_rate / 100), 2)) AS amount
                                FROM reservation_lines l JOIN reservations r ON r.id = l.reservation_id
                               WHERE r.status = 'open' AND l.quantity > l.delivered_quantity AND " . $this->scope->sql('r.warehouse_id') . ($warehouse !== null ? " AND r.warehouse_id = $warehouse" : '') . " GROUP BY l.product_id) o ON o.product_id = p.id
                  WHERE " . implode(' AND ', $where) . ') r';
        $view = [
            'reserved' => 'r.reserved_unpaid + r.reserved_paid > 0', 'unpaid' => 'r.reserved_unpaid > 0', 'paid' => 'r.reserved_paid > 0', 'free' => 'r.available > 0',
        ][$filters['view'] ?? ''] ?? null;

        return $this->paginate($dt, 'r.*', $sub, [], $params, $view !== null ? [$view] : [], [], ['r.sku', 'r.name', 'r.category_name']);
    }

    // ------------------------------------------------------------------ Filtres communs

    /** Conditions sur les mouvements (alias m, articles p) : période, dépôt (origine ou destination), catégorie, état. */
    private function movementConditions(array $filters): array
    {
        [$from, $to] = self::period($filters);
        [$where, $params] = self::category($filters, 'p');
        $where[] = "m.moved_on BETWEEN '$from' AND '$to'";
        $where[] = $this->scope->sql('m.warehouse_id', 'm.to_warehouse_id');
        if (($warehouse = self::id($filters, 'warehouse_id')) !== null) {
            $where[] = "(m.warehouse_id = $warehouse OR m.to_warehouse_id = $warehouse)";
        }
        if (in_array($filters['state'] ?? null, ['good', 'bad'], true)) {
            $where[] = "m.state = '" . $filters['state'] . "'";
        }

        return [$where, $params];
    }

    private static function category(array $filters, string $alias): array
    {
        $id = self::id($filters, 'category_id');

        return $id !== null ? [["$alias.category_id = $id"], []] : [[], []];
    }

    private static function id(array $filters, string $key): ?int
    {
        $id = (int) ($filters[$key] ?? 0);

        return $id > 0 ? $id : null;
    }

    /** @return array{0: string, 1: string} période bornée : du début des temps à aujourd'hui si rien n'est précisé */
    private static function period(array $filters): array
    {
        $day = static fn (mixed $v, string $default): string => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 ? $v : $default;

        return [$day($filters['from'] ?? null, '1970-01-01'), $day($filters['to'] ?? null, date('Y-m-d'))];
    }
}
