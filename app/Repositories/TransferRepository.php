<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\DataTableRequest;
use App\Core\Database;
use App\Security\SiteScope;

/**
 * Transferts entre sites (bons TS-AAAA-0001) : en-tête, lignes et lectures. Un bon est visible des sites de son dépôt
 * d'origine et de son dépôt de destination (App\Security\SiteScope). Les écritures se font dans la transaction de
 * TransferService.
 */
final class TransferRepository extends Repository
{
    public const STATUSES = ['transit', 'received', 'cancelled'];

    public const SORTABLE = [
        'reference' => 't.reference',
        'shipped_on' => 't.shipped_on',
        'from_name' => 'fw.name',
        'to_name' => 'tw.name',
        'items' => 'items',
        'status' => 't.status',
        'received_on' => 't.received_on',
        'user_name' => 'u.last_name',
    ];

    private const ARTICLES = "(SELECT GROUP_CONCAT(p.name ORDER BY l.id SEPARATOR ', ') FROM site_transfer_lines l JOIN products p ON p.id = l.product_id WHERE l.transfer_id = t.id)";

    private const SELECT = "t.id, t.reference, t.from_warehouse_id, t.to_warehouse_id, t.status, t.state, t.shipped_on, t.carrier, t.notes,
        t.received_on, t.receipt_notes, t.cancel_reason, t.created_at, t.received_at, t.cancelled_at,
        fw.name AS from_name, fs.id AS from_site_id, fs.name AS from_site, tw.name AS to_name, ts.id AS to_site_id, ts.name AS to_site,
        CONCAT(u.first_name, ' ', u.last_name) AS user_name, CONCAT(r.first_name, ' ', r.last_name) AS receiver_name,
        CONCAT(c.first_name, ' ', c.last_name) AS canceller_name";

    private const FROM = 'site_transfers t
        JOIN warehouses fw ON fw.id = t.from_warehouse_id JOIN sites fs ON fs.id = fw.site_id
        JOIN warehouses tw ON tw.id = t.to_warehouse_id JOIN sites ts ON ts.id = tw.site_id
        LEFT JOIN users u ON u.id = t.created_by
        LEFT JOIN users r ON r.id = t.received_by
        LEFT JOIN users c ON c.id = t.cancelled_by';

    /** Agrégats d'un bon : nombre d'articles, quantités envoyées et reçues, valeur envoyée (au coût de l'expédition). */
    private const SUMS = '(SELECT COUNT(*) FROM site_transfer_lines l WHERE l.transfer_id = t.id) AS items,
        (SELECT COALESCE(SUM(l.quantity), 0) FROM site_transfer_lines l WHERE l.transfer_id = t.id) AS quantity,
        (SELECT SUM(l.received_quantity) FROM site_transfer_lines l WHERE l.transfer_id = t.id) AS received_quantity,
        (SELECT COALESCE(SUM(l.quantity * l.unit_cost), 0) FROM site_transfer_lines l WHERE l.transfer_id = t.id) AS value';

    public function __construct(Database $db, private readonly SiteScope $scope)
    {
        parent::__construct($db);
    }

    /** Filtres : status, direction (out : expédiés par mes sites | in : à recevoir par mes sites), warehouse_id, from, to. */
    public function datatable(DataTableRequest $dt, array $filters): array
    {
        [$where, $params] = $this->conditions($filters);

        return $this->paginate($dt, self::SELECT . ', ' . self::SUMS . ', ' . self::ARTICLES . ' AS articles', self::FROM,
            [$this->scope->sql('t.from_warehouse_id', 't.to_warehouse_id')], [], $where, $params,
            ['t.reference', 't.carrier', 't.notes', 'fw.name', 'tw.name', self::ARTICLES]);
    }

    /** @return array{count: int, transit: int, to_receive: int, received: int, gaps: int, transit_value: float} */
    public function totals(array $filters): array
    {
        [$where, $params] = $this->conditions($filters);
        $where[] = $this->scope->sql('t.from_warehouse_id', 't.to_warehouse_id');
        $receive = $this->scope->sql('t.to_warehouse_id');
        $row = $this->db->fetchOne(
            "SELECT COUNT(*) AS n, COALESCE(SUM(t.status = 'transit'), 0) AS transit,
                    COALESCE(SUM(t.status = 'transit' AND $receive), 0) AS to_receive,
                    COALESCE(SUM(t.status = 'received'), 0) AS received,
                    COALESCE(SUM(t.status = 'received' AND EXISTS (SELECT 1 FROM site_transfer_lines g WHERE g.transfer_id = t.id AND g.received_quantity < g.quantity)), 0) AS gaps,
                    COALESCE(SUM(IF(t.status = 'transit', (SELECT SUM(l.quantity * l.unit_cost) FROM site_transfer_lines l WHERE l.transfer_id = t.id), 0)), 0) AS transit_value
               FROM site_transfers t WHERE " . implode(' AND ', $where),
            $params
        ) ?? [];

        return [
            'count' => (int) ($row['n'] ?? 0), 'transit' => (int) ($row['transit'] ?? 0), 'to_receive' => (int) ($row['to_receive'] ?? 0),
            'received' => (int) ($row['received'] ?? 0), 'gaps' => (int) ($row['gaps'] ?? 0), 'transit_value' => (float) ($row['transit_value'] ?? 0),
        ];
    }

    /** @return array{0: list<string>, 1: array<string, mixed>} */
    private function conditions(array $filters): array
    {
        $where = [];
        $params = [];
        if (in_array($filters['status'] ?? null, self::STATUSES, true)) {
            $where[] = 't.status = :f_status';
            $params['f_status'] = $filters['status'];
        }
        if (($filters['direction'] ?? null) === 'in') {
            $where[] = $this->scope->sql('t.to_warehouse_id');
        } elseif (($filters['direction'] ?? null) === 'out') {
            $where[] = $this->scope->sql('t.from_warehouse_id');
        }
        if (!empty($filters['warehouse_id'])) {
            $where[] = '(t.from_warehouse_id = :f_w1 OR t.to_warehouse_id = :f_w2)';
            $params['f_w1'] = $params['f_w2'] = (int) $filters['warehouse_id'];
        }
        if (!empty($filters['from'])) {
            $where[] = 't.shipped_on >= :f_from';
            $params['f_from'] = $filters['from'];
        }
        if (!empty($filters['to'])) {
            $where[] = 't.shipped_on <= :f_to';
            $params['f_to'] = $filters['to'];
        }

        return [$where, $params];
    }

    /** Un bon, s'il touche un site autorisé de l'utilisateur (origine ou destination). */
    public function find(int $id): ?array
    {
        return $this->db->fetchOne(
            'SELECT ' . self::SELECT . ', ' . self::SUMS . ' FROM ' . self::FROM . ' WHERE t.id = :id AND ' . $this->scope->allowedSql('t.from_warehouse_id', 't.to_warehouse_id'),
            ['id' => $id]
        );
    }

    /** En-tête verrouillé jusqu'à la fin de la transaction (mêmes droits de lecture que find()). */
    public function lock(int $id): ?array
    {
        return $this->db->fetchOne(
            'SELECT id, reference, from_warehouse_id, to_warehouse_id, status, state, shipped_on FROM site_transfers t
              WHERE t.id = :id AND ' . $this->scope->allowedSql('t.from_warehouse_id', 't.to_warehouse_id') . ' FOR UPDATE',
            ['id' => $id]
        );
    }

    /** Lignes d'un bon : article, quantités envoyée et reçue, coût unitaire à l'expédition. */
    public function lines(int $id): array
    {
        return $this->db->fetchAll(
            'SELECT l.id, l.product_id, l.quantity, l.received_quantity, l.unit_cost, p.sku, p.name AS product_name, p.unit
               FROM site_transfer_lines l JOIN products p ON p.id = l.product_id WHERE l.transfer_id = :id ORDER BY l.id',
            ['id' => $id]
        );
    }

    /** Mouvements de stock d'un bon (expédition, réception, retour). */
    public function movements(int $id): array
    {
        return $this->db->fetchAll(
            "SELECT m.id, m.reference, m.type, m.product_id, m.warehouse_id, m.quantity, m.moved_on, p.name AS product_name, p.unit, w.name AS warehouse_name
               FROM stock_movements m JOIN products p ON p.id = m.product_id JOIN warehouses w ON w.id = m.warehouse_id
              WHERE m.transfer_id = :id ORDER BY m.id",
            ['id' => $id]
        );
    }

    /**
     * Quantités d'un article en transit vers les sites affichés ou depuis eux (fiche de l'article).
     *
     * @return list<array{reference: string, id: int, quantity: float, from_name: string, to_name: string, to_site: string, shipped_on: string}>
     */
    public function inTransitForProduct(int $productId): array
    {
        return $this->db->fetchAll(
            "SELECT t.id, t.reference, l.quantity, t.shipped_on, fw.name AS from_name, tw.name AS to_name, ts.name AS to_site
               FROM site_transfer_lines l JOIN site_transfers t ON t.id = l.transfer_id
               JOIN warehouses fw ON fw.id = t.from_warehouse_id JOIN warehouses tw ON tw.id = t.to_warehouse_id JOIN sites ts ON ts.id = tw.site_id
              WHERE l.product_id = :p AND t.status = 'transit' AND " . $this->scope->sql('t.from_warehouse_id', 't.to_warehouse_id') . '
              ORDER BY t.shipped_on, t.id',
            ['p' => $productId]
        );
    }

    /** Bons en transit à destination des sites de l'utilisateur (notifications, menu). */
    public function toReceiveCount(): int
    {
        return (int) $this->db->fetchValue("SELECT COUNT(*) FROM site_transfers t WHERE t.status = 'transit' AND " . $this->scope->allowedSql('t.to_warehouse_id'));
    }


    public function insert(array $t): int
    {
        return $this->db->insert(
            'INSERT INTO site_transfers (reference, from_warehouse_id, to_warehouse_id, state, shipped_on, carrier, notes, created_by)
             VALUES (:reference, :from_warehouse_id, :to_warehouse_id, :state, :shipped_on, :carrier, :notes, :created_by)',
            $t
        );
    }

    public function insertLine(int $transferId, int $productId, float $quantity, float $unitCost): void
    {
        $this->db->execute(
            'INSERT INTO site_transfer_lines (transfer_id, product_id, quantity, unit_cost) VALUES (:t, :p, :q, :c)',
            ['t' => $transferId, 'p' => $productId, 'q' => round($quantity, 3), 'c' => round($unitCost, 4)]
        );
    }

    public function setLineReceived(int $lineId, float $quantity): void
    {
        $this->db->execute('UPDATE site_transfer_lines SET received_quantity = :q WHERE id = :id', ['q' => round($quantity, 3), 'id' => $lineId]);
    }

    public function setReceived(int $id, string $day, ?string $notes, ?int $userId): void
    {
        $this->db->execute(
            "UPDATE site_transfers SET status = 'received', received_on = :d, receipt_notes = :n, received_by = :u, received_at = NOW() WHERE id = :id",
            ['d' => $day, 'n' => $notes, 'u' => $userId, 'id' => $id]
        );
    }

    public function setCancelled(int $id, string $reason, ?int $userId): void
    {
        $this->db->execute(
            "UPDATE site_transfers SET status = 'cancelled', cancel_reason = :r, cancelled_by = :u, cancelled_at = NOW() WHERE id = :id",
            ['r' => $reason, 'u' => $userId, 'id' => $id]
        );
    }
}
