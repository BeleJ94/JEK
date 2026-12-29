<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\DataTableRequest;
use App\Core\Database;
use App\Security\SiteScope;

/**
 * Réservations des clients : en-tête (reservations), lignes d'articles (reservation_lines), paiements
 * (reservation_payments). Le répertoire donne une ligne par réservation ; le détail par article (« qui a réservé
 * quoi ») reste disponible à part ; les totaux se comptent toujours par réservation. Les écritures se font dans la transaction ouverte
 * par ReservationService.
 */
final class ReservationRepository extends Repository
{
    public function __construct(Database $db, private readonly SiteScope $scope)
    {
        parent::__construct($db);
    }

    /** Répertoire : une ligne par réservation. */
    public const SORTABLE = [
        'reference' => 'r.reference',
        'reserved_on' => 'r.reserved_on',
        'customer_name' => 'c.name',
        'items' => 'items',
        'warehouse_name' => 'w.name',
        'total' => 'r.total',
        'paid_amount' => 'r.paid_amount',
        'balance' => 'balance',
        'delivered_pct' => 'delivered_pct',
        'status' => 'r.status',
    ];

    /** Détail par article réservé (« qui a réservé cet article »). */
    public const LINE_SORTABLE = [
        'reference' => 'r.reference',
        'reserved_on' => 'r.reserved_on',
        'customer_name' => 'c.name',
        'product_name' => 'p.name',
        'warehouse_name' => 'w.name',
        'quantity' => 'l.quantity',
        'amount' => 'amount',
        'status' => 'r.status',
    ];

    /** Montant TTC d'une ligne : hors taxe (remise déduite) arrondi, puis TVA de la ligne. */
    public const LINE_AMOUNT = 'ROUND(ROUND((l.quantity - l.returned_quantity) * l.unit_price * (1 - l.discount / 100), 2) * (1 + l.tax_rate / 100), 2)';

    /** Livrable : entièrement payée, ou livraison à crédit autorisée. Même règle que Reservation::deliverable(). */
    private const READY = '(r.paid_on IS NOT NULL OR r.paid_amount >= r.total OR r.credit_at IS NOT NULL)';

    /** Reçus de caisse d'une réservation : « REC-2026-0001, REC-2026-0004 ». */
    private const RECEIPTS = "(SELECT GROUP_CONCAT(y.receipt ORDER BY y.id SEPARATOR ', ') FROM reservation_payments y WHERE y.reservation_id = r.id)";

    private const HEADER = "r.id, r.reference, r.customer_id, r.customer_ref, r.warehouse_id, r.reserved_on, r.due_on, r.total, r.paid_amount,
        r.total - r.paid_amount AS balance, r.status, r.paid_on, r.delivered_on, r.cancel_reason, r.notes, r.created_at,
        c.name AS customer_name, c.phone AS customer_phone, c.contact AS customer_contact, c.address AS customer_address, w.name AS warehouse_name,
        CONCAT(u.first_name, ' ', u.last_name) AS user_name, i.id AS invoice_id, i.reference AS invoice_reference,
        r.credit_at, r.credit_note, r.credit_reference, (SELECT CONCAT(cu.first_name, ' ', cu.last_name) FROM users cu WHERE cu.id = r.credit_by) AS credit_user,
        CASE WHEN r.paid_on IS NOT NULL OR r.paid_amount >= r.total THEN 'paid' WHEN r.paid_amount > 0 THEN 'partial' ELSE 'unpaid' END AS payment_state, " . self::READY . ' AS deliverable';

    private const HEADER_FROM = 'reservations r
        JOIN customers c ON c.id = r.customer_id
        JOIN warehouses w ON w.id = r.warehouse_id
        LEFT JOIN users u ON u.id = r.created_by
        LEFT JOIN invoices i ON i.reservation_id = r.id';

    private const LINE = ', l.id AS line_id, l.product_id, l.quantity, l.delivered_quantity, l.returned_quantity, l.quantity - l.delivered_quantity AS remaining, l.unit_price, l.discount, l.tax_rate, '
        . self::LINE_AMOUNT . ' AS amount, p.sku, p.name AS product_name, p.unit';

    private const LINE_FROM = ' JOIN reservation_lines l ON l.reservation_id = r.id JOIN products p ON p.id = l.product_id';

    /** Articles d'une réservation, en une phrase : « Savon 1 L, Éponge ». */
    private const ARTICLES = "(SELECT GROUP_CONCAT(p.name ORDER BY l.id SEPARATOR ', ') FROM reservation_lines l JOIN products p ON p.id = l.product_id WHERE l.reservation_id = r.id)";

    /**
     * Répertoire des réservations, une ligne par réservation : nombre d'articles (items) et leurs noms (articles), total,
     * payé, reste, part livrée en % (delivered_pct). Filtres : status, payment (paid | unpaid), customer_id, product_id,
     * warehouse_id, category_id, from, to.
     */
    public function datatable(DataTableRequest $dt, array $filters): array
    {
        [$where, $params] = $this->conditions($filters, true);

        return $this->paginate($dt, self::HEADER . ',
            (SELECT COUNT(*) FROM reservation_lines l WHERE l.reservation_id = r.id) AS items, ' . self::ARTICLES . ' AS articles,
            (SELECT ROUND(100 * SUM(l.delivered_quantity) / NULLIF(SUM(l.quantity), 0)) FROM reservation_lines l WHERE l.reservation_id = r.id) AS delivered_pct',
            self::HEADER_FROM, [], [], $where, $params, ['r.reference', 'c.name', 'r.customer_ref', 'r.notes', 'i.reference', self::ARTICLES]);
    }

    /** Tri de la liste « À livrer » : ready = livrables d'abord, puis la plus ancienne date prévue. */
    public const PENDING_SORTABLE = [
        'reference' => 'r.reference',
        'wanted_on' => 'wanted_on',
        'customer_name' => 'c.name',
        'warehouse_name' => 'w.name',
        'payment_state' => 'deliverable',
    ];

    /** Réservations en cours qui ont encore de la marchandise à remettre, avec le reste de chaque article (to_deliver). */
    public function pendingDatatable(DataTableRequest $dt): array
    {
        [$where, $params] = $this->conditions(['status' => 'open']);

        return $this->paginate($dt, self::HEADER . ", COALESCE(r.due_on, r.reserved_on) AS wanted_on, " . self::RECEIPTS . " AS receipts,
            (SELECT GROUP_CONCAT(CONCAT(p.name, '|', l.quantity - l.delivered_quantity, '|', p.unit) ORDER BY l.id SEPARATOR '\n')
               FROM reservation_lines l JOIN products p ON p.id = l.product_id WHERE l.reservation_id = r.id AND l.quantity > l.delivered_quantity) AS to_deliver",
            self::HEADER_FROM, [], [], $where, $params, ['r.reference', 'c.name', 'c.phone', 'i.reference', 'r.credit_reference', self::RECEIPTS, self::ARTICLES]);
    }

    /**
     * Réservations en cours à remettre, avec leurs lignes, pour la sortie « Vente » (movements/_sale) : livrables d'abord, puis
     * les plus anciennes. Aucun montant.
     *
     * @return list<array>
     */
    public function pendingSales(): array
    {
        [$where, $params] = $this->conditions(['status' => 'open']);
        $rows = $this->db->fetchAll('SELECT r.id, r.reference, r.warehouse_id, COALESCE(r.due_on, r.reserved_on) AS wanted_on, ' . self::READY . ' AS deliverable,
                c.name AS customer_name, c.phone AS customer_phone, i.reference AS invoice_reference, ' . self::RECEIPTS . ' AS receipts,
                IF(r.credit_at IS NULL OR r.paid_amount >= r.total, NULL, r.credit_reference) AS credit_reference, l.id AS line_id, l.quantity - l.delivered_quantity AS remaining, p.sku, p.name AS product_name, p.unit
            FROM ' . self::HEADER_FROM . self::LINE_FROM . '
            WHERE l.quantity > l.delivered_quantity AND ' . implode(' AND ', $where) . ' ORDER BY deliverable DESC, wanted_on, r.id, l.id', $params);
        $sales = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $sales[$id] ??= ['id' => $id, 'deliverable' => (bool) $row['deliverable'], 'lines' => []]
                + array_intersect_key($row, array_flip(['reference', 'warehouse_id', 'wanted_on', 'customer_name', 'customer_phone', 'invoice_reference', 'receipts', 'credit_reference']));
            $sales[$id]['lines'][] = array_intersect_key($row, array_flip(['line_id', 'remaining', 'sku', 'product_name', 'unit']));
        }

        return array_values($sales);
    }

    /** @return array{ready: int, waiting: int} réservations en cours livrables, et celles qui attendent le paiement ou l'accord */
    public function pendingCounts(): array
    {
        [$where, $params] = $this->conditions(['status' => 'open']);
        $row = $this->db->fetchOne('SELECT COUNT(*) AS n, COALESCE(SUM(' . self::READY . '), 0) AS ready FROM reservations r WHERE ' . implode(' AND ', $where), $params) ?? [];
        $ready = (int) ($row['ready'] ?? 0);

        return ['ready' => $ready, 'waiting' => (int) ($row['n'] ?? 0) - $ready];
    }

    /**
     * Ventes qui restent à payer (recette « Vente » de la trésorerie) : réservations des dépôts affichés, et factures d'un autre
     * site confiées à un de mes comptes (collect_account_id : le seul compte qui peut alors les encaisser, sinon null).
     *
     * @return list<array>
     */
    public function unpaidSales(): array
    {
        $own = $this->scope->sql('r.warehouse_id');

        return $this->db->fetchAll('SELECT r.id, r.reference, r.total - r.paid_amount AS balance, r.due_on, c.name AS customer_name, c.phone AS customer_phone,
                w.name AS warehouse_name, i.reference AS invoice_reference, IF(' . $own . ", NULL, i.collect_account_id) AS collect_account_id
            FROM reservations r JOIN customers c ON c.id = r.customer_id JOIN warehouses w ON w.id = r.warehouse_id
            LEFT JOIN invoices i ON i.reservation_id = r.id LEFT JOIN treasury_accounts ca ON ca.id = i.collect_account_id
            WHERE r.status <> 'cancelled' AND r.paid_on IS NULL AND r.total > r.paid_amount
              AND ($own OR (ca.id IS NOT NULL AND " . $this->scope->siteSql('ca.site_id') . ' AND ' . $this->scope->accountSql('ca.id') . '))
            ORDER BY c.name, r.id');
    }

    /** Autorise ($userId, $note) ou retire ($allow = false) la livraison à crédit. */
    public function setCredit(int $id, bool $allow, ?int $userId, ?string $note): void
    {
        $this->db->execute('UPDATE reservations SET credit_at = ' . ($allow ? 'NOW()' : 'NULL') . ', credit_by = :u, credit_note = :n WHERE id = :id',
            ['u' => $allow ? $userId : null, 'n' => $allow ? $note : null, 'id' => $id]);
    }

    /** Une ligne par article réservé (détail d'un article depuis les rapports). Mêmes filtres que datatable(). */
    public function lineDatatable(DataTableRequest $dt, array $filters): array
    {
        [$where, $params] = $this->conditions($filters);

        return $this->paginate($dt, self::HEADER . self::LINE, self::HEADER_FROM . self::LINE_FROM, [], [], $where, $params, ['r.reference', 'c.name', 'p.sku', 'p.name', 'r.customer_ref', 'r.notes']);
    }

    /**
     * Totaux des réservations correspondant aux filtres, comptés par réservation (pas par ligne) :
     * unpaid = il reste à payer, unpaid_amount = somme des restes à payer ; paid = soldées, paid_amount = somme encaissée.
     *
     * @return array{count: int, amount: float, unpaid: int, unpaid_amount: float, paid: int, paid_amount: float}
     */
    public function totals(array $filters): array
    {
        [$where, $params] = $this->conditions($filters, true);
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS n, COALESCE(SUM(r.total), 0) AS amount,
                    COALESCE(SUM(r.paid_on IS NULL), 0) AS unpaid, COALESCE(SUM(r.total - r.paid_amount), 0) AS unpaid_amount,
                    COALESCE(SUM(r.paid_on IS NOT NULL), 0) AS paid, COALESCE(SUM(r.paid_amount), 0) AS paid_amount
               FROM reservations r WHERE ' . implode(' AND ', $where ?: ['1=1']),
            $params
        ) ?? [];

        return [
            'count' => (int) ($row['n'] ?? 0), 'amount' => (float) ($row['amount'] ?? 0),
            'unpaid' => (int) ($row['unpaid'] ?? 0), 'unpaid_amount' => (float) ($row['unpaid_amount'] ?? 0),
            'paid' => (int) ($row['paid'] ?? 0), 'paid_amount' => (float) ($row['paid_amount'] ?? 0),
        ];
    }

    /**
     * @param bool $headerOnly true : requête sur les en-têtes seuls, les critères d'article passent par une sous-requête
     * @return array{0: list<string>, 1: array<string, mixed>}
     */
    private function conditions(array $filters, bool $headerOnly = false): array
    {
        // Documents d'un dépôt affiché : App\Security\SiteScope.
        $where = [$this->scope->sql('r.warehouse_id')];
        $params = [];
        foreach (['status' => 'r.status', 'customer_id' => 'r.customer_id', 'warehouse_id' => 'r.warehouse_id'] as $key => $column) {
            if (!empty($filters[$key])) {
                $where[] = "$column = :f_$key";
                $params["f_$key"] = $filters[$key];
            }
        }
        $lines = [];
        foreach (['product_id' => 'l.product_id', 'category_id' => 'p.category_id'] as $key => $column) {
            if (!empty($filters[$key])) {
                $lines[] = "$column = :f_$key";
                $params["f_$key"] = $filters[$key];
            }
        }
        if ($lines !== []) {
            $where[] = $headerOnly
                ? 'EXISTS (SELECT 1 FROM reservation_lines l JOIN products p ON p.id = l.product_id WHERE l.reservation_id = r.id AND ' . implode(' AND ', $lines) . ')'
                : implode(' AND ', $lines);
        }
        if (in_array($filters['payment'] ?? null, ['paid', 'unpaid'], true)) {
            $where[] = 'r.paid_on IS ' . ($filters['payment'] === 'paid' ? 'NOT NULL' : 'NULL');
        }
        if (!empty($filters['from'])) {
            $where[] = 'r.reserved_on >= :f_from';
            $params['f_from'] = $filters['from'];
        }
        if (!empty($filters['to'])) {
            $where[] = 'r.reserved_on <= :f_to';
            $params['f_to'] = $filters['to'];
        }

        return [$where, $params];
    }

    /** En-tête d'une réservation, avec client, dépôt, auteur et facture éventuelle. */
    public function find(int $id): ?array
    {
        return $this->db->fetchOne('SELECT ' . self::HEADER . ' FROM ' . self::HEADER_FROM . ' WHERE r.id = :id AND ' . $this->scope->allowedSql('r.warehouse_id'), ['id' => $id]);
    }

    /**
     * Sans contrôle de site : réservation d'une facture confiée à un compte de mes sites pour encaissement. À n'appeler
     * qu'après InvoiceRepository::find, qui a vérifié l'accès.
     */
    public function findForCollection(int $id): ?array
    {
        return $this->db->fetchOne('SELECT ' . self::HEADER . ' FROM ' . self::HEADER_FROM . ' WHERE r.id = :id', ['id' => $id]);
    }

    /** Verrou sans contrôle de site (encaissement d'une facture transférée, accès vérifié par l'appelant). */
    public function lockForCollection(int $id): ?array
    {
        return $this->db->fetchOne('SELECT id, reference, customer_id, warehouse_id, status, paid_on, total, paid_amount FROM reservations WHERE id = :id FOR UPDATE', ['id' => $id]);
    }

    /**
     * Lignes d'une réservation, dans l'ordre de saisie. billed = quantité facturée (réservée moins retournée) ;
     * line_total = hors taxe de la quantité facturée, remise déduite ; returnable = livré et pas encore retourné.
     */
    public function lines(int $id): array
    {
        return $this->db->fetchAll(
            'SELECT l.id, l.product_id, l.quantity, l.delivered_quantity, l.returned_quantity, l.quantity - l.delivered_quantity AS remaining,
                    l.quantity - l.returned_quantity AS billed, l.delivered_quantity - l.returned_quantity AS returnable, l.unit_price, l.price_currency, l.price_amount, l.price_rate, l.discount, l.tax_rate,
                    ROUND((l.quantity - l.returned_quantity) * l.unit_price * (1 - l.discount / 100), 2) AS line_total, p.sku, p.name AS product_name, p.unit
               FROM reservation_lines l JOIN products p ON p.id = l.product_id WHERE l.reservation_id = :id ORDER BY l.id',
            ['id' => $id]
        );
    }

    /** Versements, dans l'ordre ; partial : la facture partielle de ce versement (contenu figé), ou null. */
    public function payments(int $id): array
    {
        $partials = array_column($this->db->fetchAll(
            'SELECT payment_id, reference, total, paid_before, amount, balance, snapshot FROM partial_invoices WHERE reservation_id = :id',
            ['id' => $id]
        ), null, 'payment_id');

        return array_map(static function (array $p) use ($partials): array {
            $partial = $partials[$p['id']] ?? null;
            if ($partial !== null) {
                $partial['snapshot'] = json_decode((string) $partial['snapshot'], true) ?: [];
            }

            return $p + ['partial' => $partial];
        }, $this->db->fetchAll(
            "SELECT y.id, y.paid_on, y.amount, y.currency, y.received, y.rate, y.method, y.reference, y.receipt,
                    (SELECT a.name FROM treasury_movements m JOIN treasury_accounts a ON a.id = m.account_id WHERE m.payment_id = y.id ORDER BY m.id LIMIT 1) AS account_name,
                    (SELECT m.account_id FROM treasury_movements m WHERE m.payment_id = y.id ORDER BY m.id LIMIT 1) AS account_id, CONCAT(u.first_name, ' ', u.last_name) AS user_name
               FROM reservation_payments y LEFT JOIN users u ON u.id = y.created_by WHERE y.reservation_id = :id ORDER BY y.paid_on, y.id",
            ['id' => $id]
        ));
    }

    /** Facture partielle d'un versement ; elle ne se modifie plus ensuite. */
    public function insertPartial(array $p): int
    {
        return $this->db->insert(
            'INSERT INTO partial_invoices (reference, payment_id, reservation_id, total, paid_before, amount, balance, snapshot, created_by)
             VALUES (:reference, :payment_id, :reservation_id, :total, :paid_before, :amount, :balance, :snapshot, :created_by)',
            $p
        );
    }

    /** Bons de livraison d'une réservation, chacun avec ses lignes (lines : article, commandé, livré ce jour-là). */
    public function deliveries(int $id): array
    {
        $lines = [];
        foreach ($this->db->fetchAll(
            'SELECT x.delivery_id, x.quantity, l.quantity AS ordered, p.sku, p.name AS product_name, p.unit
               FROM delivery_lines x JOIN deliveries d ON d.id = x.delivery_id JOIN reservation_lines l ON l.id = x.line_id JOIN products p ON p.id = l.product_id
              WHERE d.reservation_id = :id ORDER BY x.id',
            ['id' => $id]
        ) as $row) {
            $lines[(int) $row['delivery_id']][] = $row;
        }

        return array_map(static fn (array $note): array => $note + ['lines' => $lines[(int) $note['id']] ?? []], $this->db->fetchAll(
            "SELECT d.id, d.reference, d.delivered_on, d.proof, d.received_by, d.signed_at, d.signed_name, d.created_at, CONCAT(u.first_name, ' ', u.last_name) AS user_name
               FROM deliveries d LEFT JOIN users u ON u.id = d.created_by WHERE d.reservation_id = :id ORDER BY d.id",
            ['id' => $id]
        ));
    }

    /** Avoirs d'une réservation (retours du client), chacun avec ses lignes (lines : article, quantité, état, montant). */
    public function creditNotes(int $id): array
    {
        $lines = [];
        foreach ($this->db->fetchAll(
            'SELECT x.credit_note_id, x.quantity, x.state, x.amount, p.sku, p.name AS product_name, p.unit
               FROM credit_note_lines x JOIN credit_notes n ON n.id = x.credit_note_id JOIN reservation_lines l ON l.id = x.line_id JOIN products p ON p.id = l.product_id
              WHERE n.reservation_id = :id ORDER BY x.id',
            ['id' => $id]
        ) as $row) {
            $lines[(int) $row['credit_note_id']][] = $row;
        }

        return array_map(static fn (array $note): array => $note + ['lines' => $lines[(int) $note['id']] ?? []], $this->db->fetchAll(
            "SELECT n.id, n.reference, n.returned_on, n.reason, n.amount, n.created_at, CONCAT(u.first_name, ' ', u.last_name) AS user_name
               FROM credit_notes n LEFT JOIN users u ON u.id = n.created_by WHERE n.reservation_id = :id ORDER BY n.id",
            ['id' => $id]
        ));
    }


    /** @param list<array{0: int, 1: float}> $lines [idLigne, quantité] */
    public function insertDelivery(string $reference, int $reservationId, string $deliveredOn, ?int $userId, array $lines, ?string $proof): int
    {
        $id = $this->db->insert('INSERT INTO deliveries (reference, reservation_id, delivered_on, proof, created_by) VALUES (:ref, :r, :d, :p, :u)',
            ['p' => $proof, 'ref' => $reference, 'r' => $reservationId, 'd' => $deliveredOn, 'u' => $userId]);
        foreach ($lines as [$lineId, $quantity]) {
            $this->db->execute('INSERT INTO delivery_lines (delivery_id, line_id, quantity) VALUES (:d, :l, :q)', ['d' => $id, 'l' => $lineId, 'q' => $quantity]);
        }

        return $id;
    }

    /**
     * Enregistre un avoir : ses lignes, la quantité retournée de chaque ligne, et le total de la réservation diminué
     * d'autant ; la réservation est soldée ($settledOn) si ce qui est déjà payé couvre le nouveau total.
     *
     * @param list<array{0: int, 1: float, 2: string, 3: float}> $lines [idLigne, quantité, état, montant]
     */
    public function insertCreditNote(string $reference, int $reservationId, string $returnedOn, string $reason, float $amount, ?int $userId, array $lines, string $settledOn): int
    {
        $id = $this->db->insert('INSERT INTO credit_notes (reference, reservation_id, returned_on, reason, amount, created_by) VALUES (:ref, :r, :d, :why, :a, :u)',
            ['ref' => $reference, 'r' => $reservationId, 'd' => $returnedOn, 'why' => $reason, 'a' => $amount, 'u' => $userId]);
        foreach ($lines as [$lineId, $quantity, $state, $lineAmount]) {
            $this->db->execute('INSERT INTO credit_note_lines (credit_note_id, line_id, quantity, state, amount) VALUES (:n, :l, :q, :s, :a)',
                ['n' => $id, 'l' => $lineId, 'q' => $quantity, 's' => $state, 'a' => $lineAmount]);
            $this->db->execute('UPDATE reservation_lines SET returned_quantity = returned_quantity + :q WHERE id = :id', ['q' => $quantity, 'id' => $lineId]);
        }
        $this->db->execute('UPDATE reservations SET total = total - :a WHERE id = :id', ['a' => $amount, 'id' => $reservationId]);
        $this->db->execute('UPDATE reservations SET paid_on = :s WHERE id = :id AND paid_on IS NULL AND paid_amount >= total', ['s' => $settledOn, 'id' => $reservationId]);

        return $id;
    }

    /** En-tête verrouillé jusqu'à la fin de la transaction ; hors des sites autorisés : introuvable. */
    public function lock(int $id): ?array
    {
        return $this->db->fetchOne('SELECT id, reference, customer_id, warehouse_id, status, paid_on, total, paid_amount, credit_at, credit_note, credit_reference FROM reservations WHERE id = :id AND ' . $this->scope->allowedSql('warehouse_id') . ' FOR UPDATE', ['id' => $id]);
    }

    /** Réservations ouvertes d'un article, ce qui reste à livrer (fiche de l'article). */
    public function openForProduct(int $productId): array
    {
        return $this->db->fetchAll(
            'SELECT ' . self::HEADER . self::LINE . ' FROM ' . self::HEADER_FROM . self::LINE_FROM
            . " WHERE l.product_id = :id AND r.status = 'open' AND l.quantity > l.delivered_quantity AND " . $this->scope->sql('r.warehouse_id') . " ORDER BY r.reserved_on, r.id LIMIT 50",
            ['id' => $productId]
        );
    }


    public function insert(array $r): int
    {
        return $this->db->insert(
            'INSERT INTO reservations (reference, customer_id, customer_ref, warehouse_id, reserved_on, due_on, total, notes, created_by)
             VALUES (:reference, :customer_id, :customer_ref, :warehouse_id, :reserved_on, :due_on, :total, :notes, :created_by)',
            $r
        );
    }

    public function insertLine(int $reservationId, int $productId, float $quantity, float $unitPrice, float $discount, float $taxRate,
        string $currency = 'USD', ?float $priceAmount = null, ?float $rate = null): int
    {
        return $this->db->insert(
            'INSERT INTO reservation_lines (reservation_id, product_id, quantity, unit_price, price_currency, price_amount, price_rate, discount, tax_rate)
             VALUES (:r, :p, :q, :u, :c, :a, :pr, :d, :t)',
            ['r' => $reservationId, 'p' => $productId, 'q' => $quantity, 'u' => $unitPrice, 'c' => $currency, 'a' => $priceAmount, 'pr' => $rate, 'd' => $discount, 't' => $taxRate]
        );
    }

    public function updateLinePrice(int $lineId, float $unitPrice, ?float $priceAmount, float $discount): void
    {
        $this->db->execute('UPDATE reservation_lines SET unit_price = :u, price_amount = :a, discount = :d WHERE id = :id', ['u' => $unitPrice, 'a' => $priceAmount, 'd' => $discount, 'id' => $lineId]);
    }

    /** Nouveau total d'une réservation (facture modifiée) : soldée ($day) si le payé le couvre, à payer sinon. */
    public function setTotal(int $id, float $total, string $day): void
    {
        $this->db->execute('UPDATE reservations SET total = :t, paid_on = IF(paid_amount >= :t2, COALESCE(paid_on, :d), NULL) WHERE id = :id', ['t' => $total, 't2' => $total, 'd' => $day, 'id' => $id]);
    }

    public function addDelivered(int $lineId, float $quantity): void
    {
        $this->db->execute('UPDATE reservation_lines SET delivered_quantity = delivered_quantity + :q WHERE id = :id', ['q' => $quantity, 'id' => $lineId]);
    }

    /** Enregistre un versement ($amount : en dollars ; $money : somme reçue, sa monnaie et le taux) et tient à jour le montant payé ; la réservation est soldée ($settledOn) quand il ne reste rien à payer. */
    public function insertPayment(int $reservationId, string $paidOn, float $amount, string $method, ?string $reference, ?int $userId, ?string $settledOn, array $money): int
    {
        $id = $this->db->insert(
            'INSERT INTO reservation_payments (reservation_id, paid_on, amount, currency, received, rate, method, reference, created_by) VALUES (:r, :d, :a, :c, :rec, :rate, :m, :ref, :u)',
            ['c' => $money['currency'], 'rec' => $money['received'], 'rate' => $money['rate'], 'r' => $reservationId, 'd' => $paidOn, 'a' => $amount, 'm' => $method, 'ref' => $reference, 'u' => $userId]
        );
        $this->db->execute('UPDATE reservations SET paid_amount = paid_amount + :a, paid_on = :s WHERE id = :id', ['a' => $amount, 's' => $settledOn, 'id' => $reservationId]);

        return $id;
    }

    public function setReceipt(int $paymentId, string $receipt): void
    {
        $this->db->execute('UPDATE reservation_payments SET receipt = :n WHERE id = :id', ['n' => $receipt, 'id' => $paymentId]);
    }

    /** Numéro d'accord de crédit, donné une seule fois. */
    public function setCreditReference(int $id, string $reference): void
    {
        $this->db->execute('UPDATE reservations SET credit_reference = COALESCE(credit_reference, :n) WHERE id = :id', ['n' => $reference, 'id' => $id]);
    }

    /** Ce qui autorise la remise, à écrire sur le bon : les reçus de caisse, et l'accord de crédit s'il reste à payer. $r : en-tête. */
    public function proof(array $r): ?string
    {
        $parts = array_column($this->db->fetchAll('SELECT receipt FROM reservation_payments WHERE reservation_id = :id AND receipt IS NOT NULL ORDER BY id', ['id' => $r['id']]), 'receipt');
        if ($r['credit_at'] !== null && round((float) $r['total'] - (float) $r['paid_amount'], 2) > 0) {
            $parts[] = $r['credit_reference'];
        }

        return implode(', ', array_filter($parts)) ?: null;
    }

    public function setDelivered(int $id, string $deliveredOn): void
    {
        $this->db->execute("UPDATE reservations SET status = 'delivered', delivered_on = :d WHERE id = :id", ['d' => $deliveredOn, 'id' => $id]);
    }

    public function setCancelled(int $id, string $reason): void
    {
        $this->db->execute("UPDATE reservations SET status = 'cancelled', cancel_reason = :r WHERE id = :id", ['r' => $reason, 'id' => $id]);
    }
}
