<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\DataTableRequest;

final class UserRepository extends Repository
{
    public const SORTABLE = [
        'name' => 'u.last_name',
        'username' => 'u.username',
        'email' => 'u.email',
        'role' => 'u.role',
        'is_active' => 'u.is_active',
        'last_login_at' => 'u.last_login_at',
    ];

    /** Filtres : role, state (active | inactive | locked). */
    public function datatable(DataTableRequest $dt, array $filters): array
    {
        $where = [];
        $params = [];
        if (!empty($filters['role'])) {
            $where[] = 'u.role = :role';
            $params['role'] = $filters['role'];
        }
        $state = [
            'active' => 'u.is_active = 1',
            'inactive' => 'u.is_active = 0',
            'locked' => 'u.locked_until IS NOT NULL AND u.locked_until > NOW()',
        ][$filters['state'] ?? ''] ?? null;
        if ($state !== null) {
            $where[] = $state;
        }

        return $this->paginate(
            $dt,
            "u.id, u.username, u.email, u.first_name, u.last_name, CONCAT(u.first_name, ' ', u.last_name) AS name, u.role,
             u.is_active, u.last_login_at, (u.locked_until IS NOT NULL AND u.locked_until > NOW()) AS is_locked",
            'users u',
            [],
            [],
            $where,
            $params,
            ['u.username', 'u.email', 'u.first_name', 'u.last_name'],
        );
    }

    public function find(int $id): ?array
    {
        return $this->db->fetchOne(
            'SELECT u.id, u.username, u.email, u.first_name, u.last_name, u.role, u.locale, u.is_active, u.last_login_at
               FROM users u WHERE u.id = :id',
            ['id' => $id]
        );
    }

    /** Recherche rapide (Ctrl + K) : nom, prénom ou e-mail. */
    public function search(string $term, int $limit = 6): array
    {
        [$sql, $params] = $this->searchClause(['u.username', 'u.email', 'u.first_name', 'u.last_name', "CONCAT(u.first_name, ' ', u.last_name)"], $term);

        return $this->db->fetchAll(
            "SELECT u.id, CONCAT(u.first_name, ' ', u.last_name) AS name, u.username, u.email, u.role, u.is_active
               FROM users u WHERE $sql ORDER BY u.last_name, u.first_name LIMIT " . max(1, min(20, $limit)),
            $params
        );
    }

    /** @return array{active: int, inactive: int, locked: int} */
    public function counts(): array
    {
        $row = $this->db->fetchOne(
            'SELECT COALESCE(SUM(is_active = 1), 0) AS active, COALESCE(SUM(is_active = 0), 0) AS inactive,
                    COALESCE(SUM(locked_until IS NOT NULL AND locked_until > NOW()), 0) AS locked
               FROM users'
        ) ?? [];

        return ['active' => (int) ($row['active'] ?? 0), 'inactive' => (int) ($row['inactive'] ?? 0), 'locked' => (int) ($row['locked'] ?? 0)];
    }

    public function emailExists(string $email, ?int $exceptId = null): bool
    {
        return (bool) $this->db->fetchValue(
            'SELECT 1 FROM users WHERE email = :email AND id <> :id',
            ['email' => mb_strtolower($email), 'id' => $exceptId ?? 0]
        );
    }

    public function usernameExists(string $username, ?int $exceptId = null): bool
    {
        return (bool) $this->db->fetchValue(
            'SELECT 1 FROM users WHERE username = :username AND id <> :id',
            ['username' => mb_strtolower($username), 'id' => $exceptId ?? 0]
        );
    }

    public function create(array $data, string $passwordHash): int
    {
        return $this->db->insert(
            'INSERT INTO users (username, email, password_hash, first_name, last_name, role, locale, is_active)
             VALUES (:username, :email, :hash, :first_name, :last_name, :role, :locale, :is_active)',
            self::params($data) + ['hash' => $passwordHash]
        );
    }

    public function update(int $id, array $data): void
    {
        $this->db->execute(
            'UPDATE users SET username = :username, email = :email, first_name = :first_name, last_name = :last_name, role = :role,
                    locale = :locale, is_active = :is_active
              WHERE id = :id',
            self::params($data) + ['id' => $id]
        );
    }

    public function updatePassword(int $id, string $hash): void
    {
        $this->db->execute(
            'UPDATE users SET password_hash = :hash, failed_logins = 0, locked_until = NULL WHERE id = :id',
            ['hash' => $hash, 'id' => $id]
        );
    }

    private static function params(array $data): array
    {
        return [
            'username' => ($data['username'] ?? null) !== null && $data['username'] !== '' ? mb_strtolower((string) $data['username']) : null,
            'email' => ($data['email'] ?? null) !== null && $data['email'] !== '' ? mb_strtolower((string) $data['email']) : null,
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'],
            'role' => $data['role'],
            'locale' => $data['locale'] ?? 'fr',
            'is_active' => !empty($data['is_active']) ? 1 : 0,
        ];
    }
}
