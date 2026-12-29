<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\DataTableRequest;
use App\Core\Database;
use App\Security\SiteScope;

/**
 * Niveaux de stock et mouvements. Les écritures se font dans la transaction ouverte par StockService.
 * Les lectures se limitent aux mouvements d'un dépôt affiché (origine ou destination) : App\Security\SiteScope.
 */
final class StockRepository extends Repository
{
    public function __construct(Database $db, private readonly SiteScope $scope)
    {
        parent::__construct($db);
    }

    public const SORTABLE = [
        'moved_on' => 'm.moved_on',
        'reference' => 'm.reference',
        'type' => 'm.type',
        'product_name' => 'p.name',
        'warehouse_name' => 'w.name',
        'quantity' => 'm.quantity',
        'balance_before' => 'balance_before',
        'balance_after' => 'm.balance_after',
        'user_name' => 'u.last_name',
    ];

    private const SELECT = "m.id, m.reference, m.type, m.state, m.reason, m.product_id, m.warehouse_id, m.to_warehouse_id, m.quantity, m.unit_cost, m.cost_currency, m.cost_amount,
        m.balance_after,
        -- Stock avant (même dépôt, même état que balance_after) : on retire l'effet du mouvement (Movement::sign ; ajustement = écart signé)
        ROUND(m.balance_after - CASE WHEN m.type IN ('in', 'downgrade', 'adjust') THEN m.quantity ELSE -m.quantity END, 3) AS balance_before,
        m.supplier_id, m.document, m.moved_on, m.notes, m.created_at, m.voucher_id, v.reference AS voucher_reference,
        p.sku, p.name AS product_name, p.unit, w.name AS warehouse_name, tw.name AS to_warehouse_name, s.name AS supplier_name,
        CONCAT(u.first_name, ' ', u.last_name) AS user_name";

    private const FROM = 'stock_movements m
        JOIN products p ON p.id = m.product_id
        JOIN warehouses w ON w.id = m.warehouse_id
        LEFT JOIN warehouses tw ON tw.id = m.to_warehouse_id
        LEFT JOIN suppliers s ON s.id = m.supplier_id
        LEFT JOIN users u ON u.id = m.created_by
        LEFT JOIN stock_vouchers v ON v.id = m.voucher_id';

    /** Filtres : type, state, reason, product_id, warehouse_id (origine ou destination), supplier_id, category_id, from, to. */
    public function datatable(DataTableRequest $dt, array $filters): array
    {
        $where = [];
        $params = [];
        foreach (['type' => 'm.type', 'state' => 'm.state', 'reason' => 'm.reason', 'product_id' => 'm.product_id', 'supplier_id' => 'm.supplier_id', 'category_id' => 'p.category_id'] as $key => $column) {
            if (!empty($filters[$key])) {
                $where[] = "$column = :f_$key";
                $params["f_$key"] = $filters[$key];
            }
        }
        if (!empty($filters['warehouse_id'])) {
            $where[] = '(m.warehouse_id = :f_w1 OR m.to_warehouse_id = :f_w2)';
            $params['f_w1'] = $params['f_w2'] = (int) $filters['warehouse_id'];
        }
        if (!empty($filters['from'])) {
            $where[] = 'm.moved_on >= :f_from';
            $params['f_from'] = $filters['from'];
        }
        if (!empty($filters['to'])) {
            $where[] = 'm.moved_on <= :f_to';
            $params['f_to'] = $filters['to'];
        }

        return $this->paginate($dt, self::SELECT, self::FROM, [$this->scope->sql('m.warehouse_id', 'm.to_warehouse_id')], [], $where, $params, ['m.reference', 'v.reference', 'p.sku', 'p.name', 'm.document', 'm.notes', 's.name']);
    }

    public function find(int $id): ?array
    {
        return $this->db->fetchOne('SELECT ' . self::SELECT . ' FROM ' . self::FROM . ' WHERE m.id = :id', ['id' => $id]);
    }

    /** Derniers mouvements d'un article, du plus récent au plus ancien. */
    public function forProduct(int $productId, int $limit = 20): array
    {
        return $this->db->fetchAll(
            'SELECT ' . self::SELECT . ' FROM ' . self::FROM . ' WHERE m.product_id = :id AND ' . $this->scope->sql('m.warehouse_id', 'm.to_warehouse_id') . ' ORDER BY m.moved_on DESC, m.id DESC LIMIT ' . max(1, min(200, $limit)),
            ['id' => $productId]
        );
    }

    public function recent(int $limit = 8): array
    {
        return $this->db->fetchAll('SELECT ' . self::SELECT . ' FROM ' . self::FROM . ' WHERE ' . $this->scope->sql('m.warehouse_id', 'm.to_warehouse_id') . ' ORDER BY m.moved_on DESC, m.id DESC LIMIT ' . max(1, min(50, $limit)));
    }

    /** Nombre de mouvements par jour et par type depuis une date (graphique de l'accueil). */
    public function dailyCounts(string $since): array
    {
        return $this->db->fetchAll(
            "SELECT m.moved_on AS day, IF(m.type IN ('in', 'out'), m.type, 'other') AS kind, COUNT(*) AS n
               FROM stock_movements m WHERE m.moved_on >= :since AND " . $this->scope->sql('m.warehouse_id', 'm.to_warehouse_id') . " GROUP BY m.moved_on, kind",
            ['since' => $since]
        );
    }

    /** @return array{total: int, in: int, out: int} mouvements d'une journée */
    public function dayCounts(string $day): array
    {
        $row = $this->db->fetchOne(
            "SELECT COUNT(*) AS total, COALESCE(SUM(type = 'in'), 0) AS `in`, COALESCE(SUM(type = 'out'), 0) AS `out`
               FROM stock_movements WHERE moved_on = :d AND " . $this->scope->sql('warehouse_id', 'to_warehouse_id'),
            ['d' => $day]
        ) ?? [];

        return ['total' => (int) ($row['total'] ?? 0), 'in' => (int) ($row['in'] ?? 0), 'out' => (int) ($row['out'] ?? 0)];
    }

    // ------------------------------------------------------------------ Écritures (dans une transaction)

    /**
     * Niveaux d'un article dans un dépôt, verrouillés jusqu'à la fin de la transaction (créés à 0 s'ils n'existent pas) :
     * bon état, mauvais état, et part du bon état réservée à des clients.
     *
     * @return array{good: float, bad: float, reserved: float}
     */
    public function lockLevel(int $productId, int $warehouseId): array
    {
        $this->db->execute('INSERT IGNORE INTO stock_levels (product_id, warehouse_id, quantity) VALUES (:p, :w, 0)', ['p' => $productId, 'w' => $warehouseId]);
        $row = $this->db->fetchOne('SELECT quantity, bad_quantity, reserved_quantity FROM stock_levels WHERE product_id = :p AND warehouse_id = :w FOR UPDATE', ['p' => $productId, 'w' => $warehouseId]) ?? [];

        return ['good' => (float) ($row['quantity'] ?? 0), 'bad' => (float) ($row['bad_quantity'] ?? 0), 'reserved' => (float) ($row['reserved_quantity'] ?? 0)];
    }

    /** @param 'good'|'bad' $state */
    public function setLevel(int $productId, int $warehouseId, string $state, float $quantity): void
    {
        $column = $state === 'bad' ? 'bad_quantity' : 'quantity';
        $this->db->execute("UPDATE stock_levels SET $column = :q WHERE product_id = :p AND warehouse_id = :w", ['q' => round($quantity, 3), 'p' => $productId, 'w' => $warehouseId]);
    }

    /** Part du bon état réservée à des clients dans ce dépôt (niveau verrouillé au préalable par lockLevel). */
    public function setReserved(int $productId, int $warehouseId, float $quantity): void
    {
        $this->db->execute('UPDATE stock_levels SET reserved_quantity = :q WHERE product_id = :p AND warehouse_id = :w', ['q' => round(max(0.0, $quantity), 3), 'p' => $productId, 'w' => $warehouseId]);
    }

    /** Stock physique d'un article, tous dépôts et tous états confondus. */
    public function total(int $productId): float
    {
        return (float) $this->db->fetchValue('SELECT COALESCE(SUM(quantity + bad_quantity), 0) FROM stock_levels WHERE product_id = :p', ['p' => $productId]);
    }


    public function insert(array $m): int
    {
        return $this->db->insert(
            'INSERT INTO stock_movements (reference, type, state, reason, product_id, warehouse_id, to_warehouse_id, quantity, unit_cost, cost_currency, cost_amount, balance_after,
                                          supplier_id, document, moved_on, notes, created_by, transfer_id)
             VALUES (:reference, :type, :state, :reason, :product_id, :warehouse_id, :to_warehouse_id, :quantity, :unit_cost, :cost_currency, :cost_amount, :balance_after,
                     :supplier_id, :document, :moved_on, :notes, :created_by, :transfer_id)',
            $m + ['transfer_id' => null, 'cost_currency' => null, 'cost_amount' => null]
        );
    }

    public function lock(string $name, int $seconds = 10): bool
    {
        return (int) $this->db->fetchValue('SELECT GET_LOCK(:n, :s)', ['n' => $name, 's' => $seconds]) === 1;
    }

    public function unlock(string $name): void
    {
        $this->db->fetchValue('SELECT RELEASE_LOCK(:n)', ['n' => $name]);
    }
}
