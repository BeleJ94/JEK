<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\DataTableRequest;

/**
 * Bons de stock : en-tête d'un mouvement saisi à la main (entrée, sortie, transfert, inventaire, changement d'état),
 * dont les lignes sont les mouvements de stock de chaque article (stock_movements.voucher_id).
 */
final class VoucherRepository extends Repository
{
    /** Préfixe de numérotation par type de mouvement. */
    public const PREFIXES = ['in' => 'BE', 'out' => 'BS', 'transfer' => 'BT', 'adjust' => 'INV', 'downgrade' => 'BC', 'restore' => 'BC'];

    public const SORTABLE = [
        'reference' => 'v.reference',
        'moved_on' => 'v.moved_on',
        'type' => 'v.type',
        'warehouse_name' => 'w.name',
        'items' => 'items',
        'document' => 'v.document',
        'user_name' => 'u.last_name',
        'signed_at' => 'v.signed_at',
    ];

    private const ARTICLES = "(SELECT GROUP_CONCAT(p.name ORDER BY m.id SEPARATOR ', ') FROM stock_movements m JOIN products p ON p.id = m.product_id WHERE m.voucher_id = v.id)";

    private const SELECT = "v.id, v.reference, v.type, v.state, v.reason, v.warehouse_id, v.to_warehouse_id, v.supplier_id, v.document, v.moved_on, v.notes,
        v.received_by, v.signed_name, v.signed_mime, v.signed_at, v.created_at,
        w.name AS warehouse_name, tw.name AS to_warehouse_name, s.name AS supplier_name,
        CONCAT(u.first_name, ' ', u.last_name) AS user_name, CONCAT(sb.first_name, ' ', sb.last_name) AS signed_by_name";

    private const FROM = 'stock_vouchers v
        JOIN warehouses w ON w.id = v.warehouse_id
        LEFT JOIN warehouses tw ON tw.id = v.to_warehouse_id
        LEFT JOIN suppliers s ON s.id = v.supplier_id
        LEFT JOIN users u ON u.id = v.created_by
        LEFT JOIN users sb ON sb.id = v.signed_by';

    /** Filtres : type, warehouse_id (origine ou destination), supplier_id, signed (yes | no), from, to. */
    public function datatable(DataTableRequest $dt, array $filters): array
    {
        [$where, $params] = self::conditions($filters);

        return $this->paginate($dt, self::SELECT . ', (SELECT COUNT(*) FROM stock_movements m WHERE m.voucher_id = v.id) AS items, ' . self::ARTICLES . ' AS articles',
            self::FROM, [], [], $where, $params, ['v.reference', 'v.document', 'v.notes', 's.name', 'v.received_by', self::ARTICLES]);
    }

    /** @return array{count: int, signed: int, unsigned: int} */
    public function totals(array $filters): array
    {
        [$where, $params] = self::conditions($filters);
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS n, COALESCE(SUM(v.signed_at IS NOT NULL), 0) AS signed FROM stock_vouchers v WHERE ' . implode(' AND ', $where ?: ['1=1']),
            $params
        ) ?? [];

        return ['count' => (int) ($row['n'] ?? 0), 'signed' => (int) ($row['signed'] ?? 0), 'unsigned' => (int) ($row['n'] ?? 0) - (int) ($row['signed'] ?? 0)];
    }

    /** @return array{0: list<string>, 1: array<string, mixed>} */
    private static function conditions(array $filters): array
    {
        $where = [];
        $params = [];
        foreach (['type' => 'v.type', 'supplier_id' => 'v.supplier_id'] as $key => $column) {
            if (!empty($filters[$key])) {
                $where[] = "$column = :f_$key";
                $params["f_$key"] = $filters[$key];
            }
        }
        if (!empty($filters['warehouse_id'])) {
            $where[] = '(v.warehouse_id = :f_w1 OR v.to_warehouse_id = :f_w2)';
            $params['f_w1'] = $params['f_w2'] = (int) $filters['warehouse_id'];
        }
        if (in_array($filters['signed'] ?? null, ['yes', 'no'], true)) {
            $where[] = 'v.signed_at IS ' . ($filters['signed'] === 'yes' ? 'NOT NULL' : 'NULL');
        }
        if (!empty($filters['from'])) {
            $where[] = 'v.moved_on >= :f_from';
            $params['f_from'] = $filters['from'];
        }
        if (!empty($filters['to'])) {
            $where[] = 'v.moved_on <= :f_to';
            $params['f_to'] = $filters['to'];
        }

        return [$where, $params];
    }

    /** Un bon, avec son justificatif (signed_file : nom de rangement, jamais montré). */
    public function find(int $id): ?array
    {
        return $this->db->fetchOne('SELECT ' . self::SELECT . ', v.signed_file FROM ' . self::FROM . ' WHERE v.id = :id', ['id' => $id]);
    }

    /** Lignes d'un bon : un mouvement de stock par article. */
    public function lines(int $id): array
    {
        return $this->db->fetchAll(
            'SELECT m.id, m.reference, m.product_id, m.quantity, m.unit_cost, m.balance_after, p.sku, p.name AS product_name, p.unit
               FROM stock_movements m JOIN products p ON p.id = m.product_id WHERE m.voucher_id = :id ORDER BY m.id',
            ['id' => $id]
        );
    }

    /** Prochaine référence de l'année pour ce type : BE-AAAA-0001. À appeler sous le verrou de numérotation (StockService). */
    public function nextReference(string $type, string $day): string
    {
        $prefix = (self::PREFIXES[$type] ?? 'BE') . '-' . date('Y', (int) strtotime($day)) . '-';
        $last = (int) $this->db->fetchValue(
            'SELECT COALESCE(MAX(CAST(SUBSTRING(reference, :l) AS UNSIGNED)), 0) FROM stock_vouchers WHERE reference LIKE :p',
            ['l' => strlen($prefix) + 1, 'p' => $prefix . '%']
        );

        return $prefix . sprintf('%04d', $last + 1);
    }

    public function insert(array $v): int
    {
        return $this->db->insert(
            'INSERT INTO stock_vouchers (reference, type, state, reason, warehouse_id, to_warehouse_id, supplier_id, document, moved_on, notes, created_by)
             VALUES (:reference, :type, :state, :reason, :warehouse_id, :to_warehouse_id, :supplier_id, :document, :moved_on, :notes, :created_by)',
            $v
        );
    }

    /** Rattache des mouvements à leur bon. @param list<int> $movementIds */
    public function attach(int $id, array $movementIds): void
    {
        $ids = implode(',', array_map('intval', $movementIds));
        if ($ids !== '') {
            $this->db->execute("UPDATE stock_movements SET voucher_id = :v WHERE id IN ($ids)", ['v' => $id]);
        }
    }

    public function setSigned(int $id, string $file, string $name, string $mime, ?string $receivedBy, ?int $userId): void
    {
        $this->db->execute(
            'UPDATE stock_vouchers SET signed_file = :f, signed_name = :n, signed_mime = :m, received_by = :r, signed_at = NOW(), signed_by = :u WHERE id = :id',
            ['f' => $file, 'n' => $name, 'm' => $mime, 'r' => $receivedBy, 'u' => $userId, 'id' => $id]
        );
    }
}
