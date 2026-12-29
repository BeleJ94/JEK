<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\DataTableRequest;
use App\Core\Database;
use App\Security\SiteScope;
use App\Domain\Currency;
use App\Domain\RateTable;
use App\Domain\Treasury;

/**
 * Comptes de trésorerie, mouvements, clôtures de caisse et rapports. Écritures dans la transaction de TreasuryService.
 * Chaque compte et chaque échéance appartient à un site : les listes et rapports se lisent sur les sites affichés
 * (sélecteur du haut), les fiches sur les sites autorisés (SiteScope).
 * Un compte se lit dans sa monnaie ; dès que plusieurs comptes s'additionnent, c'est en dollars (champs *_usd) : une somme
 * échangée compte pour son équivalent du jour où elle a bougé, un solde pour sa valeur au taux du jour demandé.
 */
final class TreasuryRepository extends Repository
{
    public const SORTABLE = [
        'moved_on' => 'm.moved_on',
        'reference' => 'm.reference',
        'account_name' => 'a.name',
        'type' => 'm.type',
        'category' => 'm.category',
        'amount' => 'm.amount_usd',
        'balance_after' => 'm.balance_after',
        'user_name' => 'u.last_name',
    ];

    /** Répertoire des comptes : tri fait en PHP sur les champs calculés (peu de lignes). */
    public const ACCOUNT_SORTABLE = [
        'name' => 'name', 'kind' => 'kind', 'number' => 'number', 'balance' => 'balance_usd', 'balance_usd' => 'balance_usd',
        'today_in' => 'today_in_usd', 'today_out' => 'today_out_usd', 'movements' => 'movements',
    ];

    public const CLOSING_SORTABLE = [
        'closed_on' => 'c.closed_on',
        'reference' => 'c.reference',
        'account_name' => 'a.name',
        'expected' => 'c.expected',
        'counted' => 'c.counted',
        'difference' => 'c.difference',
        'user_name' => 'u.last_name',
    ];

    private const SELECT = "m.id, m.reference, m.account_id, m.type, m.category, m.amount, m.amount_usd, m.rate, m.balance_after,
        ROUND(m.balance_after - m.amount, 2) AS balance_before, m.moved_on, m.label, m.counterpart, m.document,
        m.supplier_id, m.reservation_id, m.payment_id, m.linked_id, m.closing_id, m.created_at,
        (m.proof_file IS NOT NULL) AS has_proof, m.proof_name, m.proof_at,
        a.code AS account_code, a.name AS account_name, a.kind AS account_kind, a.currency, a.site_id AS account_site_id, st.name AS account_site, s.name AS supplier_name, r.reference AS reservation_reference,
        l.reference AS linked_reference, l.amount AS linked_amount, la.name AS linked_account, la.currency AS linked_currency, lst.name AS linked_site, (la.site_id <> a.site_id) AS cross_site, cc.reference AS closing_reference,
        CONCAT(u.first_name, ' ', u.last_name) AS user_name";

    private const FROM = 'treasury_movements m
        JOIN treasury_accounts a ON a.id = m.account_id
        JOIN sites st ON st.id = a.site_id
        LEFT JOIN suppliers s ON s.id = m.supplier_id
        LEFT JOIN reservations r ON r.id = m.reservation_id
        LEFT JOIN treasury_movements l ON l.id = m.linked_id
        LEFT JOIN treasury_accounts la ON la.id = l.account_id
        LEFT JOIN sites lst ON lst.id = la.site_id
        LEFT JOIN cash_closings cc ON cc.id = m.closing_id
        LEFT JOIN users u ON u.id = m.created_by';

    public function __construct(Database $db, private readonly SiteScope $scope)
    {
        parent::__construct($db);
    }

    public function rates(): RateTable
    {
        return (new ExchangeRateRepository($this->db))->table();
    }

    /** Condition « le compte de cette colonne est sur un site affiché ». */
    private function inSites(string $column): string
    {
        return $this->scope->siteIds() === null && $this->scope->accountIds() === null ? '1=1'
            : "$column IN (SELECT x.id FROM treasury_accounts x WHERE " . $this->own('x') . ')';
    }

    /**
     * Condition « compte visible » sur l'alias d'un compte : site affiché (ou autorisé avec $allowed) et, pour un
     * utilisateur relié à des caisses, l'une de ses caisses.
     */
    private function own(string $alias, bool $allowed = false): string
    {
        return ($allowed ? $this->scope->allowedSiteSql("$alias.site_id") : $this->scope->siteSql("$alias.site_id")) . ' AND ' . $this->scope->accountSql("$alias.id");
    }

    /** Échéance visible : sur un site affiché, et sans compte ou sur un compte de l'utilisateur. */
    private function ownPlanned(bool $allowed = false): string
    {
        return ($allowed ? $this->scope->allowedSiteSql('p.site_id') : $this->scope->siteSql('p.site_id'))
            . ' AND (p.account_id IS NULL OR ' . $this->scope->accountSql('p.account_id') . ')';
    }

    // ------------------------------------------------------------------ Comptes

    /** @return list<array> comptes, actifs d'abord, avec les entrées et sorties du jour ; *_usd : en dollars, au taux du jour pour le solde */
    public function accounts(bool $activeOnly = false): array
    {
        $rows = $this->db->fetchAll(
            'SELECT a.*, COALESCE(SUM(IF(m.amount > 0, m.amount, 0)), 0) AS today_in, COALESCE(SUM(IF(m.amount < 0, -m.amount, 0)), 0) AS today_out,
                    COALESCE(SUM(IF(m.amount > 0, m.amount_usd, 0)), 0) AS today_in_usd, COALESCE(SUM(IF(m.amount < 0, -m.amount_usd, 0)), 0) AS today_out_usd,
                    (SELECT MAX(c.closed_on) FROM cash_closings c WHERE c.account_id = a.id) AS last_closing,
                    (SELECT COUNT(*) FROM treasury_movements x WHERE x.account_id = a.id) AS movements, st.name AS site_name, st.code AS site_code
               FROM treasury_accounts a JOIN sites st ON st.id = a.site_id
               LEFT JOIN treasury_movements m ON m.account_id = a.id AND m.moved_on = CURDATE()
              WHERE ' . $this->own('a') . ($activeOnly ? ' AND a.is_active = 1' : '') . '
              GROUP BY a.id ORDER BY a.is_active DESC, FIELD(a.kind, \'cash\', \'mobile\', \'bank\'), a.name'
        );
        $rates = $this->rates();

        return array_map(static fn (array $a): array => $a + ['balance_usd' => $rates->usd($a['currency'], (float) $a['balance'], date('Y-m-d'))], $rows);
    }

    public function account(int $id): ?array
    {
        return $this->db->fetchOne('SELECT a.*, st.name AS site_name FROM treasury_accounts a JOIN sites st ON st.id = a.site_id WHERE a.id = :id AND '
            . $this->own('a', true), ['id' => $id]);
    }

    /**
     * Comptes actifs qui peuvent recevoir un virement ou une facture à encaisser : ceux de tous les sites ; pour un
     * utilisateur relié à des caisses (Financier), seulement les siennes.
     *
     * @return list<array{id: int, name: string, code: string, currency: string, site_id: int, site_name: string}>
     */
    public function transferTargets(): array
    {
        return $this->db->fetchAll('SELECT a.id, a.name, a.code, a.currency, a.site_id, st.name AS site_name FROM treasury_accounts a JOIN sites st ON st.id = a.site_id
            WHERE a.is_active = 1 AND ' . $this->scope->accountSql('a.id') . ' ORDER BY st.name, FIELD(a.kind, \'cash\', \'mobile\', \'bank\'), a.name');
    }

    public function lockAccount(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM treasury_accounts WHERE id = :id FOR UPDATE', ['id' => $id]);
    }

    /** Compte actif en dollars d'une nature, de préférence sur le site donné (encaissement automatique d'un paiement client). */
    public function defaultAccount(string $kind, ?int $siteId = null): ?array
    {
        return $this->db->fetchOne(
            "SELECT * FROM treasury_accounts WHERE is_active = 1 AND currency = 'USD' ORDER BY site_id = :s DESC, " . $this->scope->accountSql('id') . " DESC, kind = :k DESC, kind = 'cash' DESC, id LIMIT 1",
            ['k' => $kind, 's' => $siteId ?? 0]
        );
    }

    /** Compte en francs ou en euros du site, tenu par l'utilisateur, qui reçoit un paiement dans cette monnaie. */
    public function foreignAccount(string $currency, string $kind, ?int $siteId): ?array
    {
        return $this->db->fetchOne(
            "SELECT * FROM treasury_accounts WHERE is_active = 1 AND currency = :c AND site_id = :s AND " . $this->scope->accountSql('id') . " ORDER BY kind = :k DESC, kind = 'cash' DESC, id LIMIT 1",
            ['c' => $currency, 'k' => $kind, 's' => $siteId ?? 0]
        );
    }

    /** Monnaies dans lesquelles un client peut payer : le dollar, et celles des comptes de ce site (null : de mes sites). @return list<string> */
    public function paymentCurrencies(?int $siteId): array
    {
        $rows = $this->db->fetchAll("SELECT DISTINCT a.currency FROM treasury_accounts a WHERE a.is_active = 1 AND a.currency <> 'USD' AND " . $this->own('a', true)
            . ($siteId !== null ? ' AND a.site_id = :s' : ''), $siteId !== null ? ['s' => $siteId] : []);

        return array_values(array_intersect(Currency::codes(), [Currency::REFERENCE, ...array_column($rows, 'currency')]));
    }

    /**
     * Toutes les monnaies, avec ce qui empêche de les encaisser : ok, no_rate (pas de taux), no_account (pas de caisse sur le site),
     * not_mine (caisse que l'utilisateur ne tient pas), collect (facture confiée à une caisse d'une autre monnaie, $only).
     *
     * @return array<string, string>
     */
    public function currencyStates(?int $siteId, ?string $only = null): array
    {
        $rates = $this->rates();
        $payable = $only !== null ? [$only] : $this->paymentCurrencies($siteId);
        $existing = array_column($this->db->fetchAll('SELECT DISTINCT a.currency FROM treasury_accounts a WHERE a.is_active = 1 AND '
            . ($siteId !== null ? 'a.site_id = :s' : $this->scope->allowedSiteSql('a.site_id')), $siteId !== null ? ['s' => $siteId] : []), 'currency');
        $states = [];
        foreach (Currency::codes() as $code) {
            $states[$code] = match (true) {
                $code !== Currency::REFERENCE && $rates->rate($code, date('Y-m-d')) === null => 'no_rate',
                in_array($code, $payable, true) => 'ok',
                $only !== null => 'collect',
                in_array($code, $existing, true) => 'not_mine',
                default => 'no_account',
            };
        }

        return $states;
    }

    /** Site d'une réservation (site de son dépôt) : ses paiements entrent dans un compte de ce site. */
    public function reservationSite(int $reservationId): ?int
    {
        $v = $this->db->fetchValue('SELECT w.site_id FROM reservations r JOIN warehouses w ON w.id = r.warehouse_id WHERE r.id = :id', ['id' => $reservationId]);

        return $v !== null && $v !== false ? (int) $v : null;
    }

    public function activeSiteExists(int $siteId): bool
    {
        return (bool) $this->db->fetchValue('SELECT COUNT(*) FROM sites WHERE id = :id AND is_active = 1', ['id' => $siteId]);
    }

    public function siteExists(int $siteId): bool
    {
        return (bool) $this->db->fetchValue('SELECT COUNT(*) FROM sites WHERE id = :id', ['id' => $siteId]);
    }

    public function codeExists(string $code, ?int $exceptId): bool
    {
        return (bool) $this->db->fetchValue('SELECT COUNT(*) FROM treasury_accounts WHERE code = :c AND id <> :id', ['c' => $code, 'id' => $exceptId ?? 0]);
    }

    public function createAccount(array $a): int
    {
        return $this->db->insert(
            'INSERT INTO treasury_accounts (site_id, code, name, kind, currency, number, opening_balance, opened_on, balance, is_active)
             VALUES (:site_id, :code, :name, :kind, :currency, :number, :opening_balance, :opened_on, :opening_balance2, :is_active)',
            $a + ['opening_balance2' => $a['opening_balance']]
        );
    }

    public function updateAccount(int $id, array $a): void
    {
        $this->db->execute('UPDATE treasury_accounts SET code = :code, name = :name, number = :number, is_active = :is_active WHERE id = :id', $a + ['id' => $id]);
    }

    public function setBalance(int $id, float $balance): void
    {
        $this->db->execute('UPDATE treasury_accounts SET balance = :b WHERE id = :id', ['b' => round($balance, 2), 'id' => $id]);
    }

    // ------------------------------------------------------------------ Mouvements


    public function insertMovement(array $m): int
    {
        $m += ['rate' => null, 'label' => null, 'counterpart' => null, 'document' => null, 'supplier_id' => null, 'purchase_order_id' => null, 'reservation_id' => null, 'payment_id' => null, 'linked_id' => null, 'closing_id' => null];

        return $this->db->insert(
            'INSERT INTO treasury_movements (reference, account_id, type, category, amount, amount_usd, rate, balance_after, moved_on, label, counterpart, document,
                                             supplier_id, purchase_order_id, reservation_id, payment_id, linked_id, closing_id, created_by)
             VALUES (:reference, :account_id, :type, :category, :amount, :amount_usd, :rate, :balance_after, :moved_on, :label, :counterpart, :document,
                     :supplier_id, :purchase_order_id, :reservation_id, :payment_id, :linked_id, :closing_id, :created_by)',
            $m
        );
    }

    public function link(int $id, int $linkedId): void
    {
        $this->db->execute('UPDATE treasury_movements SET linked_id = :l WHERE id = :id', ['l' => $linkedId, 'id' => $id]);
    }

    public function find(int $id): ?array
    {
        return $this->db->fetchOne('SELECT ' . self::SELECT . ', m.proof_file, m.proof_mime FROM ' . self::FROM . ' WHERE m.id = :id AND '
            . $this->own('a', true), ['id' => $id]);
    }

    public function setProof(int $id, string $file, string $name, string $mime, ?int $userId): void
    {
        $this->db->execute('UPDATE treasury_movements SET proof_file = :f, proof_name = :n, proof_mime = :m, proof_at = NOW(), proof_by = :u WHERE id = :id',
            ['f' => $file, 'n' => $name, 'm' => $mime, 'u' => $userId, 'id' => $id]);
    }

    /** Filtres : account_id, type, category, direction (in | out), proof (with | without), from, to. */
    public function datatable(DataTableRequest $dt, array $filters): array
    {
        [$where, $params] = $this->conditions($filters);

        return $this->paginate($dt, self::SELECT, self::FROM, [], [], $where, $params, ['m.reference', 'm.label', 'm.counterpart', 'm.document', 'r.reference', 's.name']);
    }

    /** @return array{count: int, in: float, out: float, net: float, currency: string} totaux des mouvements filtrés : dans la monnaie du compte choisi, sinon en dollars */
    public function totals(array $filters): array
    {
        [$where, $params] = $this->conditions($filters);
        [$currency, $col] = $this->unit((int) ($filters['account_id'] ?? 0));
        $row = $this->db->fetchOne("SELECT COUNT(*) AS n, COALESCE(SUM(IF(m.amount > 0, $col, 0)), 0) AS i, COALESCE(SUM(IF(m.amount < 0, -$col, 0)), 0) AS o
            FROM " . self::FROM . ' WHERE ' . implode(' AND ', $where ?: ['1=1']), $params) ?? [];
        $in = round((float) ($row['i'] ?? 0), 2);
        $out = round((float) ($row['o'] ?? 0), 2);

        return ['count' => (int) ($row['n'] ?? 0), 'in' => $in, 'out' => $out, 'net' => round($in - $out, 2), 'currency' => $currency];
    }

    /** Monnaie et colonne à additionner : celles du compte s'il y en a un, sinon les dollars. @return array{0: string, 1: string} */
    private function unit(int $accountId): array
    {
        $currency = $accountId > 0 ? (string) $this->db->fetchValue('SELECT currency FROM treasury_accounts WHERE id = :id', ['id' => $accountId]) : '';

        return isset(Currency::FOREIGN[$currency]) ? [$currency, 'm.amount'] : [Currency::REFERENCE, 'm.amount_usd'];
    }

    /** Solde d'un compte à la fin d'une journée (ouverture + mouvements datés jusqu'à ce jour). */
    public function balanceAt(int $accountId, string $day): float
    {
        return round((float) $this->db->fetchValue(
            'SELECT a.opening_balance + COALESCE((SELECT SUM(m.amount) FROM treasury_movements m WHERE m.account_id = a.id AND m.moved_on <= :d), 0)
               FROM treasury_accounts a WHERE a.id = :id',
            ['d' => $day, 'id' => $accountId]
        ), 2);
    }

    /** Solde total en dollars, jour par jour (au taux de chaque jour), sur $days jours (courbe de la page Trésorerie). @return list<array{day: string, balance: float}> */
    public function dailyBalances(int $days): array
    {
        $start = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
        // Solde par monnaie, puis valeur en dollars au taux de chaque jour.
        $balances = [];
        foreach ($this->db->fetchAll(
            'SELECT a.currency, SUM(a.opening_balance + COALESCE((SELECT SUM(m.amount) FROM treasury_movements m WHERE m.account_id = a.id AND m.moved_on < :s), 0)) AS b
               FROM treasury_accounts a WHERE ' . $this->own('a') . ' GROUP BY a.currency',
            ['s' => $start]
        ) as $r) {
            $balances[(string) $r['currency']] = (float) $r['b'];
        }
        $changes = [];
        foreach ($this->db->fetchAll('SELECT m.moved_on AS d, a.currency, SUM(m.amount) AS a FROM treasury_movements m JOIN treasury_accounts a ON a.id = m.account_id
            WHERE m.moved_on >= :s AND ' . $this->own('a') . ' GROUP BY m.moved_on, a.currency', ['s' => $start]) as $r) {
            $changes[(string) $r['d']][(string) $r['currency']] = (float) $r['a'];
        }
        $rates = $this->rates();
        $out = [];
        for ($i = 0; $i < $days; $i++) {
            $day = date('Y-m-d', strtotime("$start +$i days"));
            $total = 0.0;
            foreach ($balances as $currency => $balance) {
                $balances[$currency] = round($balance + ($changes[$day][$currency] ?? 0.0), 2);
                $total += $rates->usd($currency, $balances[$currency], $day);
            }
            $out[] = ['day' => $day, 'balance' => round($total, 2)];
        }

        return $out;
    }

    // ------------------------------------------------------------------ Clôtures de caisse

    public function lastClosing(int $accountId): ?string
    {
        $v = $this->db->fetchValue('SELECT MAX(closed_on) FROM cash_closings WHERE account_id = :a', ['a' => $accountId]);

        return $v !== null && $v !== false ? (string) $v : null;
    }

    public function closingExists(int $accountId, string $day): bool
    {
        return (bool) $this->db->fetchValue('SELECT COUNT(*) FROM cash_closings WHERE account_id = :a AND closed_on = :d', ['a' => $accountId, 'd' => $day]);
    }

    public function insertClosing(array $c): int
    {
        return $this->db->insert(
            'INSERT INTO cash_closings (reference, account_id, closed_on, expected, counted, denominations, difference, notes, created_by)
             VALUES (:reference, :account_id, :closed_on, :expected, :counted, :denominations, :difference, :notes, :created_by)',
            $c
        );
    }

    public function closingsDatatable(DataTableRequest $dt, array $filters): array
    {
        $where = [$this->own('a')];
        $params = [];
        if (!empty($filters['account_id'])) {
            $where[] = 'c.account_id = :f_a';
            $params['f_a'] = (int) $filters['account_id'];
        }
        if (($filters['gap'] ?? null) === 'yes') {
            $where[] = 'c.difference <> 0';
        }
        foreach (['from' => '>=', 'to' => '<='] as $key => $op) {
            if (!empty($filters[$key])) {
                $where[] = "c.closed_on $op :f_$key";
                $params["f_$key"] = $filters[$key];
            }
        }

        return $this->paginate($dt, "c.id, c.reference, c.account_id, c.closed_on, c.expected, c.counted, c.difference, c.notes, c.created_at,
                a.name AS account_name, a.currency, CONCAT(u.first_name, ' ', u.last_name) AS user_name",
            'cash_closings c JOIN treasury_accounts a ON a.id = c.account_id LEFT JOIN users u ON u.id = c.created_by',
            [], [], $where, $params, ['c.reference', 'c.notes', 'a.name']);
    }

    /**
     * Répertoire des comptes pour DataTables : filtres nature / état, recherche (nom, code, numéro), tri, pages,
     * avec l'état de clôture des caisses. @param array{kind: ?string, status: ?string} $filters
     * @return array{0: array, 1: list<array>} [réponse DataTables, toutes les lignes filtrées (totaux)]
     */
    public function accountsDatatable(DataTableRequest $dt, array $filters): array
    {
        $cash = array_column($this->cashStatus(), null, 'id');
        $all = $this->accounts();
        $rows = array_values(array_filter($all, static function (array $a) use ($filters, $dt): bool {
            if ($filters['kind'] !== null && $a['kind'] !== $filters['kind']) {
                return false;
            }
            if ($filters['status'] !== null && (bool) $a['is_active'] !== ($filters['status'] === 'active')) {
                return false;
            }

            return $dt->search === '' || mb_stripos($a['name'] . ' ' . $a['code'] . ' ' . ($a['number'] ?? ''), $dt->search) !== false;
        }));
        $kindRank = array_flip(Treasury::KINDS);
        usort($rows, static function (array $x, array $y) use ($dt, $kindRank): int {
            foreach ($dt->order as [$key, $dir]) {
                $a = $key === 'kind' ? $kindRank[$x['kind']] : $x[$key];
                $b = $key === 'kind' ? $kindRank[$y['kind']] : $y[$key];
                $c = in_array($key, ['name', 'number'], true) ? strcasecmp((string) $a, (string) $b) : ((float) $a <=> (float) $b);
                if ($c !== 0) {
                    return $dir === 'DESC' ? -$c : $c;
                }
            }

            return 0;
        });
        $rows = array_map(static fn (array $a): array => $a + ['open_days' => $cash[(int) $a['id']]['open_days'] ?? null, 'is_cash' => $a['kind'] === 'cash'], $rows);

        return [$dt->response(count($all), count($rows), array_slice($rows, $dt->start, $dt->length)), $rows];
    }

    /** Brouillard de caisse d'une journée : solde d'ouverture, mouvements du jour, solde théorique. */
    public function dayBook(int $accountId, string $day): array
    {
        $opening = $this->balanceAt($accountId, date('Y-m-d', strtotime("$day -1 day")));
        $rows = $this->db->fetchAll('SELECT ' . self::SELECT . ' FROM ' . self::FROM . ' WHERE m.account_id = :a AND m.moved_on = :d ORDER BY m.id', ['a' => $accountId, 'd' => $day]);
        $in = array_sum(array_map(static fn (array $r): float => max(0.0, (float) $r['amount']), $rows));
        $out = array_sum(array_map(static fn (array $r): float => max(0.0, -(float) $r['amount']), $rows));

        return ['opening' => $opening, 'in' => round($in, 2), 'out' => round($out, 2), 'expected' => round($opening + $in - $out, 2), 'movements' => $rows];
    }

    // ------------------------------------------------------------------ Rapports

    /**
     * Relevé de chaque compte sur la période, dans sa monnaie : solde de début, entrées, sorties, solde de fin ; et les mêmes
     * en dollars (*_usd) : soldes au taux du jour, entrées et sorties au taux où elles ont été faites. L'écart entre les deux,
     * quand un taux a changé, est l'écart de change.
     *
     * @return list<array{id: int, code: string, name: string, kind: string, currency: string, opening: float, in: float, out: float, closing: float, opening_usd: float, in_usd: float, out_usd: float, closing_usd: float, count: int}>
     */
    public function statement(string $from, string $to): array
    {
        $rows = $this->db->fetchAll(
            'SELECT a.id, a.code, a.name, a.kind, a.currency,
                    a.opening_balance + COALESCE(SUM(IF(m.moved_on < :f1, m.amount, 0)), 0) AS opening,
                    COALESCE(SUM(IF(m.moved_on BETWEEN :f2 AND :t1 AND m.amount > 0, m.amount, 0)), 0) AS `in`,
                    COALESCE(SUM(IF(m.moved_on BETWEEN :f3 AND :t2 AND m.amount < 0, -m.amount, 0)), 0) AS `out`,
                    COALESCE(SUM(IF(m.moved_on BETWEEN :f5 AND :t4 AND m.amount > 0, m.amount_usd, 0)), 0) AS in_usd,
                    COALESCE(SUM(IF(m.moved_on BETWEEN :f6 AND :t5 AND m.amount < 0, -m.amount_usd, 0)), 0) AS out_usd,
                    COALESCE(SUM(IF(m.moved_on BETWEEN :f4 AND :t3, 1, 0)), 0) AS n
               FROM treasury_accounts a LEFT JOIN treasury_movements m ON m.account_id = a.id
              WHERE ' . $this->own('a') . '
              GROUP BY a.id ORDER BY FIELD(a.kind, \'cash\', \'mobile\', \'bank\'), a.name',
            ['f1' => $from, 'f2' => $from, 'f3' => $from, 'f4' => $from, 'f5' => $from, 'f6' => $from, 't1' => $to, 't2' => $to, 't3' => $to, 't4' => $to, 't5' => $to]
        );
        $rates = $this->rates();
        $before = date('Y-m-d', strtotime("$from -1 day"));

        return array_map(static function (array $r) use ($rates, $before, $to): array {
            $opening = round((float) $r['opening'], 2);
            $in = round((float) $r['in'], 2);
            $out = round((float) $r['out'], 2);

            $closing = round($opening + $in - $out, 2);

            return ['id' => (int) $r['id'], 'code' => $r['code'], 'name' => $r['name'], 'kind' => $r['kind'], 'currency' => $r['currency'], 'opening' => $opening, 'in' => $in, 'out' => $out,
                'closing' => $closing, 'opening_usd' => $rates->usd($r['currency'], $opening, $before), 'in_usd' => round((float) $r['in_usd'], 2),
                'out_usd' => round((float) $r['out_usd'], 2), 'closing_usd' => $rates->usd($r['currency'], $closing, $to), 'count' => (int) $r['n']];
        }, $rows);
    }

    /**
     * Entrées et sorties par catégorie et par mois (virements internes exclus : ils ne font que déplacer l'argent), dans la
     * monnaie du compte choisi, sinon en dollars.
     *
     * @return list<array{category: string, month: string, in: float, out: float}>
     */
    public function byCategory(string $from, string $to, ?int $accountId): array
    {
        $params = ['f' => $from, 't' => $to];
        $account = ' AND ' . $this->inSites('m.account_id');
        [, $col] = $this->unit((int) $accountId);
        if ($accountId) {
            $account .= ' AND m.account_id = :a';
            $params['a'] = $accountId;
        }

        return array_map(static fn (array $r): array => ['category' => (string) $r['category'], 'month' => (string) $r['month'],
            'in' => round((float) $r['i'], 2), 'out' => round((float) $r['o'], 2)],
            $this->db->fetchAll(
                "SELECT m.category, DATE_FORMAT(m.moved_on, '%Y-%m') AS month, SUM(IF(m.amount > 0, $col, 0)) AS i, SUM(IF(m.amount < 0, -$col, 0)) AS o
                   FROM treasury_movements m
                  WHERE m.moved_on BETWEEN :f AND :t AND m.type NOT IN ('transfer_in', 'transfer_out')$account
                  GROUP BY m.category, month ORDER BY month, m.category",
                $params
            ));
    }

    /**
     * Prévision : reste à encaisser des réservations non annulées, par échéance de facture.
     *
     * @return array{overdue: float, week: float, month: float, later: float, total: float}
     */
    public function forecast(): array
    {
        $row = $this->db->fetchOne(
            "SELECT COALESCE(SUM(IF(i.due_on < CURDATE(), r.total - r.paid_amount, 0)), 0) AS overdue,
                    COALESCE(SUM(IF(i.due_on BETWEEN CURDATE() AND CURDATE() + INTERVAL 7 DAY, r.total - r.paid_amount, 0)), 0) AS week,
                    COALESCE(SUM(IF(i.due_on > CURDATE() + INTERVAL 7 DAY AND i.due_on <= CURDATE() + INTERVAL 30 DAY, r.total - r.paid_amount, 0)), 0) AS month,
                    COALESCE(SUM(IF(i.due_on IS NULL OR i.due_on > CURDATE() + INTERVAL 30 DAY, r.total - r.paid_amount, 0)), 0) AS later
               FROM reservations r LEFT JOIN invoices i ON i.reservation_id = r.id
              WHERE r.status <> 'cancelled' AND r.total > r.paid_amount AND " . $this->scope->sql('r.warehouse_id')
        ) ?? [];
        $out = array_map(static fn ($v): float => round((float) $v, 2), $row + ['overdue' => 0, 'week' => 0, 'month' => 0, 'later' => 0]);
        $out['total'] = round($out['overdue'] + $out['week'] + $out['month'] + $out['later'], 2);

        return $out;
    }

    // ------------------------------------------------------------------ Clôture d'une journée, aperçu

    /** Clôture d'une caisse pour un jour donné (billetage décodé), ou null. */
    public function closingFor(int $accountId, string $day): ?array
    {
        $row = $this->db->fetchOne(
            "SELECT c.*, CONCAT(u.first_name, ' ', u.last_name) AS user_name FROM cash_closings c LEFT JOIN users u ON u.id = c.created_by
              WHERE c.account_id = :a AND c.closed_on = :d",
            ['a' => $accountId, 'd' => $day]
        );
        if ($row !== null) {
            $row['denominations'] = $row['denominations'] ? (json_decode((string) $row['denominations'], true) ?: []) : [];
        }

        return $row;
    }

    /**
     * État de chaque caisse active : dernière clôture, jours écoulés sans clôture depuis (aujourd'hui exclu ; null pour une
     * caisse jamais clôturée, la clôture étant facultative), écarts du mois en cours.
     *
     * @return list<array{id: int, name: string, last_closing: ?string, open_days: ?int, month_gap: float, month_gap_usd: float, month_closings: int}>
     */
    public function cashStatus(): array
    {
        $rows = $this->db->fetchAll(
            "SELECT a.id, a.name, a.currency, a.opened_on, MAX(c.closed_on) AS last_closing,
                    COALESCE(SUM(IF(c.closed_on >= DATE_FORMAT(CURDATE(), '%Y-%m-01'), c.difference, 0)), 0) AS month_gap,
                    COALESCE(SUM(IF(c.closed_on >= DATE_FORMAT(CURDATE(), '%Y-%m-01'), 1, 0)), 0) AS month_closings
               FROM treasury_accounts a LEFT JOIN cash_closings c ON c.account_id = a.id
              WHERE a.kind = 'cash' AND a.is_active = 1 AND " . $this->own('a') . " GROUP BY a.id ORDER BY a.name"
        );
        $yesterday = strtotime('yesterday');
        $rates = $this->rates();

        return array_map(static function (array $r) use ($yesterday, $rates): array {
            // Jours à clôturer : du lendemain de la dernière clôture jusqu'à hier.
            $open = null;
            if ($r['last_closing']) {
                $from = strtotime($r['last_closing'] . ' +1 day');
                $open = $from > $yesterday ? 0 : (int) round(($yesterday - $from) / 86400) + 1;
            }

            return ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'last_closing' => $r['last_closing'], 'open_days' => $open,
                'month_gap' => round((float) $r['month_gap'], 2), 'month_gap_usd' => $rates->usd($r['currency'], (float) $r['month_gap'], date('Y-m-d')), 'month_closings' => (int) $r['month_closings']];
        }, $rows);
    }

    /** @return array{count: int, amount: float, overdue: int} dépenses sans justificatif ; overdue : au-delà du délai de grâce */
    public function missingProofs(int $graceDays): array
    {
        $row = $this->db->fetchOne(
            "SELECT COUNT(*) AS n, COALESCE(SUM(-amount_usd), 0) AS a, COALESCE(SUM(moved_on < CURDATE() - INTERVAL $graceDays DAY), 0) AS late
               FROM treasury_movements WHERE type = 'out' AND proof_file IS NULL AND " . $this->inSites('account_id')
        ) ?? [];

        return ['count' => (int) ($row['n'] ?? 0), 'amount' => round((float) ($row['a'] ?? 0), 2), 'overdue' => (int) ($row['late'] ?? 0)];
    }

    /**
     * Prévision en dollars, jour par jour sur $days jours à partir de demain : entrées attendues (reste à payer des factures
     * à échéance ce jour) et échéancier non réglé. @return list<array{day: string, in: float, out: float}>
     */
    public function dailyForecast(int $days): array
    {
        $start = date('Y-m-d', strtotime('+1 day'));
        $end = date('Y-m-d', strtotime("+$days days"));
        $flows = [];
        foreach ($this->expectedReceipts($start, $end) as $r) {
            $flows[$r['day']]['in'] = ($flows[$r['day']]['in'] ?? 0) + $r['amount'];
        }
        foreach ($this->openPlanned($end) as $p) {
            $day = max($p['due_on'], $start);
            $flows[$day][$p['direction']] = ($flows[$day][$p['direction']] ?? 0) + $p['amount_usd'];
        }
        $out = [];
        for ($i = 1; $i <= $days; $i++) {
            $day = date('Y-m-d', strtotime("+$i days"));
            $out[] = ['day' => $day, 'in' => round($flows[$day]['in'] ?? 0, 2), 'out' => round($flows[$day]['out'] ?? 0, 2)];
        }

        return $out;
    }

    /** Reste à payer des réservations dont la facture arrive à échéance entre deux dates. @return list<array{day: string, amount: float}> */
    /**
     * Détail d'une journée pour la fenêtre du graphique de liquidité.
     * Jour passé ou aujourd'hui : mouvements réels de tous les comptes. Jour futur : factures clients arrivant à échéance
     * (reste à payer) et échéances prévues ; le premier jour de prévision reprend aussi les échéances en retard.
     * @return array{movements: list<array>, receipts: list<array>, planned: list<array>}
     */
    public function dayDetail(string $day): array
    {
        if ($day <= date('Y-m-d')) {
            return ['movements' => $this->db->fetchAll('SELECT ' . self::SELECT . ' FROM ' . self::FROM . ' WHERE m.moved_on = :d AND ' . $this->own('a') . ' ORDER BY m.id', ['d' => $day]),
                'receipts' => [], 'planned' => []];
        }
        $first = $day === date('Y-m-d', strtotime('+1 day'));

        return [
            'movements' => [],
            'receipts' => $this->db->fetchAll(
                "SELECT i.reference, c.name AS customer, r.reference AS reservation, ROUND(r.total - r.paid_amount, 2) AS amount
                   FROM reservations r JOIN invoices i ON i.reservation_id = r.id JOIN customers c ON c.id = r.customer_id
                  WHERE r.status <> 'cancelled' AND r.total > r.paid_amount AND i.due_on = :d AND " . $this->scope->sql('r.warehouse_id') . ' ORDER BY amount DESC',
                ['d' => $day]
            ),
            'planned' => $this->inDollars($this->db->fetchAll('SELECT ' . self::PLANNED_SELECT . ' WHERE p.movement_id IS NULL AND ' . $this->ownPlanned() . ' AND ' . ($first ? 'p.due_on <= :d' : 'p.due_on = :d') . ' ORDER BY p.due_on, p.id', ['d' => $day])),
        ];
    }

    public function expectedReceipts(string $from, string $to): array
    {
        return array_map(static fn (array $r): array => ['day' => (string) $r['d'], 'amount' => round((float) $r['a'], 2)], $this->db->fetchAll(
            "SELECT i.due_on AS d, SUM(r.total - r.paid_amount) AS a FROM reservations r JOIN invoices i ON i.reservation_id = r.id
              WHERE r.status <> 'cancelled' AND r.total > r.paid_amount AND i.due_on BETWEEN :f AND :t AND " . $this->scope->sql('r.warehouse_id') . ' GROUP BY i.due_on',
            ['f' => $from, 't' => $to]
        ));
    }

    // ------------------------------------------------------------------ Échéancier

    private const PLANNED_SELECT = "p.*, ps.name AS site_name, a.name AS account_name, a.code AS account_code, m.reference AS movement_reference,
        CONCAT(u.first_name, ' ', u.last_name) AS user_name
        FROM treasury_planned p JOIN sites ps ON ps.id = p.site_id LEFT JOIN treasury_accounts a ON a.id = p.account_id
        LEFT JOIN treasury_movements m ON m.id = p.movement_id LEFT JOIN users u ON u.id = p.created_by";

    /** Ajoute amount_usd aux échéances : leur montant en dollars, au taux d'aujourd'hui. */
    private function inDollars(array $planned): array
    {
        $rates = $this->rates();

        return array_map(static fn (array $p): array => $p + ['amount_usd' => $rates->usd($p['currency'], (float) $p['amount'], date('Y-m-d'))], $planned);
    }

    /** Échéances non réglées jusqu'à $to (les retards compris). @return list<array> */
    public function openPlanned(string $to): array
    {
        return $this->inDollars($this->db->fetchAll('SELECT ' . self::PLANNED_SELECT . ' WHERE p.movement_id IS NULL AND p.due_on <= :t AND ' . $this->ownPlanned() . ' ORDER BY p.due_on, p.id', ['t' => $to]));
    }

    /** @param string $status open | settled @return list<array> */
    public function planned(string $status, ?string $direction = null): array
    {
        $where = $status === 'settled' ? 'p.movement_id IS NOT NULL AND p.settled_on >= CURDATE() - INTERVAL 90 DAY' : 'p.movement_id IS NULL';
        $where .= ' AND ' . $this->ownPlanned();
        $params = [];
        if ($direction !== null) {
            $where .= ' AND p.direction = :dir';
            $params['dir'] = $direction;
        }

        return $this->inDollars($this->db->fetchAll('SELECT ' . self::PLANNED_SELECT . " WHERE $where ORDER BY " . ($status === 'settled' ? 'p.settled_on DESC, p.id DESC' : 'p.due_on, p.id'), $params));
    }

    public function findPlanned(int $id): ?array
    {
        return $this->db->fetchOne('SELECT ' . self::PLANNED_SELECT . ' WHERE p.id = :id AND ' . $this->ownPlanned(true), ['id' => $id]);
    }

    public function insertPlanned(array $p): int
    {
        return $this->db->insert(
            'INSERT INTO treasury_planned (site_id, direction, category, label, counterpart, amount, currency, due_on, account_id, recurrence, created_by)
             VALUES (:site_id, :direction, :category, :label, :counterpart, :amount, :currency, :due_on, :account_id, :recurrence, :created_by)',
            $p
        );
    }

    public function settlePlanned(int $id, int $movementId, string $day): void
    {
        $this->db->execute('UPDATE treasury_planned SET movement_id = :m, settled_on = :d WHERE id = :id AND movement_id IS NULL', ['m' => $movementId, 'd' => $day, 'id' => $id]);
    }

    public function deletePlanned(int $id): void
    {
        $this->db->execute('DELETE FROM treasury_planned WHERE id = :id AND movement_id IS NULL', ['id' => $id]);
    }

    // ------------------------------------------------------------------ Position de trésorerie

    /**
     * Position sur $days jours à partir d'aujourd'hui. Aujourd'hui : mouvements réels, plus les échéances en retard ;
     * jours suivants : échéancier et factures à échéance. Par compte, détaillé par catégorie ; ce qui n'a pas de compte
     * (encaissements clients attendus, échéances sans compte) est regroupé à part, en dollars. Chaque compte est dans sa
     * monnaie ; factor : dollars pour une unité, au taux d'aujourd'hui, qui sert à tous les totaux.
     *
     * @return array{days: list<string>, accounts: list<array>, unassigned: array, totals: array<string, float>, opening: float, closing: float, overdue_receipts: float}
     */
    public function position(int $days): array
    {
        $today = date('Y-m-d');
        $end = date('Y-m-d', strtotime('+' . ($days - 1) . ' days'));
        $dayList = [];
        for ($i = 0; $i < $days; $i++) {
            $dayList[] = date('Y-m-d', strtotime("+$i days"));
        }
        $rates = $this->rates();
        $accounts = [];
        foreach ($this->accounts(true) as $a) {
            $accounts[(int) $a['id']] = ['id' => (int) $a['id'], 'code' => $a['code'], 'name' => $a['name'], 'kind' => $a['kind'], 'currency' => $a['currency'],
                'factor' => $rates->factor($a['currency'], $today),
                'opening' => round((float) $a['balance'] - (float) $a['today_in'] + (float) $a['today_out'], 2), 'cells' => [], 'rows' => []];
        }
        $unassigned = ['cells' => [], 'rows' => []];
        $add = static function (array &$group, string $category, string $day, float $amount): void {
            $group['cells'][$day] = round(($group['cells'][$day] ?? 0) + $amount, 2);
            $group['rows'][$category][$day] = round(($group['rows'][$category][$day] ?? 0) + $amount, 2);
        };
        foreach ($this->db->fetchAll('SELECT account_id, category, SUM(amount) AS a FROM treasury_movements WHERE moved_on = :d GROUP BY account_id, category', ['d' => $today]) as $r) {
            if (isset($accounts[(int) $r['account_id']])) {
                $add($accounts[(int) $r['account_id']], (string) $r['category'], $today, (float) $r['a']);
            }
        }
        foreach ($this->openPlanned($end) as $p) {
            $day = max((string) $p['due_on'], $today);
            $sign = $p['direction'] === 'out' ? -1 : 1;
            if ($p['account_id'] !== null && isset($accounts[(int) $p['account_id']])) {
                $add($accounts[(int) $p['account_id']], (string) $p['category'], $day, $sign * (float) $p['amount']);
            } else {
                $add($unassigned, (string) $p['category'], $day, $sign * $p['amount_usd']);
            }
        }
        foreach ($this->expectedReceipts($today, $end) as $r) {
            $add($unassigned, 'customer_payment', $r['day'], $r['amount']);
        }
        $totals = [];
        foreach ($dayList as $d) {
            $totals[$d] = round(array_sum(array_map(static fn (array $a): float => ($a['cells'][$d] ?? 0.0) * $a['factor'], $accounts)) + ($unassigned['cells'][$d] ?? 0), 2);
        }
        foreach ($accounts as &$a) {
            $a['closing'] = round($a['opening'] + array_sum($a['cells']), 2);
        }
        unset($a);
        $opening = round(array_sum(array_map(static fn (array $a): float => $a['opening'] * $a['factor'], $accounts)), 2);
        $overdue = (float) $this->db->fetchValue(
            "SELECT COALESCE(SUM(r.total - r.paid_amount), 0) FROM reservations r JOIN invoices i ON i.reservation_id = r.id
              WHERE r.status <> 'cancelled' AND r.total > r.paid_amount AND i.due_on < CURDATE() AND " . $this->scope->sql('r.warehouse_id')
        );

        return ['days' => $dayList, 'accounts' => array_values($accounts), 'unassigned' => $unassigned, 'totals' => $totals,
            'opening' => $opening, 'closing' => round($opening + array_sum($totals), 2), 'overdue_receipts' => round($overdue, 2)];
    }

    // ------------------------------------------------------------------ Soldes entre sites

    /**
     * Ce que chaque site doit aux autres, en dollars, sur une période (bornes facultatives) :
     *  - encaissement pour un autre site : un compte du site B reçoit le paiement d'une facture du site A → B doit à A ;
     *  - virement entre sites : A envoie de l'argent à B → B doit à A (un virement de B vers A règle donc la dette) ;
     *  - marchandise reçue d'un autre site (au coût) : donnée à titre d'information, hors solde.
     * Seules les paires qui touchent un site affiché sont rendues ; un utilisateur relié à des caisses n'y voit que les
     * encaissements et virements de ses caisses (les soldes portent alors sur elles seules).
     *
     * @return array{pairs: list<array>, operations: list<array>}
     */
    public function siteBalances(?string $from, ?string $to): array
    {
        $sites = array_column($this->db->fetchAll('SELECT id, name FROM sites'), 'name', 'id');
        $shown = $this->scope->siteIds();
        $period = static function (string $col) use ($from, $to, &$params): string {
            $sql = '';
            if ($from !== null) {
                $sql .= " AND $col >= :from";
                $params['from'] = $from;
            }
            if ($to !== null) {
                $sql .= " AND $col <= :to";
                $params['to'] = $to;
            }

            return $sql;
        };
        $ops = [];
        // debtor : site qui doit ; creditor : site à qui il doit.
        $params = [];
        foreach ($this->db->fetchAll("SELECT m.id, m.reference, m.moved_on, m.amount_usd AS amount, a.site_id AS debtor, w.site_id AS creditor, i.id AS invoice_id, i.reference AS invoice, a.id AS account_id, a.name AS account
               FROM treasury_movements m JOIN treasury_accounts a ON a.id = m.account_id JOIN reservations r ON r.id = m.reservation_id
               JOIN warehouses w ON w.id = r.warehouse_id LEFT JOIN invoices i ON i.reservation_id = r.id
              WHERE m.category = 'customer_payment' AND a.site_id <> w.site_id" . $period('m.moved_on') . ' ORDER BY m.moved_on, m.id', $params) as $r) {
            if (!$this->scope->allowsAccount((int) $r['account_id'])) {
                continue;
            }
            $ops[] = ['kind' => 'collect', 'day' => $r['moved_on'], 'reference' => $r['invoice'] ?? $r['reference'], 'detail' => $r['account'],
                'link' => $r['invoice_id'] ? '/invoices/' . $r['invoice_id'] : '/treasury/movements/' . $r['id'],
                'debtor' => (int) $r['debtor'], 'creditor' => (int) $r['creditor'], 'amount' => round((float) $r['amount'], 2)];
        }
        $params = [];
        foreach ($this->db->fetchAll("SELECT m.id, m.reference, m.moved_on, -m.amount_usd AS amount, a.site_id AS sender, la.site_id AS receiver, a.name AS from_account, la.name AS to_account,
                    a.id AS from_id, la.id AS to_id, l.id AS in_id
               FROM treasury_movements m JOIN treasury_accounts a ON a.id = m.account_id
               JOIN treasury_movements l ON l.id = m.linked_id JOIN treasury_accounts la ON la.id = l.account_id
              WHERE m.type = 'transfer_out' AND a.site_id <> la.site_id" . $period('m.moved_on') . ' ORDER BY m.moved_on, m.id', $params) as $r) {
            $sent = $this->scope->allowsAccount((int) $r['from_id']);
            if (!$sent && !$this->scope->allowsAccount((int) $r['to_id'])) {
                continue;
            }
            $ops[] = ['kind' => 'transfer', 'day' => $r['moved_on'], 'reference' => $r['reference'], 'detail' => $r['from_account'] . ' → ' . $r['to_account'],
                'link' => '/treasury/movements/' . ($sent ? $r['id'] : $r['in_id']), 'debtor' => (int) $r['receiver'], 'creditor' => (int) $r['sender'], 'amount' => round((float) $r['amount'], 2)];
        }
        $params = [];
        foreach ($this->db->fetchAll("SELECT t.id, t.reference, t.received_on, wf.site_id AS sender, wt.site_id AS receiver,
                    SUM(l.received_quantity * l.unit_cost) AS amount
               FROM site_transfers t JOIN site_transfer_lines l ON l.transfer_id = t.id
               JOIN warehouses wf ON wf.id = t.from_warehouse_id JOIN warehouses wt ON wt.id = t.to_warehouse_id
              WHERE t.status = 'received'" . $period('t.received_on') . ' GROUP BY t.id ORDER BY t.received_on, t.id', $params) as $r) {
            $ops[] = ['kind' => 'goods', 'day' => $r['received_on'], 'reference' => $r['reference'], 'detail' => '',
                'link' => '/transfers/' . $r['id'], 'debtor' => (int) $r['receiver'], 'creditor' => (int) $r['sender'], 'amount' => round((float) $r['amount'], 2)];
        }
        if ($shown !== null) {
            $ops = array_values(array_filter($ops, static fn (array $o): bool => in_array($o['debtor'], $shown, true) || in_array($o['creditor'], $shown, true)));
        }

        // Paires : site a (plus petit identifiant) et site b ; montants signés « b doit à a ».
        $pairs = [];
        foreach ($ops as &$o) {
            $a = min($o['debtor'], $o['creditor']);
            $b = max($o['debtor'], $o['creditor']);
            $key = "$a-$b";
            $pairs[$key] ??= ['key' => $key, 'a' => $a, 'b' => $b, 'a_name' => $sites[$a] ?? '?', 'b_name' => $sites[$b] ?? '?',
                'collect_b' => 0.0, 'collect_a' => 0.0, 'sent_a' => 0.0, 'sent_b' => 0.0, 'goods_a' => 0.0, 'goods_b' => 0.0, 'count' => 0];
            $p = &$pairs[$key];
            $bOwes = $o['debtor'] === $b;
            match ($o['kind']) {
                // collect_b : encaissé par b pour a ; sent_a : envoyé par a à b ; goods_a : marchandise de a reçue par b.
                'collect' => $bOwes ? $p['collect_b'] += $o['amount'] : $p['collect_a'] += $o['amount'],
                'transfer' => $bOwes ? $p['sent_a'] += $o['amount'] : $p['sent_b'] += $o['amount'],
                'goods' => $bOwes ? $p['goods_a'] += $o['amount'] : $p['goods_b'] += $o['amount'],
            };
            $p['count']++;
            unset($p);
            $o['debtor_name'] = $sites[$o['debtor']] ?? '?';
            $o['creditor_name'] = $sites[$o['creditor']] ?? '?';
            $o['pair'] = $key;
        }
        unset($o);
        foreach ($pairs as &$p) {
            foreach (['collect_a', 'collect_b', 'sent_a', 'sent_b', 'goods_a', 'goods_b'] as $k) {
                $p[$k] = round($p[$k], 2);
            }
            // Solde : positif = b doit à a.
            $p['net'] = round($p['collect_b'] + $p['sent_a'] - $p['collect_a'] - $p['sent_b'], 2);
            $p['debtor'] = $p['net'] >= 0 ? $p['b'] : $p['a'];
            $p['creditor'] = $p['net'] >= 0 ? $p['a'] : $p['b'];
            $p['amount'] = abs($p['net']);
            $p['goods'] = round($p['goods_a'] - $p['goods_b'], 2);
        }
        unset($p);
        usort($pairs, static fn (array $x, array $y): int => $y['amount'] <=> $x['amount'] ?: strcmp($x['key'], $y['key']));

        return ['pairs' => $pairs, 'operations' => array_reverse($ops)];
    }

    /** Compte actif en dollars d'un site, pour un règlement entre sites : caisse d'abord. */
    public function siteAccount(int $siteId): ?int
    {
        $v = $this->db->fetchValue("SELECT id FROM treasury_accounts WHERE site_id = :s AND is_active = 1 AND currency = 'USD' ORDER BY FIELD(kind, 'cash', 'mobile', 'bank'), id LIMIT 1", ['s' => $siteId]);

        return $v !== null && $v !== false ? (int) $v : null;
    }

    /** @return array{0: list<string>, 1: array<string, mixed>} */
    private function conditions(array $filters): array
    {
        $where = [$this->own('a')];
        $params = [];
        foreach (['account_id' => 'm.account_id', 'type' => 'm.type', 'category' => 'm.category'] as $key => $column) {
            if (!empty($filters[$key])) {
                $where[] = "$column = :f_$key";
                $params["f_$key"] = $filters[$key];
            }
        }
        if (($filters['direction'] ?? null) === 'in') {
            $where[] = 'm.amount > 0';
        } elseif (($filters['direction'] ?? null) === 'out') {
            $where[] = 'm.amount < 0';
        }
        if (($filters['proof'] ?? null) === 'without') {
            $where[] = "m.proof_file IS NULL AND m.type = 'out'";
        } elseif (($filters['proof'] ?? null) === 'with') {
            $where[] = 'm.proof_file IS NOT NULL';
        }
        foreach (['from' => '>=', 'to' => '<='] as $key => $op) {
            if (!empty($filters[$key])) {
                $where[] = "m.moved_on $op :f_$key";
                $params["f_$key"] = $filters[$key];
            }
        }

        return [$where, $params];
    }
}
