<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Domain\Reservation;
use App\Security\SiteScope;

/** Retours clients constatés par le dépôt (return_requests) : l'avoir et l'entrée en stock attendent l'accord. */
final class ReturnRequestRepository
{
    public const PENDING = 'pending';

    public function __construct(private readonly Database $db, private readonly SiteScope $scope)
    {
    }

    /** Retours en attente, ou les derniers traités, des dépôts affichés. @return list<array> */
    public function all(bool $pending, int $limit = 200): array
    {
        return $this->fetch($this->scope->sql('r.warehouse_id') . ' AND q.status ' . ($pending ? '=' : '<>') . " 'pending'", [], 'q.id ' . ($pending ? 'ASC' : 'DESC') . ' LIMIT ' . $limit);
    }

    /** @return list<array> retours d'une réservation, dans l'ordre */
    public function forReservation(int $reservationId): array
    {
        return $this->fetch('q.reservation_id = :r', ['r' => $reservationId], 'q.id');
    }

    /** Chaque retour avec ses lignes ; amount : montant de l'avoir, tel qu'il serait calculé aujourd'hui. */
    private function fetch(string $where, array $params, string $order): array
    {
        $rows = $this->db->fetchAll(
            "SELECT q.*, r.reference AS reservation_reference, k.name AS customer_name, w.name AS warehouse_name, n.reference AS credit_reference, n.amount AS credit_amount,
                    CONCAT(c.first_name, ' ', c.last_name) AS creator, CONCAT(d.first_name, ' ', d.last_name) AS decider
               FROM return_requests q JOIN reservations r ON r.id = q.reservation_id JOIN customers k ON k.id = r.customer_id JOIN warehouses w ON w.id = r.warehouse_id
               LEFT JOIN credit_notes n ON n.id = q.credit_note_id
               LEFT JOIN users c ON c.id = q.created_by LEFT JOIN users d ON d.id = q.decided_by
              WHERE $where ORDER BY $order",
            $params
        );
        if ($rows === []) {
            return [];
        }
        $lines = [];
        foreach ($this->db->fetchAll(
            'SELECT x.request_id, x.line_id, x.quantity, p.sku, p.name AS product_name, p.unit, l.unit_price, l.discount, l.tax_rate,
                    l.quantity - l.returned_quantity AS billed, l.delivered_quantity - l.returned_quantity AS returnable
               FROM return_request_lines x JOIN reservation_lines l ON l.id = x.line_id JOIN products p ON p.id = l.product_id
              WHERE x.request_id IN (' . implode(',', array_map(static fn (array $r): int => (int) $r['id'], $rows)) . ') ORDER BY x.id'
        ) as $line) {
            $lines[(int) $line['request_id']][] = $line;
        }

        return array_map(static function (array $r) use ($lines): array {
            $own = $lines[(int) $r['id']] ?? [];

            return $r + ['lines' => $own, 'amount' => $r['status'] === self::PENDING
                ? round(array_sum(array_map(static fn (array $l): float => Reservation::creditAmount($l, (float) $l['quantity']), $own)), 2)
                : (float) ($r['credit_amount'] ?? 0)];
        }, $rows);
    }

    public function pendingCount(): int
    {
        return (int) $this->db->fetchValue("SELECT COUNT(*) FROM return_requests q JOIN reservations r ON r.id = q.reservation_id WHERE q.status = 'pending' AND " . $this->scope->sql('r.warehouse_id'));
    }

    /** Retour verrouillé ; hors des dépôts autorisés : introuvable. */
    public function lock(int $id): ?array
    {
        return $this->db->fetchOne('SELECT q.* FROM return_requests q JOIN reservations r ON r.id = q.reservation_id WHERE q.id = :id AND ' . $this->scope->allowedSql('r.warehouse_id') . ' FOR UPDATE', ['id' => $id]);
    }

    /** @return array<int, float> ligne de réservation => quantité */
    public function lines(int $id): array
    {
        return array_map('floatval', array_column($this->db->fetchAll('SELECT line_id, quantity FROM return_request_lines WHERE request_id = :id ORDER BY id', ['id' => $id]), 'quantity', 'line_id'));
    }

    /** Quantités déjà déclarées, en attente d'accord. @return array<int, float> ligne de réservation => quantité */
    public function pendingLines(int $reservationId): array
    {
        return array_map('floatval', array_column($this->db->fetchAll(
            "SELECT x.line_id, SUM(x.quantity) AS quantity FROM return_request_lines x JOIN return_requests q ON q.id = x.request_id
              WHERE q.reservation_id = :r AND q.status = 'pending' GROUP BY x.line_id",
            ['r' => $reservationId]
        ), 'quantity', 'line_id'));
    }

    /** @param array<int, float> $lines ligne de réservation => quantité */
    public function insert(array $q, array $lines): int
    {
        $id = $this->db->insert('INSERT INTO return_requests (reference, reservation_id, state, reason, returned_on, created_by) VALUES (:reference, :reservation_id, :state, :reason, :returned_on, :created_by)', $q);
        foreach ($lines as $lineId => $quantity) {
            $this->db->execute('INSERT INTO return_request_lines (request_id, line_id, quantity) VALUES (:r, :l, :q)', ['r' => $id, 'l' => $lineId, 'q' => $quantity]);
        }

        return $id;
    }

    public function decide(int $id, string $status, ?int $userId, ?string $note, ?int $creditNoteId): void
    {
        $this->db->execute('UPDATE return_requests SET status = :s, decided_by = :u, decided_at = NOW(), decision_note = :n, credit_note_id = :c WHERE id = :id',
            ['s' => $status, 'u' => $userId, 'n' => $note, 'c' => $creditNoteId, 'id' => $id]);
    }
}
