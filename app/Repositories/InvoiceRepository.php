<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\DataTableRequest;

/**
 * Factures clients. Une facture est créée depuis une réservation : ses lignes, ses totaux et ses paiements sont ceux
 * de la réservation (ReservationRepository) ; elle y ajoute son numéro, sa date et son échéance.
 */
final class InvoiceRepository extends Repository
{
    public const SORTABLE = [
        'reference' => 'i.reference',
        'invoiced_on' => 'i.invoiced_on',
        'customer_name' => 'c.name',
        'reservation_reference' => 'r.reference',
        'total' => 'r.total',
        'paid_amount' => 'r.paid_amount',
        'balance' => 'balance',
        'due_on' => 'i.due_on',
        'paid_on' => 'r.paid_on',
    ];

    private const SELECT = "i.id, i.reference, i.reservation_id, i.invoiced_on, i.due_on, i.created_at, r.reference AS reservation_reference, r.status, r.total, r.paid_amount,
        r.total - r.paid_amount AS balance, r.paid_on, c.name AS customer_name, c.phone AS customer_phone, CONCAT(u.first_name, ' ', u.last_name) AS user_name";

    private const FROM = 'invoices i
        JOIN reservations r ON r.id = i.reservation_id
        JOIN customers c ON c.id = r.customer_id
        LEFT JOIN users u ON u.id = i.created_by';

    /** Filtres : payment (paid | unpaid), customer_id, from, to (date de facture), paid_from, paid_to (date d'un paiement). */
    public function datatable(DataTableRequest $dt, array $filters): array
    {
        [$where, $params] = self::conditions($filters);

        return $this->paginate($dt, self::SELECT, self::FROM, [], [], $where, $params, ['i.reference', 'r.reference', 'c.name']);
    }

    /**
     * Totaux des factures correspondant aux filtres, sans celles des réservations annulées.
     *
     * @return array{count: int, amount: float, paid_amount: float, balance: float, unpaid: int}
     */
    public function totals(array $filters): array
    {
        [$where, $params] = self::conditions($filters);
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS n, COALESCE(SUM(r.total), 0) AS amount, COALESCE(SUM(r.paid_amount), 0) AS paid_amount,
                    COALESCE(SUM(r.total - r.paid_amount), 0) AS balance, COALESCE(SUM(r.paid_on IS NULL), 0) AS unpaid
               FROM ' . self::FROM . " WHERE r.status <> 'cancelled' AND " . implode(' AND ', $where ?: ['1=1']),
            $params
        ) ?? [];

        return ['count' => (int) ($row['n'] ?? 0), 'amount' => (float) ($row['amount'] ?? 0), 'paid_amount' => (float) ($row['paid_amount'] ?? 0),
            'balance' => (float) ($row['balance'] ?? 0), 'unpaid' => (int) ($row['unpaid'] ?? 0)];
    }

    /** @return array{0: list<string>, 1: array<string, mixed>} */
    private static function conditions(array $filters): array
    {
        $where = [];
        $params = [];
        if (!empty($filters['customer_id'])) {
            $where[] = 'r.customer_id = :f_customer';
            $params['f_customer'] = $filters['customer_id'];
        }
        if (in_array($filters['payment'] ?? null, ['paid', 'unpaid'], true)) {
            $where[] = 'r.paid_on IS ' . ($filters['payment'] === 'paid' ? 'NOT NULL' : 'NULL');
        }
        if (!empty($filters['from'])) {
            $where[] = 'i.invoiced_on >= :f_from';
            $params['f_from'] = $filters['from'];
        }
        if (!empty($filters['to'])) {
            $where[] = 'i.invoiced_on <= :f_to';
            $params['f_to'] = $filters['to'];
        }
        // Factures ayant reçu au moins un paiement dans l'intervalle (tableau de bord : clic sur « Encaissé »).
        if (!empty($filters['paid_from']) || !empty($filters['paid_to'])) {
            $where[] = 'EXISTS (SELECT 1 FROM reservation_payments p WHERE p.reservation_id = r.id AND p.paid_on BETWEEN :f_paid_from AND :f_paid_to)';
            $params['f_paid_from'] = $filters['paid_from'] ?? '1000-01-01';
            $params['f_paid_to'] = $filters['paid_to'] ?? '9999-12-31';
        }

        return [$where, $params];
    }

    public function find(int $id): ?array
    {
        return $this->db->fetchOne('SELECT ' . self::SELECT . ' FROM ' . self::FROM . ' WHERE i.id = :id', ['id' => $id]);
    }

    public function existsFor(int $reservationId): bool
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM invoices WHERE reservation_id = :id', ['id' => $reservationId]) > 0;
    }

    /** Prochain numéro de l'année, sans trou : FAC-AAAA-0001. À appeler sous le verrou de numérotation. */
    public function nextReference(string $day): string
    {
        $prefix = 'FAC-' . date('Y', (int) strtotime($day)) . '-';
        $last = (int) $this->db->fetchValue('SELECT COALESCE(MAX(CAST(SUBSTRING(reference, 10) AS UNSIGNED)), 0) FROM invoices WHERE reference LIKE :p', ['p' => $prefix . '%']);

        return $prefix . sprintf('%04d', $last + 1);
    }

    public function insert(string $reference, int $reservationId, string $invoicedOn, ?string $dueOn, ?int $userId): int
    {
        return $this->db->insert(
            'INSERT INTO invoices (reference, reservation_id, invoiced_on, due_on, created_by) VALUES (:ref, :r, :d, :due, :u)',
            ['ref' => $reference, 'r' => $reservationId, 'd' => $invoicedOn, 'due' => $dueOn, 'u' => $userId]
        );
    }
}
