<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\DataTableRequest;

final class CustomerRepository extends Repository
{
    public const SORTABLE = [
        'name' => 'c.name',
        'contact' => 'c.contact',
        'phone' => 'c.phone',
        'open_reservations' => 'open_reservations',
        'last_reservation' => 'last_reservation',
        'balance' => 'balance',
        'is_active' => 'c.is_active',
    ];

    /** Filtres : state (active | inactive). */
    public function datatable(DataTableRequest $dt, array $filters): array
    {
        $where = [];
        if (in_array($filters['state'] ?? null, ['active', 'inactive'], true)) {
            $where[] = 'c.is_active = ' . ($filters['state'] === 'active' ? 1 : 0);
        }

        return $this->paginate(
            $dt,
            "c.id, c.name, c.contact, c.phone, c.email, c.is_active,
             (SELECT COUNT(*) FROM reservations r WHERE r.customer_id = c.id AND r.status = 'open') AS open_reservations,
             (SELECT MAX(r.reserved_on) FROM reservations r WHERE r.customer_id = c.id) AS last_reservation,
             (SELECT COALESCE(SUM(r.total - r.paid_amount), 0) FROM reservations r WHERE r.customer_id = c.id AND r.status <> 'cancelled') AS balance",
            'customers c',
            [],
            [],
            $where,
            [],
            ['c.name', 'c.contact', 'c.phone', 'c.email'],
        );
    }

    /**
     * Compte d'un client, hors réservations annulées : commandé, facturé, payé, reste dû, factures échues non soldées.
     *
     * @return array{count: int, open: int, ordered: float, paid: float, balance: float, invoices: int, invoiced: float, late: int, late_amount: float}
     */
    public function account(int $id): array
    {
        $row = $this->db->fetchOne(
            "SELECT COUNT(*) AS n, COALESCE(SUM(r.status = 'open'), 0) AS open, COALESCE(SUM(r.total), 0) AS ordered, COALESCE(SUM(r.paid_amount), 0) AS paid,
                    COALESCE(SUM(r.total - r.paid_amount), 0) AS balance, COUNT(i.id) AS invoices, COALESCE(SUM(IF(i.id IS NULL, 0, r.total)), 0) AS invoiced,
                    COALESCE(SUM(i.due_on < CURDATE() AND r.total > r.paid_amount), 0) AS late,
                    COALESCE(SUM(IF(i.due_on < CURDATE(), r.total - r.paid_amount, 0)), 0) AS late_amount
               FROM reservations r LEFT JOIN invoices i ON i.reservation_id = r.id WHERE r.customer_id = :id AND r.status <> 'cancelled'",
            ['id' => $id]
        ) ?? [];

        return ['count' => (int) ($row['n'] ?? 0), 'open' => (int) ($row['open'] ?? 0), 'ordered' => (float) ($row['ordered'] ?? 0), 'paid' => (float) ($row['paid'] ?? 0),
            'balance' => (float) ($row['balance'] ?? 0), 'invoices' => (int) ($row['invoices'] ?? 0), 'invoiced' => (float) ($row['invoiced'] ?? 0),
            'late' => (int) ($row['late'] ?? 0), 'late_amount' => (float) ($row['late_amount'] ?? 0)];
    }

    /** Derniers versements d'un client, les plus récents d'abord. */
    public function payments(int $id, int $limit = 15): array
    {
        return $this->db->fetchAll(
            'SELECT y.paid_on, y.amount, y.currency, y.received, y.rate, y.method, y.reference, r.id AS reservation_id, r.reference AS reservation_reference, i.reference AS invoice_reference
               FROM reservation_payments y JOIN reservations r ON r.id = y.reservation_id LEFT JOIN invoices i ON i.reservation_id = r.id
              WHERE r.customer_id = :id ORDER BY y.paid_on DESC, y.id DESC LIMIT ' . max(1, $limit),
            ['id' => $id]
        );
    }

    public function find(int $id): ?array
    {
        return $this->db->fetchOne('SELECT id, name, contact, phone, email, address, notes, is_active FROM customers WHERE id = :id', ['id' => $id]);
    }

    /** Clients proposés à la saisie d'une réservation. */
    public function options(): array
    {
        return $this->db->fetchAll('SELECT id, name, phone FROM customers WHERE is_active = 1 ORDER BY name');
    }

    public function nameExists(string $name, ?int $exceptId = null): bool
    {
        return (bool) $this->db->fetchValue('SELECT 1 FROM customers WHERE name = :n AND id <> :id', ['n' => $name, 'id' => $exceptId ?? 0]);
    }

    public function search(string $term, int $limit = 6): array
    {
        [$sql, $params] = $this->searchClause(['c.name', 'c.contact', 'c.phone'], $term);

        return $this->db->fetchAll("SELECT c.id, c.name, c.phone, c.is_active FROM customers c WHERE $sql ORDER BY c.name LIMIT " . max(1, min(20, $limit)), $params);
    }

    public function create(array $data): int
    {
        return $this->db->insert(
            'INSERT INTO customers (name, contact, phone, email, address, notes, is_active) VALUES (:name, :contact, :phone, :email, :address, :notes, :is_active)',
            self::params($data)
        );
    }

    public function update(int $id, array $data): void
    {
        $this->db->execute(
            'UPDATE customers SET name = :name, contact = :contact, phone = :phone, email = :email, address = :address, notes = :notes, is_active = :is_active WHERE id = :id',
            self::params($data) + ['id' => $id]
        );
    }

    private static function params(array $data): array
    {
        return [
            'name' => $data['name'], 'contact' => $data['contact'] ?? null, 'phone' => $data['phone'] ?? null, 'email' => $data['email'] ?? null,
            'address' => $data['address'] ?? null, 'notes' => $data['notes'] ?? null, 'is_active' => !empty($data['is_active']) ? 1 : 0,
        ];
    }
}
