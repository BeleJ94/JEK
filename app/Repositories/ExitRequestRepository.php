<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Security\SiteScope;

/** Demandes d'entrée hors achat et de sortie hors vente (stock_requests) : le dépôt demande, la Direction décide. */
final class ExitRequestRepository
{
    public const PENDING = 'pending';

    public function __construct(private readonly Database $db, private readonly SiteScope $scope)
    {
    }

    /**
     * Demandes des dépôts affichés, avec leurs lignes ; stock : ce qui peut sortir aujourd'hui (bon état non réservé, ou mauvais état) ; pour une entrée, le stock de l'état concerné.
     *
     * @return list<array>
     */
    public function all(bool $pending, int $limit = 200): array
    {
        $rows = $this->db->fetchAll(
            "SELECT q.*, w.name AS warehouse_name, v.reference AS voucher_reference,
                    CONCAT(c.first_name, ' ', c.last_name) AS creator, CONCAT(d.first_name, ' ', d.last_name) AS decider
               FROM stock_requests q JOIN warehouses w ON w.id = q.warehouse_id
               LEFT JOIN stock_vouchers v ON v.id = q.voucher_id
               LEFT JOIN users c ON c.id = q.created_by LEFT JOIN users d ON d.id = q.decided_by
              WHERE " . $this->scope->sql('q.warehouse_id') . ' AND q.status ' . ($pending ? '=' : '<>') . " 'pending'
              ORDER BY q.id " . ($pending ? 'ASC' : 'DESC') . ' LIMIT ' . $limit
        );
        if ($rows === []) {
            return [];
        }
        $lines = [];
        foreach ($this->db->fetchAll(
            "SELECT l.request_id, l.product_id, l.quantity, p.sku, p.name AS product_name, p.unit,
                    COALESCE(IF(q.state = 'bad', s.bad_quantity, s.quantity - IF(q.type = 'out', s.reserved_quantity, 0)), 0) AS stock
               FROM stock_request_lines l JOIN stock_requests q ON q.id = l.request_id JOIN products p ON p.id = l.product_id
               LEFT JOIN stock_levels s ON s.product_id = l.product_id AND s.warehouse_id = q.warehouse_id
              WHERE l.request_id IN (" . implode(',', array_map(static fn (array $r): int => (int) $r['id'], $rows)) . ') ORDER BY l.id'
        ) as $line) {
            $lines[(int) $line['request_id']][] = $line;
        }

        return array_map(static fn (array $r): array => $r + ['lines' => $lines[(int) $r['id']] ?? []], $rows);
    }

    public function pendingCount(): int
    {
        return (int) $this->db->fetchValue("SELECT COUNT(*) FROM stock_requests q WHERE q.status = 'pending' AND " . $this->scope->sql('q.warehouse_id'));
    }

    /** Demande verrouillée ; hors des dépôts autorisés : introuvable. */
    public function lock(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM stock_requests WHERE id = :id AND ' . $this->scope->allowedSql('warehouse_id') . ' FOR UPDATE', ['id' => $id]);
    }

    /** @return array<int, float> article => quantité */
    public function lines(int $id): array
    {
        return array_map('floatval', array_column($this->db->fetchAll('SELECT product_id, quantity FROM stock_request_lines WHERE request_id = :id ORDER BY id', ['id' => $id]), 'quantity', 'product_id'));
    }

    /** @param array<int, float> $lines article => quantité */
    public function insert(array $q, array $lines): int
    {
        $id = $this->db->insert(
            'INSERT INTO stock_requests (reference, type, state, reason, warehouse_id, document, notes, created_by) VALUES (:reference, :type, :state, :reason, :warehouse_id, :document, :notes, :created_by)',
            $q
        );
        foreach ($lines as $productId => $quantity) {
            $this->db->execute('INSERT INTO stock_request_lines (request_id, product_id, quantity) VALUES (:r, :p, :q)', ['r' => $id, 'p' => $productId, 'q' => $quantity]);
        }

        return $id;
    }

    public function decide(int $id, string $status, ?int $userId, ?string $note, ?int $voucherId): void
    {
        $this->db->execute('UPDATE stock_requests SET status = :s, decided_by = :u, decided_at = NOW(), decision_note = :n, voucher_id = :v WHERE id = :id',
            ['s' => $status, 'u' => $userId, 'n' => $note, 'v' => $voucherId, 'id' => $id]);
    }
}
