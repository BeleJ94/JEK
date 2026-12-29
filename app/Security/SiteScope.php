<?php

declare(strict_types=1);

namespace App\Security;

use App\Core\Database;
use App\Core\Session;
use App\Domain\Role;

/**
 * Périmètre de sites de l'utilisateur connecté.
 *
 *  - sites autorisés : la Direction et l'Audit voient tous les sites ; les autres voient les sites qui leur sont
 *    affectés (user_sites), ou tous les sites s'ils n'en ont aucun ;
 *  - dépôts du magasinier (user_warehouses) : s'il en a, il ne voit que ceux-là, et les sites où ils se trouvent ;
 *  - caisses (user_accounts) : un Financier ne voit que les siennes (aucune = rien) ; pour un autre rôle, aucune = toutes ;
 *  - site choisi : le sélecteur du haut de page (session « site_id ») restreint l'affichage à un seul site autorisé.
 *
 * Les listes (stock, mouvements, bons, réservations, rapports, accueil) se lisent sur les dépôts du site choisi, ou de
 * tous les sites autorisés ; les fiches et les saisies vérifient que le dépôt fait partie des sites autorisés.
 * null = aucune restriction.
 */
final class SiteScope
{
    public const SESSION_KEY = 'site_id';

    private bool $loaded = false;
    /** @var ?list<int> */
    private ?array $allowed = null;
    /** @var ?list<int> caisses de l'utilisateur, null = tous les comptes de ses sites */
    private ?array $accounts = null;
    /** @var ?list<int> dépôts de l'utilisateur, null = tous ceux de ses sites */
    private ?array $warehouses = null;
    /** @var array<int, int> dépôt => site */
    private array $warehouseSites = [];
    /** @var ?array<int, array{id: int, code: string, name: string}> */
    private ?array $sites = null;

    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Database $db,
    ) {
    }

    /** Peut voir tous les sites (aucune restriction d'affectation). */
    public function unrestricted(): bool
    {
        return $this->allowedSiteIds() === null;
    }

    /** @return ?list<int> sites autorisés, null = tous */
    public function allowedSiteIds(): ?array
    {
        $this->load();

        return $this->allowed;
    }

    /** Site choisi dans le sélecteur, s'il est toujours autorisé et actif. */
    public function selectedSiteId(): ?int
    {
        $id = $this->session->get(self::SESSION_KEY);
        if (!is_int($id) || !$this->allowsSite($id) || !isset($this->activeSites()[$id])) {
            return null;
        }

        return $id;
    }

    public function select(?int $siteId): void
    {
        if ($siteId === null || !$this->allowsSite($siteId)) {
            $this->session->remove(self::SESSION_KEY);

            return;
        }
        $this->session->set(self::SESSION_KEY, $siteId);
    }

    /** @return ?list<int> sites affichés : le site choisi, sinon les sites autorisés (null = tous) */
    public function siteIds(): ?array
    {
        $selected = $this->selectedSiteId();

        return $selected !== null ? [$selected] : $this->allowedSiteIds();
    }

    /** @return ?list<int> dépôts affichés (null = tous) */
    public function warehouseIds(): ?array
    {
        return $this->warehousesOf($this->siteIds());
    }

    /** @return ?list<int> dépôts autorisés (null = tous) */
    public function allowedWarehouseIds(): ?array
    {
        return $this->warehousesOf($this->allowedSiteIds());
    }

    public function allowsSite(int $siteId): bool
    {
        $allowed = $this->allowedSiteIds();

        return $allowed === null || in_array($siteId, $allowed, true);
    }

    /** Le dépôt fait partie des dépôts autorisés (fiches, saisies). */
    public function allowsWarehouse(int $warehouseId): bool
    {
        $allowed = $this->allowedWarehouseIds();

        return $allowed === null || in_array($warehouseId, $allowed, true);
    }

    /**
     * Condition SQL « colonne(s) dans les dépôts affichés » ; '1=1' sans restriction. Avec plusieurs colonnes, l'une
     * d'elles suffit (un transfert concerne le dépôt d'origine et celui de destination).
     */
    public function sql(string ...$columns): string
    {
        return self::inList($this->warehouseIds(), ...$columns);
    }

    /** Même chose sur les dépôts des sites autorisés. */
    public function allowedSql(string ...$columns): string
    {
        return self::inList($this->allowedWarehouseIds(), ...$columns);
    }

    /** @return ?list<int> comptes de trésorerie tenus par l'utilisateur (null = tous les comptes de ses sites) */
    public function accountIds(): ?array
    {
        $this->load();

        return $this->accounts;
    }

    public function allowsAccount(int $accountId): bool
    {
        $ids = $this->accountIds();

        return $ids === null || in_array($accountId, $ids, true);
    }

    /** Condition SQL « compte tenu par l'utilisateur » ; '1=1' sans restriction. */
    public function accountSql(string $column): string
    {
        return self::inList($this->accountIds(), $column);
    }

    /** Condition SQL « colonne de site dans les sites affichés » (trésorerie : comptes et échéances). */
    public function siteSql(string ...$columns): string
    {
        return self::inList($this->siteIds(), ...$columns);
    }

    /** Même chose sur les sites autorisés. */
    public function allowedSiteSql(string ...$columns): string
    {
        return self::inList($this->allowedSiteIds(), ...$columns);
    }

    /** Site proposé par défaut pour une nouvelle saisie : le site choisi, sinon le premier site autorisé actif. */
    public function defaultSiteId(): ?int
    {
        $selected = $this->selectedSiteId();
        if ($selected !== null) {
            return $selected;
        }
        $first = array_key_first($this->choices());

        return $first !== null ? (int) $first : null;
    }

    /** @param ?list<int> $ids */
    public static function inList(?array $ids, string ...$columns): string
    {
        if ($ids === null) {
            return '1=1';
        }
        if ($ids === []) {
            return '1=0';
        }
        $list = implode(',', array_map('intval', $ids));

        return '(' . implode(' OR ', array_map(static fn (string $c): string => "$c IN ($list)", $columns)) . ')';
    }

    /**
     * Sites actifs proposés dans le sélecteur.
     *
     * @return array<int, array{id: int, code: string, name: string}>
     */
    public function choices(): array
    {
        $allowed = $this->allowedSiteIds();

        return array_filter($this->activeSites(), static fn (array $s): bool => $allowed === null || in_array($s['id'], $allowed, true));
    }

    /** @return array<int, array{id: int, code: string, name: string}> */
    private function activeSites(): array
    {
        if ($this->sites === null) {
            $this->sites = [];
            foreach ($this->db->fetchAll('SELECT id, code, name FROM sites WHERE is_active = 1 ORDER BY name') as $s) {
                $this->sites[(int) $s['id']] = ['id' => (int) $s['id'], 'code' => (string) $s['code'], 'name' => (string) $s['name']];
            }
        }

        return $this->sites;
    }

    /** @param ?list<int> $sites @return ?list<int> */
    private function warehousesOf(?array $sites): ?array
    {
        if ($sites === null) {
            return null;
        }
        $this->load();

        return array_keys(array_filter($this->warehouseSites, fn (int $site, int $id): bool => in_array($site, $sites, true)
            && ($this->warehouses === null || in_array($id, $this->warehouses, true)), ARRAY_FILTER_USE_BOTH));
    }

    private function load(): void
    {
        if ($this->loaded) {
            return;
        }
        $this->loaded = true;
        foreach ($this->db->fetchAll('SELECT id, site_id FROM warehouses') as $w) {
            $this->warehouseSites[(int) $w['id']] = (int) $w['site_id'];
        }
        $user = $this->auth->user();
        if ($user === null || in_array($user->role, [Role::Admin, Role::Audit], true)) {
            $this->allowed = null;
            $this->accounts = null;

            return;
        }
        $accounts = array_map('intval', array_column($this->db->fetchAll('SELECT account_id FROM user_accounts WHERE user_id = :u ORDER BY account_id', ['u' => $user->id]), 'account_id'));
        $this->accounts = $accounts === [] && $user->role !== Role::Finance ? null : $accounts;
        $sites = array_map('intval', array_column($this->db->fetchAll('SELECT site_id FROM user_sites WHERE user_id = :u ORDER BY site_id', ['u' => $user->id]), 'site_id'));
        $this->allowed = $sites === [] ? null : $sites;
        $warehouses = array_map('intval', array_column($this->db->fetchAll('SELECT warehouse_id FROM user_warehouses WHERE user_id = :u ORDER BY warehouse_id', ['u' => $user->id]), 'warehouse_id'));
        if ($warehouses !== []) {
            $this->warehouses = $warehouses;
            // Sites réduits à ceux de ses dépôts : le sélecteur ne propose pas un site où il n'a rien.
            $of = array_values(array_unique(array_intersect_key($this->warehouseSites, array_flip($warehouses))));
            $this->allowed = $this->allowed === null ? $of : array_values(array_intersect($this->allowed, $of));
        }
    }
}
