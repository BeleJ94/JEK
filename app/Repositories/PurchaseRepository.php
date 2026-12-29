<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\DataTableRequest;
use App\Core\Database;
use App\Security\SiteScope;

/**
 * Commandes fournisseurs (CF-AAAA-0001) : en-tête, lignes, réceptions et paiements. Une commande est visible des sites
 * de son dépôt de livraison (App\Security\SiteScope). Écritures dans la transaction de PurchaseService.
 */
final class PurchaseRepository extends Repository
{
    public const STATUSES = ['open', 'partial', 'received', 'closed', 'cancelled'];

    public const SORTABLE = [
        'reference' => 'o.reference',
        'ordered_on' => 'o.ordered_on',
        'supplier_name' => 's.name',
        'warehouse_name' => 'w.name',
        'expected_on' => 'o.expected_on',
        'status' => 'o.status',
        'total' => 'o.total',
        'received_value' => 'o.received_value',
        'paid_amount' => 'o.paid_amount',
        'due' => 'due',
    ];

    private const ARTICLES = "(SELECT GROUP_CONCAT(p.name ORDER BY l.id SEPARATOR ', ') FROM purchase_order_lines l JOIN products p ON p.id = l.product_id WHERE l.order_id = o.id)";

    private const SELECT = "o.id, o.reference, o.supplier_id, o.warehouse_id, o.status, o.ordered_on, o.expected_on, o.supplier_ref, o.notes, o.currency, o.rate,
        o.total, o.received_value, o.paid_amount, ROUND(o.received_value - o.paid_amount, 2) AS due, o.close_reason, o.created_at, o.closed_at,
        (o.status IN ('open', 'partial') AND o.expected_on IS NOT NULL AND o.expected_on < CURDATE()) AS late,
        s.name AS supplier_name, s.phone AS supplier_phone, w.name AS warehouse_name, st.id AS site_id, st.name AS site_name,
        CONCAT(u.first_name, ' ', u.last_name) AS user_name, CONCAT(c.first_name, ' ', c.last_name) AS closer_name,
        (SELECT COUNT(*) FROM purchase_order_lines l WHERE l.order_id = o.id) AS items";

    private const FROM = 'purchase_orders o
        JOIN suppliers s ON s.id = o.supplier_id
        JOIN warehouses w ON w.id = o.warehouse_id JOIN sites st ON st.id = w.site_id
        LEFT JOIN users u ON u.id = o.created_by
        LEFT JOIN users c ON c.id = o.closed_by';

    public function __construct(Database $db, private readonly SiteScope $scope)
    {
        parent::__construct($db);
    }

    /** Filtres : status (dont « to_receive » = ouvertes ou partielles, « late »), supplier_id, due (yes : reste à payer), from, to. */
    public function datatable(DataTableRequest $dt, array $filters): array
    {
        [$where, $params] = $this->conditions($filters);

        return $this->paginate($dt, self::SELECT . ', ' . self::ARTICLES . ' AS articles', self::FROM, [$this->scope->sql('o.warehouse_id')], [],
            $where, $params, ['o.reference', 'o.supplier_ref', 'o.notes', 's.name', self::ARTICLES]);
    }

    /** @return array{count: int, to_receive: int, late: int, ordered: float, to_receive_value: float, due: float} */
    public function totals(array $filters): array
    {
        [$where, $params] = $this->conditions($filters);
        $where[] = $this->scope->sql('o.warehouse_id');
        $row = $this->db->fetchOne(
            "SELECT COUNT(*) AS n, COALESCE(SUM(o.status IN ('open', 'partial')), 0) AS to_receive,
                    COALESCE(SUM(o.status IN ('open', 'partial') AND o.expected_on < CURDATE()), 0) AS late,
                    COALESCE(SUM(IF(o.status <> 'cancelled', o.total, 0)), 0) AS ordered,
                    COALESCE(SUM(IF(o.status IN ('open', 'partial'), o.total - o.received_value, 0)), 0) AS to_receive_value,
                    COALESCE(SUM(IF(o.status <> 'cancelled', o.received_value - o.paid_amount, 0)), 0) AS due
               FROM purchase_orders o JOIN suppliers s ON s.id = o.supplier_id WHERE " . implode(' AND ', $where),
            $params
        ) ?? [];

        return ['count' => (int) ($row['n'] ?? 0), 'to_receive' => (int) ($row['to_receive'] ?? 0), 'late' => (int) ($row['late'] ?? 0),
            'ordered' => round((float) ($row['ordered'] ?? 0), 2), 'to_receive_value' => round((float) ($row['to_receive_value'] ?? 0), 2),
            'due' => round((float) ($row['due'] ?? 0), 2)];
    }

    /** @return array{0: list<string>, 1: array<string, mixed>} */
    private function conditions(array $filters): array
    {
        $where = [];
        $params = [];
        $status = $filters['status'] ?? null;
        if ($status === 'to_receive') {
            $where[] = "o.status IN ('open', 'partial')";
        } elseif ($status === 'late') {
            $where[] = "o.status IN ('open', 'partial') AND o.expected_on < CURDATE()";
        } elseif (in_array($status, self::STATUSES, true)) {
            $where[] = 'o.status = :f_status';
            $params['f_status'] = $status;
        }
        if (!empty($filters['supplier_id'])) {
            $where[] = 'o.supplier_id = :f_supplier';
            $params['f_supplier'] = (int) $filters['supplier_id'];
        }
        if (($filters['due'] ?? null) === 'yes') {
            $where[] = "o.status <> 'cancelled' AND o.received_value > o.paid_amount";
        }
        foreach (['from' => '>=', 'to' => '<='] as $key => $op) {
            if (!empty($filters[$key])) {
                $where[] = "o.ordered_on $op :f_$key";
                $params["f_$key"] = $filters[$key];
            }
        }

        return [$where, $params];
    }

    public function find(int $id): ?array
    {
        return $this->db->fetchOne('SELECT ' . self::SELECT . ' FROM ' . self::FROM . ' WHERE o.id = :id AND ' . $this->scope->allowedSql('o.warehouse_id'), ['id' => $id]);
    }

    public function lock(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM purchase_orders o WHERE o.id = :id AND ' . $this->scope->allowedSql('o.warehouse_id') . ' FOR UPDATE', ['id' => $id]);
    }

    /** Lignes : quantités commandée et reçue, reste, coût unitaire. */
    public function lines(int $id): array
    {
        return $this->db->fetchAll(
            'SELECT l.id, l.product_id, l.quantity, l.received_quantity, ROUND(l.quantity - l.received_quantity, 3) AS remaining, l.unit_cost, l.cost_amount, ROUND(l.quantity * l.cost_amount, 2) AS amount_foreign,
                    ROUND(l.quantity * l.unit_cost, 2) AS amount, p.sku, p.name AS product_name, p.unit
               FROM purchase_order_lines l JOIN products p ON p.id = l.product_id WHERE l.order_id = :id ORDER BY l.id',
            ['id' => $id]
        );
    }

    /** Réceptions d'une commande, avec leur bon d'entrée. */
    public function receipts(int $id): array
    {
        return $this->db->fetchAll(
            "SELECT r.id, r.voucher_id, r.received_on, r.document, r.value, r.created_at, v.reference AS voucher_reference,
                    (SELECT COUNT(*) FROM stock_movements m WHERE m.voucher_id = r.voucher_id) AS items,
                    CONCAT(u.first_name, ' ', u.last_name) AS user_name
               FROM purchase_receipts r JOIN stock_vouchers v ON v.id = r.voucher_id LEFT JOIN users u ON u.id = r.created_by
              WHERE r.order_id = :id ORDER BY r.id",
            ['id' => $id]
        );
    }

    /** Paiements au fournisseur pour une commande (mouvements de trésorerie) ; account_name null : caisse d'un autre utilisateur. */
    public function payments(int $id): array
    {
        $rows = $this->db->fetchAll(
            "SELECT m.id, m.reference, m.moved_on, -m.amount_usd AS amount, -m.amount AS received, m.rate, a.currency, m.document, a.id AS account_id, a.name AS account_name
               FROM treasury_movements m JOIN treasury_accounts a ON a.id = m.account_id WHERE m.purchase_order_id = :id ORDER BY m.id",
            ['id' => $id]
        );

        return array_map(fn (array $r): array => $this->scope->allowsAccount((int) $r['account_id']) ? $r : ['account_id' => null, 'account_name' => null] + $r, $rows);
    }

    /** Commandes ouvertes d'un article (fiche de l'article : quantités attendues). */
    public function openForProduct(int $productId): array
    {
        return $this->db->fetchAll(
            "SELECT o.id, o.reference, o.expected_on, s.name AS supplier_name, w.name AS warehouse_name, ROUND(l.quantity - l.received_quantity, 3) AS remaining
               FROM purchase_order_lines l JOIN purchase_orders o ON o.id = l.order_id JOIN suppliers s ON s.id = o.supplier_id JOIN warehouses w ON w.id = o.warehouse_id
              WHERE l.product_id = :p AND o.status IN ('open', 'partial') AND l.quantity > l.received_quantity AND " . $this->scope->sql('o.warehouse_id') . '
              ORDER BY o.expected_on IS NULL, o.expected_on, o.id',
            ['p' => $productId]
        );
    }

    /** Commandes en retard de livraison sur mes sites (cloche, pastille du menu). */
    public function lateCount(): int
    {
        return (int) $this->db->fetchValue("SELECT COUNT(*) FROM purchase_orders o WHERE o.status IN ('open', 'partial') AND o.expected_on < CURDATE() AND " . $this->scope->sql('o.warehouse_id'));
    }

    /** Dette envers un fournisseur : valeur reçue non payée, sur mes sites. */
    public function supplierDue(int $supplierId): float
    {
        return round((float) $this->db->fetchValue(
            "SELECT COALESCE(SUM(o.received_value - o.paid_amount), 0) FROM purchase_orders o WHERE o.supplier_id = :s AND o.status <> 'cancelled' AND " . $this->scope->sql('o.warehouse_id'),
            ['s' => $supplierId]
        ), 2);
    }

    // ------------------------------------------------------------------ Écritures

    public function insert(array $o): int
    {
        return $this->db->insert(
            'INSERT INTO purchase_orders (reference, supplier_id, warehouse_id, ordered_on, expected_on, supplier_ref, notes, currency, rate, total, created_by)
             VALUES (:reference, :supplier_id, :warehouse_id, :ordered_on, :expected_on, :supplier_ref, :notes, :currency, :rate, :total, :created_by)',
            $o
        );
    }

    public function insertLine(int $orderId, int $productId, float $quantity, float $unitCost, ?float $costAmount = null): void
    {
        $this->db->execute('INSERT INTO purchase_order_lines (order_id, product_id, quantity, unit_cost, cost_amount) VALUES (:o, :p, :q, :c, :a)',
            ['o' => $orderId, 'p' => $productId, 'q' => round($quantity, 3), 'c' => round($unitCost, 6), 'a' => $costAmount]);
    }

    public function addReceived(int $lineId, float $quantity): void
    {
        $this->db->execute('UPDATE purchase_order_lines SET received_quantity = received_quantity + :q WHERE id = :id', ['q' => round($quantity, 3), 'id' => $lineId]);
    }

    public function insertReceipt(int $orderId, int $voucherId, string $day, ?string $document, float $value, ?int $userId): int
    {
        return $this->db->insert(
            'INSERT INTO purchase_receipts (order_id, voucher_id, received_on, document, value, created_by) VALUES (:o, :v, :d, :doc, :val, :u)',
            ['o' => $orderId, 'v' => $voucherId, 'd' => $day, 'doc' => $document, 'val' => round($value, 2), 'u' => $userId]
        );
    }

    public function setReceived(int $id, float $value, string $status): void
    {
        $this->db->execute('UPDATE purchase_orders SET received_value = received_value + :v, status = :s WHERE id = :id', ['v' => round($value, 2), 's' => $status, 'id' => $id]);
    }

    public function addPaid(int $id, float $amount): void
    {
        $this->db->execute('UPDATE purchase_orders SET paid_amount = paid_amount + :a WHERE id = :id', ['a' => round($amount, 2), 'id' => $id]);
    }

    public function setClosed(int $id, string $status, string $reason, ?int $userId): void
    {
        $this->db->execute('UPDATE purchase_orders SET status = :s, close_reason = :r, closed_by = :u, closed_at = NOW() WHERE id = :id',
            ['s' => $status, 'r' => $reason, 'u' => $userId, 'id' => $id]);
    }
}
