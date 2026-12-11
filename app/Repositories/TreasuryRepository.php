<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\DataTableRequest;
use App\Domain\Treasury;

/** Comptes de trésorerie, mouvements, clôtures de caisse et rapports. Écritures dans la transaction de TreasuryService. */
final class TreasuryRepository extends Repository
{
    public const SORTABLE = [
        'moved_on' => 'm.moved_on',
        'reference' => 'm.reference',
        'account_name' => 'a.name',
        'type' => 'm.type',
        'category' => 'm.category',
        'amount' => 'm.amount',
        'balance_after' => 'm.balance_after',
        'user_name' => 'u.last_name',
    ];

    /** Répertoire des comptes : tri fait en PHP sur les champs calculés (peu de lignes). */
    public const ACCOUNT_SORTABLE = [
        'name' => 'name', 'kind' => 'kind', 'number' => 'number', 'balance' => 'balance',
        'today_in' => 'today_in', 'today_out' => 'today_out', 'movements' => 'movements',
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

    private const SELECT = "m.id, m.reference, m.account_id, m.type, m.category, m.amount, m.balance_after,
        ROUND(m.balance_after - m.amount, 2) AS balance_before, m.moved_on, m.label, m.counterpart, m.document,
        m.supplier_id, m.reservation_id, m.payment_id, m.linked_id, m.closing_id, m.created_at,
        (m.proof_file IS NOT NULL) AS has_proof, m.proof_name, m.proof_at,
        a.code AS account_code, a.name AS account_name, a.kind AS account_kind, s.name AS supplier_name, r.reference AS reservation_reference,
        l.reference AS linked_reference, la.name AS linked_account, cc.reference AS closing_reference,
        CONCAT(u.first_name, ' ', u.last_name) AS user_name";

    private const FROM = 'treasury_movements m
        JOIN treasury_accounts a ON a.id = m.account_id
        LEFT JOIN suppliers s ON s.id = m.supplier_id
        LEFT JOIN reservations r ON r.id = m.reservation_id
        LEFT JOIN treasury_movements l ON l.id = m.linked_id
        LEFT JOIN treasury_accounts la ON la.id = l.account_id
        LEFT JOIN cash_closings cc ON cc.id = m.closing_id
        LEFT JOIN users u ON u.id = m.created_by';

    // ------------------------------------------------------------------ Comptes

    /** @return list<array> comptes, actifs d'abord, avec les entrées et sorties du jour */
    public function accounts(bool $activeOnly = false): array
    {
        return $this->db->fetchAll(
            'SELECT a.*, COALESCE(SUM(IF(m.amount > 0, m.amount, 0)), 0) AS today_in, COALESCE(SUM(IF(m.amount < 0, -m.amount, 0)), 0) AS today_out,
                    (SELECT MAX(c.closed_on) FROM cash_closings c WHERE c.account_id = a.id) AS last_closing,
                    (SELECT COUNT(*) FROM treasury_movements x WHERE x.account_id = a.id) AS movements
               FROM treasury_accounts a
               LEFT JOIN treasury_movements m ON m.account_id = a.id AND m.moved_on = CURDATE()'
            . ($activeOnly ? ' WHERE a.is_active = 1' : '') . '
              GROUP BY a.id ORDER BY a.is_active DESC, FIELD(a.kind, \'cash\', \'mobile\', \'bank\'), a.name'
        );
    }

    public function account(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM treasury_accounts WHERE id = :id', ['id' => $id]);
    }

    public function lockAccount(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM treasury_accounts WHERE id = :id FOR UPDATE', ['id' => $id]);
    }

    /** Premier compte actif d'une nature (encaissement automatique d'un paiement client). */
    public function defaultAccount(string $kind): ?array
    {
        return $this->db->fetchOne(
            "SELECT * FROM treasury_accounts WHERE is_active = 1 ORDER BY kind = :k DESC, kind = 'cash' DESC, id LIMIT 1",
            ['k' => $kind]
        );
    }

    public function codeExists(string $code, ?int $exceptId): bool
    {
        return (bool) $this->db->fetchValue('SELECT COUNT(*) FROM treasury_accounts WHERE code = :c AND id <> :id', ['c' => $code, 'id' => $exceptId ?? 0]);
    }

    public function createAccount(array $a): int
    {
        return $this->db->insert(
            'INSERT INTO treasury_accounts (code, name, kind, number, opening_balance, opened_on, balance, is_active)
             VALUES (:code, :name, :kind, :number, :opening_balance, :opened_on, :opening_balance2, :is_active)',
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

    public function nextReference(string $prefix, string $table, string $day): string
    {
        $prefix .= '-' . date('Y', (int) strtotime($day)) . '-';
        $last = (int) $this->db->fetchValue(
            "SELECT COALESCE(MAX(CAST(SUBSTRING(reference, :l) AS UNSIGNED)), 0) FROM $table WHERE reference LIKE :p",
            ['l' => strlen($prefix) + 1, 'p' => $prefix . '%']
        );

        return $prefix . sprintf('%04d', $last + 1);
    }

    public function insertMovement(array $m): int
    {
        $m += ['label' => null, 'counterpart' => null, 'document' => null, 'supplier_id' => null, 'reservation_id' => null, 'payment_id' => null, 'linked_id' => null, 'closing_id' => null];

        return $this->db->insert(
            'INSERT INTO treasury_movements (reference, account_id, type, category, amount, balance_after, moved_on, label, counterpart, document,
                                             supplier_id, reservation_id, payment_id, linked_id, closing_id, created_by)
             VALUES (:reference, :account_id, :type, :category, :amount, :balance_after, :moved_on, :label, :counterpart, :document,
                     :supplier_id, :reservation_id, :payment_id, :linked_id, :closing_id, :created_by)',
            $m
        );
    }

    public function link(int $id, int $linkedId): void
    {
        $this->db->execute('UPDATE treasury_movements SET linked_id = :l WHERE id = :id', ['l' => $linkedId, 'id' => $id]);
    }

    public function find(int $id): ?array
    {
        return $this->db->fetchOne('SELECT ' . self::SELECT . ', m.proof_file, m.proof_mime FROM ' . self::FROM . ' WHERE m.id = :id', ['id' => $id]);
    }

    public function setProof(int $id, string $file, string $name, string $mime, ?int $userId): void
    {
        $this->db->execute('UPDATE treasury_movements SET proof_file = :f, proof_name = :n, proof_mime = :m, proof_at = NOW(), proof_by = :u WHERE id = :id',
            ['f' => $file, 'n' => $name, 'm' => $mime, 'u' => $userId, 'id' => $id]);
    }

    /** Filtres : account_id, type, category, direction (in | out), proof (with | without), from, to. */
    public function datatable(DataTableRequest $dt, array $filters): array
    {
        [$where, $params] = self::conditions($filters);

        return $this->paginate($dt, self::SELECT, self::FROM, [], [], $where, $params, ['m.reference', 'm.label', 'm.counterpart', 'm.document', 'r.reference', 's.name']);
    }

    /** @return array{count: int, in: float, out: float, net: float} totaux des mouvements filtrés */
    public function totals(array $filters): array
    {
        [$where, $params] = self::conditions($filters);
        $row = $this->db->fetchOne('SELECT COUNT(*) AS n, COALESCE(SUM(IF(m.amount > 0, m.amount, 0)), 0) AS i, COALESCE(SUM(IF(m.amount < 0, -m.amount, 0)), 0) AS o
            FROM ' . self::FROM . ' WHERE ' . implode(' AND ', $where ?: ['1=1']), $params) ?? [];
        $in = round((float) ($row['i'] ?? 0), 2);
        $out = round((float) ($row['o'] ?? 0), 2);

        return ['count' => (int) ($row['n'] ?? 0), 'in' => $in, 'out' => $out, 'net' => round($in - $out, 2)];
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

    /** Solde total jour par jour sur $days jours (courbe de la page Trésorerie). @return list<array{day: string, balance: float}> */
    public function dailyBalances(int $days): array
    {
        $start = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
        $base = (float) $this->db->fetchValue(
            'SELECT COALESCE(SUM(opening_balance), 0) + COALESCE((SELECT SUM(amount) FROM treasury_movements WHERE moved_on < :s), 0) FROM treasury_accounts',
            ['s' => $start]
        );
        $changes = [];
        foreach ($this->db->fetchAll('SELECT moved_on AS d, SUM(amount) AS a FROM treasury_movements WHERE moved_on >= :s GROUP BY moved_on', ['s' => $start]) as $r) {
            $changes[(string) $r['d']] = (float) $r['a'];
        }
        $out = [];
        for ($i = 0; $i < $days; $i++) {
            $day = date('Y-m-d', strtotime("$start +$i days"));
            $base += $changes[$day] ?? 0.0;
            $out[] = ['day' => $day, 'balance' => round($base, 2)];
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
        $where = [];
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
                a.name AS account_name, CONCAT(u.first_name, ' ', u.last_name) AS user_name",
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
     * Relevé de chaque compte sur la période : solde de début, entrées, sorties, solde de fin.
     *
     * @return list<array{id: int, code: string, name: string, kind: string, opening: float, in: float, out: float, closing: float, count: int}>
     */
    public function statement(string $from, string $to): array
    {
        $rows = $this->db->fetchAll(
            'SELECT a.id, a.code, a.name, a.kind,
                    a.opening_balance + COALESCE(SUM(IF(m.moved_on < :f1, m.amount, 0)), 0) AS opening,
                    COALESCE(SUM(IF(m.moved_on BETWEEN :f2 AND :t1 AND m.amount > 0, m.amount, 0)), 0) AS `in`,
                    COALESCE(SUM(IF(m.moved_on BETWEEN :f3 AND :t2 AND m.amount < 0, -m.amount, 0)), 0) AS `out`,
                    COALESCE(SUM(IF(m.moved_on BETWEEN :f4 AND :t3, 1, 0)), 0) AS n
               FROM treasury_accounts a LEFT JOIN treasury_movements m ON m.account_id = a.id
              GROUP BY a.id ORDER BY FIELD(a.kind, \'cash\', \'mobile\', \'bank\'), a.name',
            ['f1' => $from, 'f2' => $from, 'f3' => $from, 'f4' => $from, 't1' => $to, 't2' => $to, 't3' => $to]
        );

        return array_map(static function (array $r): array {
            $opening = round((float) $r['opening'], 2);
            $in = round((float) $r['in'], 2);
            $out = round((float) $r['out'], 2);

            return ['id' => (int) $r['id'], 'code' => $r['code'], 'name' => $r['name'], 'kind' => $r['kind'], 'opening' => $opening, 'in' => $in, 'out' => $out,
                'closing' => round($opening + $in - $out, 2), 'count' => (int) $r['n']];
        }, $rows);
    }

    /**
     * Entrées et sorties par catégorie et par mois (virements internes exclus : ils ne font que déplacer l'argent).
     *
     * @return list<array{category: string, month: string, in: float, out: float}>
     */
    public function byCategory(string $from, string $to, ?int $accountId): array
    {
        $params = ['f' => $from, 't' => $to];
        $account = '';
        if ($accountId) {
            $account = ' AND m.account_id = :a';
            $params['a'] = $accountId;
        }

        return array_map(static fn (array $r): array => ['category' => (string) $r['category'], 'month' => (string) $r['month'],
            'in' => round((float) $r['i'], 2), 'out' => round((float) $r['o'], 2)],
            $this->db->fetchAll(
                "SELECT m.category, DATE_FORMAT(m.moved_on, '%Y-%m') AS month, SUM(IF(m.amount > 0, m.amount, 0)) AS i, SUM(IF(m.amount < 0, -m.amount, 0)) AS o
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
              WHERE r.status <> 'cancelled' AND r.total > r.paid_amount"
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
     * @return list<array{id: int, name: string, last_closing: ?string, open_days: ?int, month_gap: float, month_closings: int}>
     */
    public function cashStatus(): array
    {
        $rows = $this->db->fetchAll(
            "SELECT a.id, a.name, a.opened_on, MAX(c.closed_on) AS last_closing,
                    COALESCE(SUM(IF(c.closed_on >= DATE_FORMAT(CURDATE(), '%Y-%m-01'), c.difference, 0)), 0) AS month_gap,
                    COALESCE(SUM(IF(c.closed_on >= DATE_FORMAT(CURDATE(), '%Y-%m-01'), 1, 0)), 0) AS month_closings
               FROM treasury_accounts a LEFT JOIN cash_closings c ON c.account_id = a.id
              WHERE a.kind = 'cash' AND a.is_active = 1 GROUP BY a.id ORDER BY a.name"
        );
        $yesterday = strtotime('yesterday');

        return array_map(static function (array $r) use ($yesterday): array {
            // Jours à clôturer : du lendemain de la dernière clôture jusqu'à hier.
            $open = null;
            if ($r['last_closing']) {
                $from = strtotime($r['last_closing'] . ' +1 day');
                $open = $from > $yesterday ? 0 : (int) round(($yesterday - $from) / 86400) + 1;
            }

            return ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'last_closing' => $r['last_closing'], 'open_days' => $open,
                'month_gap' => round((float) $r['month_gap'], 2), 'month_closings' => (int) $r['month_closings']];
        }, $rows);
    }

    /** @return array{count: int, amount: float, overdue: int} dépenses sans justificatif ; overdue : au-delà du délai de grâce */
    public function missingProofs(int $graceDays): array
    {
        $row = $this->db->fetchOne(
            "SELECT COUNT(*) AS n, COALESCE(SUM(-amount), 0) AS a, COALESCE(SUM(moved_on < CURDATE() - INTERVAL $graceDays DAY), 0) AS late
               FROM treasury_movements WHERE type = 'out' AND proof_file IS NULL"
        ) ?? [];

        return ['count' => (int) ($row['n'] ?? 0), 'amount' => round((float) ($row['a'] ?? 0), 2), 'overdue' => (int) ($row['late'] ?? 0)];
    }

    /**
     * Prévision jour par jour sur $days jours à partir de demain : entrées attendues (reste à payer des factures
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
            $flows[$day][$p['direction']] = ($flows[$day][$p['direction']] ?? 0) + (float) $p['amount'];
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
            return ['movements' => $this->db->fetchAll('SELECT ' . self::SELECT . ' FROM ' . self::FROM . ' WHERE m.moved_on = :d ORDER BY m.id', ['d' => $day]),
                'receipts' => [], 'planned' => []];
        }
        $first = $day === date('Y-m-d', strtotime('+1 day'));

        return [
            'movements' => [],
            'receipts' => $this->db->fetchAll(
                "SELECT i.reference, c.name AS customer, r.reference AS reservation, ROUND(r.total - r.paid_amount, 2) AS amount
                   FROM reservations r JOIN invoices i ON i.reservation_id = r.id JOIN customers c ON c.id = r.customer_id
                  WHERE r.status <> 'cancelled' AND r.total > r.paid_amount AND i.due_on = :d ORDER BY amount DESC",
                ['d' => $day]
            ),
            'planned' => $this->db->fetchAll('SELECT ' . self::PLANNED_SELECT . ' WHERE p.movement_id IS NULL AND ' . ($first ? 'p.due_on <= :d' : 'p.due_on = :d') . ' ORDER BY p.due_on, p.id', ['d' => $day]),
        ];
    }

    public function expectedReceipts(string $from, string $to): array
    {
        return array_map(static fn (array $r): array => ['day' => (string) $r['d'], 'amount' => round((float) $r['a'], 2)], $this->db->fetchAll(
            "SELECT i.due_on AS d, SUM(r.total - r.paid_amount) AS a FROM reservations r JOIN invoices i ON i.reservation_id = r.id
              WHERE r.status <> 'cancelled' AND r.total > r.paid_amount AND i.due_on BETWEEN :f AND :t GROUP BY i.due_on",
            ['f' => $from, 't' => $to]
        ));
    }

    // ------------------------------------------------------------------ Échéancier

    private const PLANNED_SELECT = "p.*, a.name AS account_name, a.code AS account_code, m.reference AS movement_reference,
        CONCAT(u.first_name, ' ', u.last_name) AS user_name
        FROM treasury_planned p LEFT JOIN treasury_accounts a ON a.id = p.account_id
        LEFT JOIN treasury_movements m ON m.id = p.movement_id LEFT JOIN users u ON u.id = p.created_by";

    /** Échéances non réglées jusqu'à $to (les retards compris). @return list<array> */
    public function openPlanned(string $to): array
    {
        return $this->db->fetchAll('SELECT ' . self::PLANNED_SELECT . ' WHERE p.movement_id IS NULL AND p.due_on <= :t ORDER BY p.due_on, p.id', ['t' => $to]);
    }

    /** @param string $status open | settled @return list<array> */
    public function planned(string $status, ?string $direction = null): array
    {
        $where = $status === 'settled' ? 'p.movement_id IS NOT NULL AND p.settled_on >= CURDATE() - INTERVAL 90 DAY' : 'p.movement_id IS NULL';
        $params = [];
        if ($direction !== null) {
            $where .= ' AND p.direction = :dir';
            $params['dir'] = $direction;
        }

        return $this->db->fetchAll('SELECT ' . self::PLANNED_SELECT . " WHERE $where ORDER BY " . ($status === 'settled' ? 'p.settled_on DESC, p.id DESC' : 'p.due_on, p.id'), $params);
    }

    public function findPlanned(int $id): ?array
    {
        return $this->db->fetchOne('SELECT ' . self::PLANNED_SELECT . ' WHERE p.id = :id', ['id' => $id]);
    }

    public function insertPlanned(array $p): int
    {
        return $this->db->insert(
            'INSERT INTO treasury_planned (direction, category, label, counterpart, amount, due_on, account_id, recurrence, created_by)
             VALUES (:direction, :category, :label, :counterpart, :amount, :due_on, :account_id, :recurrence, :created_by)',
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
     * (encaissements clients attendus, échéances sans compte) est regroupé à part.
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
        $accounts = [];
        foreach ($this->accounts(true) as $a) {
            $accounts[(int) $a['id']] = ['id' => (int) $a['id'], 'code' => $a['code'], 'name' => $a['name'], 'kind' => $a['kind'],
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
            $amount = $p['direction'] === 'out' ? -(float) $p['amount'] : (float) $p['amount'];
            if ($p['account_id'] !== null && isset($accounts[(int) $p['account_id']])) {
                $add($accounts[(int) $p['account_id']], (string) $p['category'], $day, $amount);
            } else {
                $add($unassigned, (string) $p['category'], $day, $amount);
            }
        }
        foreach ($this->expectedReceipts($today, $end) as $r) {
            $add($unassigned, 'customer_payment', $r['day'], $r['amount']);
        }
        $totals = [];
        foreach ($dayList as $d) {
            $totals[$d] = round(array_sum(array_map(static fn (array $a): float => $a['cells'][$d] ?? 0.0, $accounts)) + ($unassigned['cells'][$d] ?? 0), 2);
        }
        foreach ($accounts as &$a) {
            $a['closing'] = round($a['opening'] + array_sum($a['cells']), 2);
        }
        unset($a);
        $opening = round(array_sum(array_column($accounts, 'opening')), 2);
        $overdue = (float) $this->db->fetchValue(
            "SELECT COALESCE(SUM(r.total - r.paid_amount), 0) FROM reservations r JOIN invoices i ON i.reservation_id = r.id
              WHERE r.status <> 'cancelled' AND r.total > r.paid_amount AND i.due_on < CURDATE()"
        );

        return ['days' => $dayList, 'accounts' => array_values($accounts), 'unassigned' => $unassigned, 'totals' => $totals,
            'opening' => $opening, 'closing' => round($opening + array_sum($totals), 2), 'overdue_receipts' => round($overdue, 2)];
    }

    /** @return array{0: list<string>, 1: array<string, mixed>} */
    private static function conditions(array $filters): array
    {
        $where = [];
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
