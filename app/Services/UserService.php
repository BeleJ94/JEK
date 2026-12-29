<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Domain\Role;
use App\Repositories\ReferenceRepository;
use App\Repositories\UserRepository;
use App\Security\Auth;

final class UserService
{
    public const MIN_PASSWORD = 10;

    public function __construct(
        private readonly Database $db,
        private readonly UserRepository $users,
        private readonly ActivityLogger $logger,
        private readonly Auth $auth,
        private readonly ReferenceRepository $reference,
    ) {
    }

    private static function rules(bool $passwordRequired): array
    {
        return [
            'username' => 'string|max:60',
            'email' => 'email|max:190',
            'first_name' => 'required|string|max:80',
            'last_name' => 'required|string|max:80',
            'role' => 'required|in:' . implode(',', Role::values()),
            'locale' => 'required|in:fr,en',
            'is_active' => 'bool',
            'password' => ($passwordRequired ? 'required|' : '') . 'string|min:' . self::MIN_PASSWORD . '|max:200',
        ];
    }

    public function create(array $input): int
    {
        $data = $this->prepare($input, null);

        return $this->db->transaction(function () use ($data): int {
            $id = $this->users->create($data, password_hash((string) $data['password'], PASSWORD_DEFAULT));
            $this->users->setSites($id, $data['sites']);
            $this->users->setAccounts($id, $data['accounts']);
            $this->users->setWarehouses($id, $data['warehouses']);
            unset($data['password']);
            $this->logger->log('create', 'user', $id, null, $data, (string) ($data['username'] ?? $data['email']));

            return $id;
        });
    }

    public function update(int $id, array $input): void
    {
        $data = $this->prepare($input, $id);
        if ($id === $this->auth->user()?->id && (!$data['is_active'] || $data['role'] !== Role::Admin->value)) {
            // Empêche un administrateur de se retirer ses propres droits par erreur.
            throw Validator::fail('role', 'self_lockout');
        }
        $this->db->transaction(function () use ($id, $data): void {
            $before = $this->users->find($id) ?? throw HttpException::notFound();
            $before['sites'] = $this->users->siteIds($id);
            $before['accounts'] = $this->users->accountIds($id);
            $before['warehouses'] = $this->users->warehouseIds($id);
            $this->users->update($id, $data);
            $this->users->setSites($id, $data['sites']);
            $this->users->setAccounts($id, $data['accounts']);
            $this->users->setWarehouses($id, $data['warehouses']);
            if ($data['password'] !== null) {
                $this->users->updatePassword($id, password_hash($data['password'], PASSWORD_DEFAULT));
            }
            $after = $data;
            $after['password'] = $data['password'] !== null ? 'changed' : null;
            unset($before['last_login_at']);
            $this->logger->log('update', 'user', $id, $before + ['password' => null], $after, (string) ($data['username'] ?? $data['email']));
        });
    }

    private function prepare(array $input, ?int $id): array
    {
        $data = Validator::validate($input, self::rules($id === null));
        $data['email'] = ($data['email'] ?? '') !== '' ? mb_strtolower((string) $data['email']) : null;
        $data['username'] = ($data['username'] ?? '') !== '' ? mb_strtolower(trim((string) $data['username'])) : null;
        // Nom d'utilisateur : lettres, chiffres, point, tiret, souligné ; 3 caractères au moins ; jamais d'« @ » (réservé à l'e-mail).
        if ($data['username'] !== null && preg_match('/^[a-z0-9][a-z0-9._-]{2,59}$/', $data['username']) !== 1) {
            throw Validator::fail('username', 'username');
        }
        if ($data['username'] === null && $data['email'] === null) {
            throw Validator::fail('username', 'login_required');
        }
        if ($data['username'] !== null && $this->users->usernameExists($data['username'], $id)) {
            throw Validator::fail('username', 'unique');
        }
        if ($data['email'] !== null && $this->users->emailExists($data['email'], $id)) {
            throw Validator::fail('email', 'unique');
        }
        $data['sites'] = $this->sites($input['sites'] ?? [], $data['role']);
        $data['accounts'] = $this->accounts($input['accounts'] ?? [], $data['role'], $data['sites']);
        $data['warehouses'] = $this->warehouses($input['warehouses'] ?? [], $data['role'], $data['sites']);

        return $data;
    }

    /**
     * Caisses tenues : comptes existants, sur les sites de l'utilisateur s'il en a. Rien pour la Direction et l'Audit
     * (ils voient tout), ni pour le Magasinier (il n'a pas accès à la trésorerie ; il a des dépôts).
     * Un Financier en a au moins une ; pour un autre rôle, aucune caisse cochée = tous les comptes de ses sites.
     *
     * @param list<int> $sites
     * @return list<int>
     */
    private function accounts(mixed $input, string $role, array $sites): array
    {
        if (in_array($role, [Role::Admin->value, Role::Audit->value, Role::Clerk->value], true)) {
            return [];
        }
        $input = is_array($input) ? $input : [];

        if ($role === Role::Finance->value && $input === []) {
            throw ValidationException::withMessage('accounts', t('users.error_account_required'));
        }

        return $this->ofSites($input, array_column($this->users->treasuryAccounts(), 'site_id', 'id'), $sites, 'accounts', t('users.error_account_site'));
    }

    /**
     * Dépôts du Magasinier, sur ses sites s'il en a ; rien pour les autres rôles. Aucun dépôt coché = tous ceux de ses sites.
     *
     * @param list<int> $sites
     * @return list<int>
     */
    private function warehouses(mixed $input, string $role, array $sites): array
    {
        if ($role !== Role::Clerk->value || !is_array($input)) {
            return [];
        }

        return $this->ofSites($input, array_column($this->reference->warehouses(), 'site_id', 'id'), $sites, 'warehouses', t('users.error_warehouse_site'));
    }

    /**
     * Identifiants connus et situés sur les sites retenus (aucun site = tous).
     *
     * @param array<int, int|string> $known identifiant => site
     * @param list<int> $sites
     * @return list<int>
     */
    private function ofSites(array $input, array $known, array $sites, string $field, string $siteError): array
    {
        $ids = [];
        foreach ($input as $value) {
            $id = is_scalar($value) ? (int) $value : 0;
            if (!isset($known[$id])) {
                throw Validator::fail($field, 'in');
            }
            if ($sites !== [] && !in_array((int) $known[$id], $sites, true)) {
                throw ValidationException::withMessage($field, $siteError);
            }
            $ids[$id] = $id;
        }
        sort($ids);

        return array_values($ids);
    }

    /**
     * Sites affectés : identifiants de sites existants. La Direction et l'Audit voient toujours tous les sites : rien
     * n'est enregistré pour eux. Aucun site coché = tous les sites.
     *
     * @return list<int>
     */
    private function sites(mixed $input, string $role): array
    {
        if (in_array($role, [Role::Admin->value, Role::Audit->value], true) || !is_array($input)) {
            return [];
        }
        $known = array_map('intval', array_column($this->reference->sites(), 'id'));
        $ids = [];
        foreach ($input as $value) {
            $id = is_scalar($value) ? (int) $value : 0;
            if (!in_array($id, $known, true)) {
                throw Validator::fail('sites', 'in');
            }
            $ids[$id] = $id;
        }
        sort($ids);

        return array_values($ids);
    }

    /** L'utilisateur connecté change son propre mot de passe : l'actuel est exigé. */
    public function changeOwnPassword(int $id, string $current, string $new, string $confirm): void
    {
        $hash = (string) $this->db->fetchValue('SELECT password_hash FROM users WHERE id = :id', ['id' => $id]);
        if ($hash === '' || !password_verify($current, $hash)) {
            throw ValidationException::withMessage('current_password', t('password.error_current'));
        }
        if (mb_strlen($new) < self::MIN_PASSWORD || mb_strlen($new) > 200) {
            throw ValidationException::withMessage('password', t('password.error_length', ['n' => (string) self::MIN_PASSWORD]));
        }
        if ($new !== $confirm) {
            throw ValidationException::withMessage('password_confirmation', t('password.error_confirm'));
        }
        if (password_verify($new, $hash)) {
            throw ValidationException::withMessage('password', t('password.error_same'));
        }
        $this->users->updatePassword($id, password_hash($new, PASSWORD_DEFAULT));
        $this->logger->log('update', 'user', $id, ['password' => null], ['password' => 'changed'], null);
    }
}
