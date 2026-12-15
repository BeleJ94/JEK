<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\DataTableRequest;
use App\Core\Database;
use App\Security\SiteScope;

/**
 * Factures clients. Une facture est créée depuis une réservation : ses lignes, ses totaux et ses paiements sont ceux
 * de la réservation (ReservationRepository) ; elle y ajoute son numéro, sa date et son échéance.
 *
 * Une facture peut être confiée à un compte de trésorerie d'un autre site pour encaissement (collect_account_id) :
 * ce site la voit alors dans ses listes et peut l'ouvrir et l'encaisser.
 */
final class InvoiceRepository extends Repository
{
    public function __construct(Database $db, private readonly SiteScope $scope)
    {
        parent::__construct($db);
    }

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
        r.total - r.paid_amount AS balance, r.paid_on, c.name AS customer_name, c.phone AS customer_phone, CONCAT(u.first_name, ' ', u.last_name) AS user_name,
        w.site_id AS origin_site_id, os.name AS origin_site, i.collect_account_id, i.collect_note, i.collect_at, ca.name AS collect_account, ca.site_id AS collect_site_id,
        cs.name AS collect_site, CONCAT(cu.first_name, ' ', cu.last_name) AS collect_user";

    private const FROM = 'invoices i
        JOIN reservations r ON r.id = i.reservation_id
        JOIN customers c ON c.id = r.customer_id
        LEFT JOIN users u ON u.id = i.created_by
        JOIN warehouses w ON w.id = r.warehouse_id
        JOIN sites os ON os.id = w.site_id
        LEFT JOIN treasury_accounts ca ON ca.id = i.collect_account_id
        LEFT JOIN sites cs ON cs.id = ca.site_id
        LEFT JOIN users cu ON cu.id = i.collect_by';

    /** Filtres : payment (paid | unpaid), collect (here : confiées à mes sites | away : confiées à un autre site), customer_id, from, to (date de facture), paid_from, paid_to (date d'un paiement). */
    public function datatable(DataTableRequest $dt, array $filters): array
    {
        [$where, $params] = $this->conditions($filters);

        return $this->paginate($dt, self::SELECT, self::FROM, [], [], $where, $params, ['i.reference', 'r.reference', 'c.name']);
    }

    /**
     * Totaux des factures correspondant aux filtres, sans celles des réservations annulées.
     *
     * @return array{count: int, amount: float, paid_amount: float, balance: float, unpaid: int}
     */
    public function totals(array $filters): array
    {
        [$where, $params] = $this->conditions($filters);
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
    private function conditions(array $filters): array
    {
        // Documents d'un dépôt affiché : App\Security\SiteScope.
        // … ou facture confiée pour encaissement à un compte d'un site affiché.
        // Un utilisateur relié à des caisses ne voit, parmi les factures confiées, que celles confiées à ses caisses.
        $where = [$this->scope->siteIds() === null ? '1=1' : '(' . $this->scope->sql('r.warehouse_id') . ' OR (' . $this->collectSql() . '))'];
        $params = [];
        if (($filters['collect'] ?? null) === 'here') {
            $where[] = 'i.collect_account_id IS NOT NULL AND ' . $this->collectSql();
        } elseif (($filters['collect'] ?? null) === 'away') {
            $where[] = 'i.collect_account_id IS NOT NULL AND ca.site_id <> w.site_id';
        }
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

    /** Hors des sites autorisés de l'utilisateur : introuvable (App\Security\SiteScope). */
    public function find(int $id): ?array
    {
        return $this->db->fetchOne('SELECT ' . self::SELECT . ' FROM ' . self::FROM . ' WHERE i.id = :id AND (' . $this->scope->allowedSql('r.warehouse_id') . ' OR (' . $this->collectSql(true) . '))', ['id' => $id]);
    }

    public function lock(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM invoices WHERE id = :id FOR UPDATE', ['id' => $id]);
    }

    public function setCollect(int $id, ?int $accountId, ?string $note, ?int $userId): void
    {
        $this->db->execute('UPDATE invoices SET collect_account_id = :a, collect_note = :n, collect_by = :u, collect_at = IF(:a2 IS NULL, NULL, NOW()) WHERE id = :id',
            ['a' => $accountId, 'a2' => $accountId, 'n' => $note, 'u' => $accountId === null ? null : $userId, 'id' => $id]);
    }

    /** Factures non soldées confiées à un compte de mes sites (pastille du menu, cloche). */
    public function toCollectCount(): int
    {
        return (int) $this->db->fetchValue("SELECT COUNT(*) FROM invoices i JOIN reservations r ON r.id = i.reservation_id
            JOIN warehouses w ON w.id = r.warehouse_id JOIN treasury_accounts ca ON ca.id = i.collect_account_id
            WHERE r.status <> 'cancelled' AND r.paid_on IS NULL AND r.total > r.paid_amount AND ca.site_id <> w.site_id AND " . $this->collectSql());
    }

    /** Compte qui a reçu la facture : d'un site affiché (ou autorisé) et, pour un caissier, l'une de ses caisses. */
    private function collectSql(bool $allowed = false): string
    {
        return ($allowed ? $this->scope->allowedSiteSql('ca.site_id') : $this->scope->siteSql('ca.site_id')) . ' AND ' . $this->scope->accountSql('ca.id');
    }

    public function existsFor(int $reservationId): bool
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM invoices WHERE reservation_id = :id', ['id' => $reservationId]) > 0;
    }


    public function insert(string $reference, int $reservationId, string $invoicedOn, ?string $dueOn, ?int $userId): int
    {
        return $this->db->insert(
            'INSERT INTO invoices (reference, reservation_id, invoiced_on, due_on, created_by) VALUES (:ref, :r, :d, :due, :u)',
            ['ref' => $reference, 'r' => $reservationId, 'd' => $invoicedOn, 'due' => $dueOn, 'u' => $userId]
        );
    }
}
