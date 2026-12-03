<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\DataTableRequest;

final class ActivityLogRepository extends Repository
{
    public const SORTABLE = [
        'created_at' => 'l.id',
        'user_name' => 'l.user_name',
        'entity_type' => 'l.entity_type',
        'action' => 'l.action',
    ];

    /** Valeur du filtre utilisateur désignant les entrées sans compte (tâche planifiée, échec de connexion). */
    public const NO_USER = 0;

    public function insert(array $entry): int
    {
        return $this->db->insert(
            'INSERT INTO activity_log (user_id, user_name, entity_type, entity_id, action, summary,
                                       before_data, after_data, ip_address, user_agent)
             VALUES (:user_id, :user_name, :entity_type, :entity_id, :action, :summary,
                     :before_data, :after_data, :ip, :ua)',
            [
                'user_id' => $entry['user_id'] ?? null,
                'user_name' => $entry['user_name'] ?? null,
                'entity_type' => $entry['entity_type'],
                'entity_id' => $entry['entity_id'] ?? null,
                'action' => $entry['action'],
                'summary' => isset($entry['summary']) ? mb_substr((string) $entry['summary'], 0, 255) : null,
                'before_data' => $entry['before_data'] ?? null,
                'after_data' => $entry['after_data'] ?? null,
                'ip' => $entry['ip'] ?? null,
                'ua' => isset($entry['user_agent']) ? mb_substr((string) $entry['user_agent'], 0, 255) : null,
            ]
        );
    }

    /**
     * Filtres communs à la liste et à la synthèse par utilisateur.
     *
     * @param list<string> $except filtres à ignorer
     * @return array{0: list<string>, 1: array<string, int|string>}
     */
    private function filterClauses(array $filters, array $except = []): array
    {
        $filters = array_diff_key($filters, array_flip($except));
        $where = [];
        $fp = [];
        if (isset($filters['user_id'])) {
            if ((int) $filters['user_id'] === self::NO_USER) {
                $where[] = 'l.user_id IS NULL';
            } else {
                $where[] = 'l.user_id = :f_user';
                $fp['f_user'] = (int) $filters['user_id'];
            }
        }
        if (!empty($filters['action'])) {
            $where[] = 'l.action = :f_action';
            $fp['f_action'] = (string) $filters['action'];
        }
        if (!empty($filters['entity_type'])) {
            $where[] = 'l.entity_type = :f_type';
            $fp['f_type'] = (string) $filters['entity_type'];
        }
        if (!empty($filters['entity_id'])) {
            $where[] = 'l.entity_id = :f_id';
            $fp['f_id'] = (int) $filters['entity_id'];
        }
        if (!empty($filters['from'])) {
            $where[] = 'l.created_at >= :f_from';
            $fp['f_from'] = $filters['from'] . ' 00:00:00';
        }
        if (!empty($filters['to'])) {
            $where[] = 'l.created_at <= :f_to';
            $fp['f_to'] = $filters['to'] . ' 23:59:59';
        }

        return [$where, $fp];
    }

    public function datatable(DataTableRequest $dt, array $filters): array
    {
        [$where, $fp] = $this->filterClauses($filters);

        return $this->paginate(
            $dt,
            'l.id, l.created_at, l.user_id, l.user_name, l.entity_type, l.entity_id, l.action, l.summary,
             l.before_data, l.after_data, l.ip_address, l.user_agent',
            'activity_log l',
            [],
            [],
            $where,
            $fp,
            ['l.user_name', 'l.summary', 'l.entity_type', 'l.action', 'l.ip_address'],
        );
    }

    /**
     * Synthèse « qui a fait quoi » : nombre d'actions et dernière activité par utilisateur,
     * avec les mêmes filtres que la liste (hors filtre utilisateur, pour comparer les comptes entre eux).
     */
    public function byUser(array $filters, int $limit = 12): array
    {
        [$where, $fp] = $this->filterClauses($filters, ['user_id']);
        $whereSql = implode(' AND ', $where ?: ['1=1']);

        return $this->db->fetchAll(
            "SELECT l.user_id, COALESCE(MAX(CONCAT(u.first_name, ' ', u.last_name)), MAX(l.user_name)) AS user_name,
                    MAX(u.role) AS role, MAX(u.email) AS email, COUNT(*) AS actions, MAX(l.created_at) AS last_at
               FROM activity_log l LEFT JOIN users u ON u.id = l.user_id
              WHERE $whereSql
              GROUP BY l.user_id
              ORDER BY actions DESC, last_at DESC
              LIMIT " . max(1, min(50, $limit)),
            $fp
        );
    }

    /** Comptes ayant au moins une entrée (liste du filtre « Utilisateur »). */
    public function actors(): array
    {
        return $this->db->fetchAll(
            "SELECT u.id, CONCAT(u.first_name, ' ', u.last_name) AS name
               FROM users u
              WHERE EXISTS (SELECT 1 FROM activity_log l WHERE l.user_id = u.id)
              ORDER BY u.last_name, u.first_name"
        );
    }

    /** Historique d'un élément (encart « Historique » d'une fiche). */
    public function forEntity(string $entityType, int $entityId, int $limit = 30): array
    {
        return $this->db->fetchAll(
            'SELECT l.id, l.created_at, l.user_name, l.action, l.summary, l.before_data, l.after_data
               FROM activity_log l
              WHERE l.entity_type = :type AND l.entity_id = :id
              ORDER BY l.id DESC LIMIT ' . max(1, $limit),
            ['type' => $entityType, 'id' => $entityId]
        );
    }

    /**
     * Nombre d'actions par jour depuis $since (AAAA-MM-JJ), connexions à part.
     *
     * @return list<array{day: string, kind: string, n: int|string}>
     */
    public function dailyCounts(string $since): array
    {
        return $this->db->fetchAll(
            "SELECT DATE(l.created_at) AS day, IF(l.action IN ('login', 'logout', 'login_failed'), 'session', 'change') AS kind, COUNT(*) AS n
               FROM activity_log l
              WHERE l.created_at >= :since
              GROUP BY day, kind",
            ['since' => $since . ' 00:00:00']
        );
    }

    public function countSince(string $since, ?string $action = null): int
    {
        $sql = 'SELECT COUNT(*) FROM activity_log l WHERE l.created_at >= :since';
        $params = ['since' => $since];
        if ($action !== null) {
            $sql .= ' AND l.action = :action';
            $params['action'] = $action;
        }

        return (int) $this->db->fetchValue($sql, $params);
    }
}
