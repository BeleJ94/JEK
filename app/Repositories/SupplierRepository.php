<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\DataTableRequest;

final class SupplierRepository extends Repository
{
    public const SORTABLE = [
        'name' => 's.name',
        'contact' => 's.contact',
        'phone' => 's.phone',
        'entries' => 'entries',
        'last_entry' => 'last_entry',
        'due' => 'due',
        'is_active' => 's.is_active',
    ];

    /** Filtres : state (active | inactive). */
    /** $dueScope : restriction de sites sur o.warehouse_id pour la colonne « due » (valeur reçue non payée). */
    public function datatable(DataTableRequest $dt, array $filters, string $dueScope = '1=1'): array
    {
        $where = [];
        if (in_array($filters['state'] ?? null, ['active', 'inactive'], true)) {
            $where[] = 's.is_active = ' . ($filters['state'] === 'active' ? 1 : 0);
        }

        return $this->paginate(
            $dt,
            "s.id, s.name, s.contact, s.phone, s.email, s.is_active,
             (SELECT COUNT(*) FROM stock_movements m WHERE m.supplier_id = s.id) AS entries,
             (SELECT MAX(m.moved_on) FROM stock_movements m WHERE m.supplier_id = s.id) AS last_entry,
             (SELECT COALESCE(SUM(o.received_value - o.paid_amount), 0) FROM purchase_orders o WHERE o.supplier_id = s.id AND o.status <> 'cancelled' AND $dueScope) AS due",
            'suppliers s',
            [],
            [],
            $where,
            [],
            ['s.name', 's.contact', 's.phone', 's.email'],
        );
    }

    public function find(int $id): ?array
    {
        return $this->db->fetchOne('SELECT id, name, contact, phone, email, address, notes, is_active FROM suppliers WHERE id = :id', ['id' => $id]);
    }

    /** Fournisseurs proposés à la saisie d'une entrée. */
    public function options(): array
    {
        return $this->db->fetchAll('SELECT id, name FROM suppliers WHERE is_active = 1 ORDER BY name');
    }

    public function nameExists(string $name, ?int $exceptId = null): bool
    {
        return (bool) $this->db->fetchValue('SELECT 1 FROM suppliers WHERE name = :n AND id <> :id', ['n' => $name, 'id' => $exceptId ?? 0]);
    }

    public function search(string $term, int $limit = 6): array
    {
        [$sql, $params] = $this->searchClause(['s.name', 's.contact', 's.phone'], $term);

        return $this->db->fetchAll("SELECT s.id, s.name, s.phone, s.is_active FROM suppliers s WHERE $sql ORDER BY s.name LIMIT " . max(1, min(20, $limit)), $params);
    }

    public function create(array $data): int
    {
        return $this->db->insert(
            'INSERT INTO suppliers (name, contact, phone, email, address, notes, is_active) VALUES (:name, :contact, :phone, :email, :address, :notes, :is_active)',
            self::params($data)
        );
    }

    public function update(int $id, array $data): void
    {
        $this->db->execute(
            'UPDATE suppliers SET name = :name, contact = :contact, phone = :phone, email = :email, address = :address, notes = :notes, is_active = :is_active WHERE id = :id',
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
