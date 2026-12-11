<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\DataTableRequest;
use App\Domain\Audit;

/**
 * Audit des mouvements de stock (lecture seule) : synthèse des contrôles, répartition par auteur, chronologie et
 * piste d'audit paginée. Filtres communs : from, to (date du mouvement), warehouse_id, user_id, type, check.
 */
final class AuditRepository extends Repository
{
    public const SORTABLE = [
        'moved_on' => 'm.moved_on',
        'created_at' => 'm.created_at',
        'delay' => 'delay',
        'reference' => 'm.reference',
        'type' => 'm.type',
        'product_name' => 'p.name',
        'warehouse_name' => 'w.name',
        'quantity' => 'm.quantity',
        'value' => 'value',
        'user_name' => 'u.last_name',
        'flag_count' => 'flag_count',
    ];

    private const FROM = 'stock_movements m
        JOIN products p ON p.id = m.product_id
        JOIN warehouses w ON w.id = m.warehouse_id
        LEFT JOIN warehouses tw ON tw.id = m.to_warehouse_id
        LEFT JOIN suppliers s ON s.id = m.supplier_id
        LEFT JOIN users u ON u.id = m.created_by
        LEFT JOIN stock_vouchers v ON v.id = m.voucher_id';

    /** Seuil « forte valeur » de la période : LARGE_FACTOR × valeur moyenne d'un mouvement (hors contrôle « check »). */
    public function largeThreshold(array $filters): float
    {
        [$where, $params] = $this->conditions($filters, false);
        $avg = (float) $this->db->fetchValue('SELECT COALESCE(AVG(' . Audit::VALUE_SQL . '), 0) FROM ' . self::FROM . ' WHERE ' . $where, $params);

        return round($avg * Audit::LARGE_FACTOR, 4);
    }

    /**
     * @return array{total: int, flagged: int, value: float, flagged_value: float, users: int, large_min: float,
     *               checks: array<string, array{count: int, value: float}>}
     */
    public function summary(array $filters): array
    {
        $min = $this->largeThreshold($filters);
        [$where, $params] = $this->conditions($filters, false);
        $value = Audit::VALUE_SQL;
        $cols = ['COUNT(*) AS total', "COALESCE(SUM($value), 0) AS value", 'COUNT(DISTINCT m.created_by) AS users',
            'COALESCE(SUM(' . Audit::anySql($min) . '), 0) AS flagged', 'COALESCE(SUM(IF(' . Audit::anySql($min) . ", $value, 0)), 0) AS flagged_value"];
        foreach (Audit::keys() as $k) {
            $c = Audit::condition($k, $min);
            $cols[] = "COALESCE(SUM($c), 0) AS n_$k";
            $cols[] = "COALESCE(SUM(IF($c, $value, 0)), 0) AS v_$k";
        }
        $row = $this->db->fetchOne('SELECT ' . implode(', ', $cols) . ' FROM ' . self::FROM . ' WHERE ' . $where, $params) ?? [];

        $checks = [];
        foreach (Audit::keys() as $k) {
            $checks[$k] = ['count' => (int) ($row["n_$k"] ?? 0), 'value' => round((float) ($row["v_$k"] ?? 0), 2)];
        }

        return [
            'total' => (int) ($row['total'] ?? 0), 'flagged' => (int) ($row['flagged'] ?? 0),
            'value' => round((float) ($row['value'] ?? 0), 2), 'flagged_value' => round((float) ($row['flagged_value'] ?? 0), 2),
            'users' => (int) ($row['users'] ?? 0), 'large_min' => $min, 'checks' => $checks,
        ];
    }

    /**
     * Par auteur : mouvements, signalés, valeur, contrôles de gravité haute. Trié par nombre de signalements.
     *
     * @return list<array{user_id: ?int, user_name: string, total: int, flagged: int, high: int, value: float}>
     */
    public function byUser(array $filters): array
    {
        $min = $this->largeThreshold($filters);
        [$where, $params] = $this->conditions($filters, false);
        $high = implode(' OR ', array_map(static fn (string $k): string => Audit::condition($k, $min),
            array_values(array_filter(Audit::keys(), static fn (string $k): bool => Audit::severity($k) === 'high'))));
        $rows = $this->db->fetchAll(
            'SELECT m.created_by AS user_id, CONCAT(u.first_name, \' \', u.last_name) AS user_name, u.role, COUNT(*) AS total,
                    SUM(' . Audit::anySql($min) . ") AS flagged, SUM($high) AS high, COALESCE(SUM(" . Audit::VALUE_SQL . '), 0) AS value
               FROM ' . self::FROM . ' WHERE ' . $where . '
              GROUP BY m.created_by, u.first_name, u.last_name, u.role
              ORDER BY flagged DESC, total DESC',
            $params
        );

        return array_map(static fn (array $r): array => [
            'user_id' => $r['user_id'] !== null ? (int) $r['user_id'] : null, 'user_name' => (string) ($r['user_name'] ?? ''),
            'role' => $r['role'], 'total' => (int) $r['total'], 'flagged' => (int) $r['flagged'], 'high' => (int) $r['high'],
            'value' => round((float) $r['value'], 2),
        ], $rows);
    }

    /**
     * Chronologie : mouvements et signalés par jour (ou par semaine au-delà de 92 jours).
     *
     * @return list<array{day: string, total: int, flagged: int}>
     */
    public function timeline(array $filters): array
    {
        $min = $this->largeThreshold($filters);
        [$where, $params] = $this->conditions($filters, false);
        $days = (int) ((strtotime((string) $filters['to']) - strtotime((string) $filters['from'])) / 86400) + 1;
        // Semaine : le lundi de la semaine du mouvement.
        $bucket = $days > 92 ? 'DATE_SUB(m.moved_on, INTERVAL WEEKDAY(m.moved_on) DAY)' : 'm.moved_on';

        return array_map(static fn (array $r): array => ['day' => (string) $r['day'], 'total' => (int) $r['total'], 'flagged' => (int) $r['flagged']],
            $this->db->fetchAll(
                "SELECT $bucket AS day, COUNT(*) AS total, SUM(" . Audit::anySql($min) . ') AS flagged
                   FROM ' . self::FROM . ' WHERE ' . $where . " GROUP BY $bucket ORDER BY day",
                $params
            ));
    }

    /** Piste d'audit : un mouvement par ligne, avec sa valeur, son délai de saisie et ses signalements. */
    public function datatable(DataTableRequest $dt, array $filters): array
    {
        $min = $this->largeThreshold($filters);
        [$where, $params] = $this->conditions($filters, true, $min);

        return $this->paginate($dt, self::select($min), self::FROM, [], [], [$where], $params,
            ['m.reference', 'v.reference', 'p.sku', 'p.name', 'm.document', 'm.notes', 's.name', 'u.last_name', 'u.first_name']);
    }

    /** Un mouvement et ses signalements, calculés avec le seuil de la période donnée. */
    public function find(int $id, array $filters): ?array
    {
        $min = $this->largeThreshold($filters);

        return $this->db->fetchOne('SELECT ' . self::select($min) . ', m.notes, v.signed_name, v.received_by, v.signed_at AS proof_at
            FROM ' . self::FROM . ' WHERE m.id = :id', ['id' => $id]);
    }

    /** Autres mouvements du même bon de stock, pour voir la saisie complète. */
    public function siblings(int $voucherId, int $exceptId): array
    {
        return $this->db->fetchAll(
            'SELECT m.id, m.reference, m.quantity, m.type, p.sku, p.name AS product_name, p.unit, ' . Audit::VALUE_SQL . ' AS value
               FROM stock_movements m JOIN products p ON p.id = m.product_id
              WHERE m.voucher_id = :v AND m.id <> :id ORDER BY m.id LIMIT 50',
            ['v' => $voucherId, 'id' => $exceptId]
        );
    }

    /** Auteurs ayant saisi au moins un mouvement (filtre). */
    public function authors(): array
    {
        return $this->db->fetchAll(
            'SELECT DISTINCT u.id, CONCAT(u.first_name, \' \', u.last_name) AS name FROM stock_movements m JOIN users u ON u.id = m.created_by ORDER BY name'
        );
    }

    private static function select(float $min): string
    {
        return "m.id, m.reference, m.type, m.state, m.reason, m.product_id, m.warehouse_id, m.quantity, m.unit_cost, m.balance_after,
            m.moved_on, m.created_at, DATEDIFF(DATE(m.created_at), m.moved_on) AS delay, m.document, m.voucher_id,
            v.reference AS voucher_reference, (v.signed_file IS NOT NULL) AS has_proof,
            p.sku, p.name AS product_name, p.unit, w.name AS warehouse_name, tw.name AS to_warehouse_name, s.name AS supplier_name,
            m.created_by AS user_id, CONCAT(u.first_name, ' ', u.last_name) AS user_name,
            ROUND(" . Audit::VALUE_SQL . ', 2) AS value, ' . Audit::flagsSql($min) . ' AS flags,
            (' . implode(' + ', array_map(static fn (string $k): string => Audit::condition($k, $min), Audit::keys())) . ') AS flag_count';
    }

    /**
     * Conditions communes. $withCheck : applique aussi le filtre « check » (un contrôle, « any » ou « clean »).
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function conditions(array $filters, bool $withCheck, float $min = 0.0): array
    {
        $where = ['m.moved_on BETWEEN :f_from AND :f_to'];
        $params = ['f_from' => $filters['from'], 'f_to' => $filters['to']];
        if (!empty($filters['warehouse_id'])) {
            $where[] = '(m.warehouse_id = :f_w1 OR m.to_warehouse_id = :f_w2)';
            $params['f_w1'] = $params['f_w2'] = (int) $filters['warehouse_id'];
        }
        if (!empty($filters['user_id'])) {
            $where[] = 'm.created_by = :f_user';
            $params['f_user'] = (int) $filters['user_id'];
        }
        if (!empty($filters['type'])) {
            $where[] = 'm.type = :f_type';
            $params['f_type'] = $filters['type'];
        }
        $check = $withCheck ? ($filters['check'] ?? null) : null;
        if ($check === 'any') {
            $where[] = Audit::anySql($min);
        } elseif ($check === 'clean') {
            $where[] = 'NOT ' . Audit::anySql($min);
        } elseif ($check !== null && isset(Audit::CHECKS[$check])) {
            $where[] = Audit::condition($check, $min);
        }

        return [implode(' AND ', $where), $params];
    }
}
