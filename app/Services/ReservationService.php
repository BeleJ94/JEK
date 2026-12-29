<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Domain\Movement;
use App\Domain\Currency;
use App\Domain\Reservation;
use App\Domain\Treasury;
use App\Domain\StockSettings;
use App\Repositories\CustomerRepository;
use App\Repositories\InvoiceRepository;
use App\Repositories\ProductRepository;
use App\Repositories\ReferenceRepository;
use App\Repositories\ReservationRepository;
use App\Repositories\StockRepository;
use App\Security\Auth;
use App\Security\SiteScope;

/**
 * Réservations des clients, sur le modèle d'un document commercial : un en-tête, plusieurs lignes d'articles, des
 * paiements en un ou plusieurs versements, des livraisons totales ou partielles, puis une facture.
 *
 * Réserver retient, pour chaque ligne, une quantité du bon état du dépôt (stock_levels.reserved_quantity) sans la sortir
 * du stock. Chaque livraison enregistre une sortie de stock (pièce = référence de la réservation) et libère la retenue
 * correspondante ; l'annulation libère tout sans sortie. Une réservation enregistrée ne se modifie pas : ses lignes et
 * ses prix sont ceux de la facture.
 */
final class ReservationService
{
    private const NUMBERING_LOCK = 'jek_reservation_reference';
    private const INVOICE_LOCK = 'jek_invoice_reference';
    private const DELIVERY_LOCK = 'jek_delivery_reference';
    private const CREDIT_LOCK = 'jek_credit_reference';
    /** Verrou de numérotation des mouvements (StockService), pris avant la transaction d'un retour : les numéros lus sont à jour. */
    private const MOVEMENT_LOCK = 'jek_movement_reference';
    private const RECEIPT_LOCK = 'jek_receipt_reference';
    private const AGREEMENT_LOCK = 'jek_agreement_reference';

    /** Nombre maximal de lignes d'une réservation. */
    public const LINES_MAX = 100;

    public function __construct(
        private readonly Database $db,
        private readonly ReservationRepository $reservations,
        private readonly InvoiceRepository $invoices,
        private readonly CustomerRepository $customers,
        private readonly ProductRepository $products,
        private readonly ReferenceRepository $reference,
        private readonly StockRepository $stock,
        private readonly StockService $movements,
        private readonly ActivityLogger $logger,
        private readonly Auth $auth,
        private readonly StockSettings $settings,
        private readonly TreasuryService $treasury,
        private readonly RateService $rates,
        private readonly SiteScope $sites,
        private readonly \App\Core\Numbering $numbering,
        private readonly \App\Repositories\TreasuryRepository $accounts,
    ) {
    }

    /**
     * Champs : customer_id, warehouse_id, reserved_on, due_on (livraison prévue), customer_ref, notes ; lines : [idArticle => ['quantity', 'unit_price', 'price_currency', 'discount' (%)]] — la TVA de chaque ligne
     * est celle de l'article (activée ou non, à son taux) ; un prix en francs ou en euros est converti au taux de reserved_on, figé ;
     * deposit, deposit_currency, deposit_method, deposit_reference : acompte reçu à la réservation, dans la monnaie remise.
     * credit : livraison autorisée avant le paiement complet (droit credit.approve).
     * Forme courte à un seul article : product_id, quantity, unit_price, paid (payée en totalité à la réservation).
     */
    public function create(array $input): int
    {
        $data = Validator::validate($input, [
            'customer_id' => 'required|int|min:1',
            'warehouse_id' => 'required|int|min:1',
            'reserved_on' => 'required|date',
            'due_on' => 'date',
            'customer_ref' => 'string|max:60',
            'notes' => 'string|max:255',
            'deposit' => 'numeric|min:0|max:999999999',
            'deposit_currency' => 'string|in:' . implode(',', Currency::codes()),
            'deposit_method' => 'string|in:' . implode(',', Reservation::PAYMENT_METHODS),
            'deposit_reference' => 'string|max:60',
            'paid' => 'bool',
            'credit' => 'bool',
        ]);
        if ($data['credit'] && !($this->auth->user()?->can('credit.approve') ?? false)) {
            throw HttpException::forbidden();
        }
        if ($data['reserved_on'] > date('Y-m-d')) {
            throw ValidationException::withMessage('reserved_on', t('stock.error_future'));
        }
        if ($data['due_on'] !== null && $data['due_on'] < $data['reserved_on']) {
            throw ValidationException::withMessage('due_on', t('reservations.error_due'));
        }
        // Forme courte : un seul article, erreurs rapportées sur ses champs.
        $single = !is_array($input['lines'] ?? null);
        $raw = $single
            ? [(int) ($input['product_id'] ?? 0) => ['quantity' => $input['quantity'] ?? '', 'unit_price' => $input['unit_price'] ?? '', 'price_currency' => $input['price_currency'] ?? '']]
            : $input['lines'];
        $lines = [];
        foreach ($raw as $productId => $line) {
            if (!is_array($line) || trim((string) ($line['quantity'] ?? '')) === '') {
                continue;
            }
            $lines[(int) $productId] = Validator::validate($line, [
                'quantity' => 'required|numeric|min:0.001|max:99999999',
                'unit_price' => 'numeric|min:0|max:99999999',
                'price_currency' => 'string|in:' . implode(',', Currency::codes()),
                'discount' => 'numeric|min:0|max:100',
            ]);
        }
        if ($lines === [] || isset($lines[0])) {
            throw $single ? Validator::fail(isset($lines[0]) ? 'product_id' : 'quantity', 'required') : ValidationException::withMessage('lines', t('stock.error_no_line'));
        }
        if (count($lines) > self::LINES_MAX) {
            throw ValidationException::withMessage('lines', t('stock.error_too_many_lines', ['max' => self::LINES_MAX]));
        }
        $customer = $this->customers->find($data['customer_id']);
        if ($customer === null || (int) $customer['is_active'] !== 1) {
            throw Validator::fail('customer_id', 'in');
        }
        $warehouse = $this->reference->warehouse($data['warehouse_id']);
        if ($warehouse === null || (int) $warehouse['is_active'] !== 1 || !$this->sites->allowsWarehouse((int) $warehouse['id'])) {
            throw Validator::fail('warehouse_id', 'in');
        }

        if (!$this->stock->lock(self::NUMBERING_LOCK)) {
            throw new HttpException(503, 'errors.busy');
        }
        try {
            return $this->locked([self::INVOICE_LOCK, self::RECEIPT_LOCK, self::AGREEMENT_LOCK], fn (): int => $this->db->transaction(function () use ($data, $lines, $single, $customer, $warehouse): int {
                $warehouseId = (int) $warehouse['id'];
                $total = 0.0;
                $rows = [];
                // Articles verrouillés dans l'ordre de leurs identifiants : deux saisies croisées ne se bloquent pas.
                ksort($lines);
                foreach ($lines as $productId => $line) {
                    $product = $this->products->lock($productId);
                    $fail = static fn (string $field, string $message): ValidationException => ValidationException::withMessage(
                        $single ? $field : 'lines',
                        $single ? $message : ($product['name'] ?? '#' . $productId) . ' : ' . $message
                    );
                    if ($product === null || (int) $product['is_active'] !== 1) {
                        throw $single ? Validator::fail('product_id', 'in') : $fail('lines', t('reservations.error_product'));
                    }
                    $quantity = round((float) $line['quantity'], 3);
                    $level = $this->stock->lockLevel($productId, $warehouseId);
                    $available = round($level['good'] - $level['reserved'], 3);
                    if ($quantity > $available) {
                        throw $fail('quantity', t('reservations.error_available', [
                            'available' => format_qty(max(0.0, $available)), 'unit' => $product['unit'], 'warehouse' => $warehouse['name'],
                        ]));
                    }
                    $this->stock->setReserved($productId, $warehouseId, $level['reserved'] + $quantity);
                    // Prix saisi, dans la monnaie choisie ; sinon celui de l'article, dans la sienne. Le taux est figé sur la ligne.
                    $own = $line['unit_price'] === null;
                    $currency = $own ? (string) $product['price_currency'] : ($line['price_currency'] ?? Currency::REFERENCE);
                    $foreign = $currency !== Currency::REFERENCE;
                    $priceAmount = $foreign ? Currency::round($currency, (float) ($own ? $product['price_amount'] : $line['unit_price'])) : null;
                    $rate = $this->rates->rate($currency, $data['reserved_on'], $single ? 'unit_price' : 'lines');
                    $price = $foreign ? Currency::unitUsd($currency, $priceAmount, $rate) : round((float) ($line['unit_price'] ?? $product['price'] ?? 0), 2);
                    $discount = round((float) ($line['discount'] ?? 0), 2);
                    // TVA : celle de l'article (activée ou non, à son taux), figée sur la ligne.
                    $tax = (int) $product['tax_enabled'] === 1 ? round((float) $product['tax_rate'], 2) : 0.0;
                    $total += round(round($quantity * $price * (1 - $discount / 100), 2) * (1 + $tax / 100), 2);
                    $rows[] = ['product' => $product, 'quantity' => $quantity, 'price' => $price, 'currency' => $currency, 'price_amount' => $priceAmount, 'rate' => $rate, 'discount' => $discount, 'tax' => $tax];
                }
                $total = round($total, 2);
                $reference = $this->numbering->forWarehouse('reservations', 'RES', $data['reserved_on'], (int) $data['warehouse_id']);
                $id = $this->reservations->insert([
                    'reference' => $reference, 'customer_id' => (int) $customer['id'], 'customer_ref' => $data['customer_ref'], 'warehouse_id' => $warehouseId,
                    'reserved_on' => $data['reserved_on'], 'due_on' => $data['due_on'], 'total' => $total,
                    'notes' => $data['notes'], 'created_by' => $this->auth->user()?->id,
                ]);
                foreach ($rows as $row) {
                    $this->reservations->insertLine($id, (int) $row['product']['id'], $row['quantity'], $row['price'], $row['discount'], $row['tax'], $row['currency'], $row['price_amount'], $row['rate']);
                }
                $this->logger->log('create', 'reservation', $id, null, [
                    'customer' => $customer['name'], 'warehouse' => $warehouse['name'], 'reserved_on' => $data['reserved_on'], 'total' => $total,
                    'lines' => implode(' ; ', array_map(static fn (array $r): string => $r['product']['sku'] . ' × ' . format_qty($r['quantity']) . ' ' . $r['product']['unit'], $rows)),
                ], $reference . ' · ' . $customer['name']);

                // La facture naît avec la réservation : même date, mêmes lignes ; elle reste modifiable (reprice).
                $this->invoice($id, ['invoiced_on' => $data['reserved_on']]);

                // Acompte reçu à la réservation (ou paiement complet : forme courte « paid »).
                if (($data['paid'] && $total > 0) || (float) ($data['deposit'] ?? 0) > 0) {
                    $deposit = $this->treasury->receive($data['paid'] ? null : (float) $data['deposit'], $total, $data['deposit_currency'] ?? Currency::REFERENCE, $data['reserved_on'], 'deposit');
                    $this->addPayment($id, $reference, $total, 0.0, $deposit, $data['reserved_on'], $data['deposit_method'] ?? 'cash', $data['deposit_reference']);
                }

                if ($data['credit']) {
                    $this->applyCredit($id, $reference, true, false, null);
                }

                return $id;
            }));
        } finally {
            $this->stock->unlock(self::NUMBERING_LOCK);
        }
    }

    /**
     * Encaisse un versement sur une réservation ouverte ou déjà livrée. Champs : amount (le reste à payer par défaut),
     * currency (monnaie remise par le client, dollar par défaut ; la facture est réglée au taux du jour du paiement), paid_on (aujourd'hui par défaut), method, reference. Renvoie le versement (son reçu de caisse est numéroté).
     */
    public function pay(int $id, array $input): int
    {
        $paidOn = $this->day($input, 'paid_on');
        $data = Validator::validate($input, [
            'amount' => 'numeric|min:0.01|max:999999999',
            'currency' => 'string|in:' . implode(',', Currency::codes()),
            'method' => 'string|in:' . implode(',', Reservation::PAYMENT_METHODS),
            'reference' => 'string|max:60',
        ]);

        return $this->locked([self::RECEIPT_LOCK], fn (): int => $this->db->transaction(
            fn (): int => $this->payLocked($this->reservations->lock($id) ?? throw HttpException::notFound(), $data, $paidOn, null)
        ));
    }

    /**
     * Confie une facture à un compte de trésorerie (souvent d'un autre site) pour encaissement, ou reprend ce transfert
     * (account_id vide). Seul le site de la facture le fait, tant qu'elle n'est pas soldée. Champs : account_id, note.
     */
    public function transferCollection(int $invoiceId, array $input): void
    {
        $invoice = $this->invoices->find($invoiceId) ?? throw HttpException::notFound();
        if (!$this->sites->allowsSite((int) $invoice['origin_site_id'])) {
            throw ValidationException::withMessage('account_id', t('invoices.error_collect_origin'));
        }
        $data = Validator::validate($input, ['account_id' => 'int', 'note' => 'string|max:255']);
        $accountId = $data['account_id'] ?: null;
        $this->db->transaction(function () use ($invoice, $accountId, $data): void {
            $r = $this->reservations->lock((int) $invoice['reservation_id']) ?? throw HttpException::notFound();
            $this->invoices->lock((int) $invoice['id']);
            if ($accountId === null) {
                if ($invoice['collect_account_id'] === null) {
                    throw ValidationException::withMessage('account_id', t('invoices.error_collect_account'));
                }
                $this->invoices->setCollect((int) $invoice['id'], null, null, null);
                $this->logger->log('update', 'invoice', (int) $invoice['id'], ['collect' => $invoice['collect_account'] . ' · ' . $invoice['collect_site']], ['collect' => null], (string) $invoice['reference']);

                return;
            }
            if ($r['status'] === Reservation::CANCELLED || $r['paid_on'] !== null || round((float) $r['total'] - (float) $r['paid_amount'], 2) <= 0) {
                throw ValidationException::withMessage('account_id', t('reservations.error_state'));
            }
            $account = $this->accounts->lockAccount($accountId);
            if ($account === null || !(int) $account['is_active']) {
                throw ValidationException::withMessage('account_id', t('invoices.error_collect_account'));
            }
            if (!$this->sites->allowsAccount($accountId)) {
                throw ValidationException::withMessage('account_id', t('treasury.error_not_own'));
            }
            $site = (string) $this->db->fetchValue('SELECT name FROM sites WHERE id = :id', ['id' => $account['site_id']]);
            $this->invoices->setCollect((int) $invoice['id'], $accountId, $data['note'], $this->auth->user()?->id);
            $this->logger->log('update', 'invoice', (int) $invoice['id'],
                ['collect' => $invoice['collect_account_id'] !== null ? $invoice['collect_account'] . ' · ' . $invoice['collect_site'] : null],
                ['collect' => $account['name'] . ' · ' . $site, 'note' => $data['note']], (string) $invoice['reference']);
        });
    }

    /**
     * Encaissement d'une facture confiée à un compte de mes sites : même règles qu'un paiement de réservation, l'argent
     * entre dans le compte qui a reçu la facture. Champs : amount, paid_on, method, reference. Renvoi : comme pay().
     */
    public function payCollected(int $invoiceId, array $input): int
    {
        $invoice = $this->invoices->find($invoiceId) ?? throw HttpException::notFound();
        if ($invoice['collect_account_id'] === null || !$this->sites->allowsSite((int) $invoice['collect_site_id']) || !$this->sites->allowsAccount((int) $invoice['collect_account_id'])) {
            throw HttpException::notFound();
        }
        $paidOn = $this->day($input, 'paid_on');
        $data = Validator::validate($input, [
            'amount' => 'numeric|min:0.01|max:999999999',
            'currency' => 'string|in:' . implode(',', Currency::codes()),
            'method' => 'string|in:' . implode(',', Reservation::PAYMENT_METHODS),
            'reference' => 'string|max:60',
        ]);

        return $this->locked([self::RECEIPT_LOCK], fn (): int => $this->db->transaction(function () use ($invoice, $paidOn, $data): int {
            $r = $this->reservations->lockForCollection((int) $invoice['reservation_id']) ?? throw HttpException::notFound();

            return $this->payLocked($r, $data, $paidOn, (int) $invoice['collect_account_id']);
        }));
    }

    /**
     * Recette « Vente » saisie en trésorerie : le paiement d'une réservation, dans le compte choisi et dans sa monnaie. Mêmes
     * règles et mêmes pièces (reçu, facture partielle) qu'un encaissement sur la fiche. Champs : reservation_id, account_id,
     * amount, moved_on, document (référence du paiement).
     *
     * @return array{payment: int, receipt: string, reservation: int, invoice: ?int}
     */
    public function paySale(array $input): array
    {
        $day = $this->day($input, 'moved_on');
        if (!is_numeric($input['reservation_id'] ?? null)) {
            throw ValidationException::withMessage('reservation_id', t('treasury.error_sale_choose'));
        }
        $data = Validator::validate($input, ['reservation_id' => 'int|min:1', 'account_id' => 'required|int|min:1', 'amount' => 'required|numeric|min:0.01|max:999999999', 'document' => 'string|max:60']);
        $id = (int) $data['reservation_id'];
        $accountId = (int) $data['account_id'];
        $this->treasury->currencyOf($accountId); // compte hors de mes caisses : refusé
        try {
            $payment = $this->locked([self::RECEIPT_LOCK], fn (): int => $this->db->transaction(function () use ($id, $accountId, $data, $day): int {
                $r = $this->reservations->lock($id);
                if ($r === null) {
                    // Réservation d'un autre site : seulement si sa facture est confiée à ce compte.
                    $collect = $this->db->fetchValue('SELECT collect_account_id FROM invoices WHERE reservation_id = :r', ['r' => $id]);
                    if (!$collect || !$this->sites->allowsAccount((int) $collect)) {
                        throw ValidationException::withMessage('reservation_id', t('treasury.error_sale_choose'));
                    }
                    if ((int) $collect !== $accountId) {
                        throw ValidationException::withMessage('account_id', t('treasury.error_sale_account'));
                    }
                    $r = $this->reservations->lockForCollection($id) ?? throw HttpException::notFound();
                }
                $kind = (string) $this->db->fetchValue('SELECT kind FROM treasury_accounts WHERE id = :a', ['a' => $accountId]);

                return $this->payLocked($r, ['amount' => (float) $data['amount'], 'currency' => null, 'method' => Treasury::KIND_METHOD[$kind] ?? 'cash', 'reference' => $data['document']], $day, $accountId);
            }));
        } catch (ValidationException $e) {
            // Le formulaire de trésorerie nomme sa date autrement.
            if (isset($e->errors['paid_on'])) {
                throw ValidationException::withMessage('moved_on', (string) $e->errors['paid_on']);
            }
            throw $e;
        }

        return [
            'payment' => $payment,
            'receipt' => (string) $this->db->fetchValue('SELECT receipt FROM reservation_payments WHERE id = :p', ['p' => $payment]),
            'reservation' => $id,
            'invoice' => ((int) $this->db->fetchValue('SELECT id FROM invoices WHERE reservation_id = :r', ['r' => $id])) ?: null,
        ];
    }

    /** Versement sur une réservation verrouillée ; $accountId : compte imposé (facture transférée), sinon selon le mode. */
    private function payLocked(array $r, array $data, string $paidOn, ?int $accountId): int
    {
        $id = (int) $r['id'];
        $balance = round((float) $r['total'] - (float) $r['paid_amount'], 2);
        if ($r['status'] === Reservation::CANCELLED || $r['paid_on'] !== null || $balance <= 0) {
            throw ValidationException::withMessage('amount', t('reservations.error_state'));
        }
        $currency = $data['currency'] ?? null;
        if ($accountId !== null) {
            // Facture confiée à un compte : le client paie dans la monnaie de ce compte.
            $own = (string) ($this->accounts->lockAccount($accountId)['currency'] ?? Currency::REFERENCE);
            if ($currency !== null && $currency !== $own) {
                throw ValidationException::withMessage('currency', t('treasury.error_account_currency', ['currency' => Currency::symbol($own)]));
            }
            $currency = $own;
        }
        $money = $this->treasury->receive($data['amount'], $balance, $currency ?? Currency::REFERENCE, $paidOn);

        return $this->addPayment($id, (string) $r['reference'], (float) $r['total'], (float) $r['paid_amount'], $money, $paidOn, $data['method'] ?? 'cash', $data['reference'], $accountId);
    }

    /** $money : somme reçue et ce qu'elle règle en dollars (TreasuryService::receive). */
    private function addPayment(int $id, string $reference, float $total, float $alreadyPaid, array $money, string $paidOn, string $method, ?string $paymentRef, ?int $accountId = null): int
    {
        $amount = $money['usd'];
        // Versements déjà reçus, lus avant celui-ci : la facture partielle les rappelle.
        $previous = $this->reservations->payments($id);
        $settled = round($alreadyPaid + $amount, 2) >= round($total, 2);
        $paymentId = $this->reservations->insertPayment($id, $paidOn, $amount, $method, $paymentRef, $this->auth->user()?->id, $settled ? $paidOn : null, $money);
        // L'argent reçu entre en trésorerie, dans le compte qui correspond au mode de paiement.
        $customerId = (int) $this->db->fetchValue('SELECT customer_id FROM reservations WHERE id = :id', ['id' => $id]);
        $this->treasury->recordCustomerPayment($paymentId, $id, $reference, $this->customers->find($customerId)['name'] ?? null, $method, $money, $paidOn, $paymentRef, $accountId);
        // Reçu de caisse, numéroté sur le site de la caisse qui encaisse : la preuve que le dépôt attend avant de livrer.
        $site = $this->db->fetchValue('SELECT a.site_id FROM treasury_movements m JOIN treasury_accounts a ON a.id = m.account_id WHERE m.payment_id = :p LIMIT 1', ['p' => $paymentId])
            ?: $this->db->fetchValue('SELECT w.site_id FROM reservations r JOIN warehouses w ON w.id = r.warehouse_id WHERE r.id = :id', ['id' => $id]);
        $receipt = $this->numbering->next('reservation_payments', 'REC', $paidOn, (int) $site, 'Y', 'receipt');
        $this->reservations->setReceipt($paymentId, $receipt);
        $this->logger->log('update', 'reservation', $id, ['paid_amount' => round($alreadyPaid, 2)], ['paid_amount' => round($alreadyPaid + $amount, 2), 'paid_on' => $settled ? $paidOn : null, 'receipt' => $receipt], $reference);

        $this->issuePartial($id, $paymentId, $total, $alreadyPaid, $amount, $previous);

        return $paymentId;
    }

    /**
     * Facture partielle d'un versement, numérotée d'après sa facture (FAC-2026-0001-1, -2…) : ce qui était dû, déjà payé, versé et ce qui reste, avec les articles
     * et le client du moment. Elle est figée. Une facture réglée en une seule fois n'en a pas : la facture suffit.
     */
    private function issuePartial(int $id, int $paymentId, float $total, float $alreadyPaid, float $amount, array $previous): void
    {
        $balance = round($total - $alreadyPaid - $amount, 2);
        if ($previous === [] && $balance <= 0) {
            return;
        }
        $r = $this->reservations->findForCollection($id) ?? throw HttpException::notFound();
        $keep = static fn (array $row, array $keys): array => array_intersect_key($row, array_flip($keys));
        $snapshot = [
            'invoice' => $r['invoice_reference'], 'reservation' => $r['reference'], 'customer_ref' => $r['customer_ref'], 'warehouse' => $r['warehouse_name'],
            'customer' => $keep($r, ['customer_name', 'customer_contact', 'customer_phone', 'customer_address']),
            'lines' => array_map(static fn (array $l): array => $keep($l, ['sku', 'product_name', 'unit', 'unit_price', 'price_currency', 'price_amount', 'price_rate', 'discount', 'tax_rate', 'returned_quantity', 'billed', 'line_total']), $this->reservations->lines($id)),
            'previous' => array_map(static fn (array $p): array => $keep($p, ['paid_on', 'method', 'reference', 'amount', 'currency', 'received', 'rate']), $previous),
        ];
        // Rang sans doublon : la réservation est verrouillée pendant l'encaissement.
        $rank = 1 + count(array_filter($previous, static fn (array $p): bool => $p['partial'] !== null));
        $this->reservations->insertPartial([
            'reference' => $r['invoice_reference'] . '-' . $rank,
            'payment_id' => $paymentId, 'reservation_id' => $id, 'total' => round($total, 2), 'paid_before' => round($alreadyPaid, 2), 'amount' => $amount,
            'balance' => $balance, 'snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'created_by' => $this->auth->user()?->id,
        ]);
    }

    /**
     * Remet de la marchandise au client, sous un bon de livraison numéroté (BL-AAAA-0001) : une sortie de stock par article (motif vente, pièce = référence de la
     * réservation) et la retenue correspondante libérée. Champs : delivered_on ; lines : [idLigne => quantité] pour une
     * livraison partielle — sans « lines », tout ce qui reste est livré. La réservation est « livrée » quand il ne reste rien.
     */
    public function deliver(int $id, array $input): void
    {
        $deliveredOn = $this->day($input, 'delivered_on');
        $wanted = is_array($input['lines'] ?? null) ? $input['lines'] : null;
        // Numérotations (bon de livraison, facture de la première livraison) tenues jusqu'à la fin de la transaction.
        $this->locked([self::DELIVERY_LOCK, self::INVOICE_LOCK], fn () => $this->db->transaction(function () use ($id, $deliveredOn, $wanted): void {
            $r = $this->reservations->lock($id) ?? throw HttpException::notFound();
            if ($r['status'] !== Reservation::OPEN) {
                throw ValidationException::withMessage('delivered_on', t('reservations.error_state'));
            }
            // Pas entièrement payée : il faut l'accord du Financier ou de la Direction.
            if (!Reservation::deliverable($r)) {
                throw ValidationException::withMessage('delivered_on', t('credit.error_unpaid'));
            }
            $customer = $this->customers->find((int) $r['customer_id']);
            $done = [];
            $delivered = [];
            $left = 0.0;
            foreach ($this->reservations->lines($id) as $line) {
                $remaining = round((float) $line['remaining'], 3);
                $quantity = $remaining;
                if ($wanted !== null) {
                    $value = trim(str_replace([' ', ','], ['', '.'], (string) ($wanted[$line['id']] ?? '')));
                    if ($value !== '' && (!is_numeric($value) || (float) $value < 0)) {
                        throw ValidationException::withMessage('lines', $line['product_name'] . ' : ' . t('reservations.error_deliver', ['remaining' => format_qty($remaining), 'unit' => $line['unit']]));
                    }
                    $quantity = $value === '' ? 0.0 : round((float) $value, 3);
                }
                if ($quantity > $remaining) {
                    throw ValidationException::withMessage('lines', $line['product_name'] . ' : ' . t('reservations.error_deliver', ['remaining' => format_qty($remaining), 'unit' => $line['unit']]));
                }
                $left += $remaining - $quantity;
                if ($quantity <= 0) {
                    continue;
                }
                $this->movements->recordLinked([
                    'type' => Movement::OUT, 'state' => Movement::GOOD, 'reason' => 'sale', 'product_id' => $line['product_id'], 'warehouse_id' => $r['warehouse_id'],
                    'quantity' => $quantity, 'document' => $r['reference'], 'moved_on' => $deliveredOn,
                    'notes' => mb_substr(t('reservations.delivery_note', ['customer' => $customer['name'] ?? '']), 0, 255),
                ], $quantity);
                $this->reservations->addDelivered((int) $line['id'], $quantity);
                $delivered[] = [(int) $line['id'], $quantity];
                $done[] = $line['sku'] . ' × ' . format_qty($quantity) . ' ' . $line['unit'];
            }
            if ($done === []) {
                throw ValidationException::withMessage('lines', t('reservations.error_nothing'));
            }
            // Chaque remise a son bon de livraison numéroté, à faire signer par le client.
            $note = $this->numbering->forWarehouse('deliveries', 'BL', $deliveredOn, (int) $r['warehouse_id']);
            $proof = $this->reservations->proof($r);
            $this->reservations->insertDelivery($note, $id, $deliveredOn, $this->auth->user()?->id, $delivered, $proof);
            // Filet de sécurité : une réservation sans facture (cas anormal) est facturée à sa première livraison.
            if (!$this->invoices->existsFor($id)) {
                $this->invoice($id, ['invoiced_on' => $deliveredOn]);
            }
            $complete = round($left, 3) <= 0;
            if ($complete) {
                $this->reservations->setDelivered($id, $deliveredOn);
            }
            $this->logger->log('update', 'reservation', $id, ['status' => Reservation::OPEN],
                ['status' => $complete ? Reservation::DELIVERED : Reservation::OPEN, 'delivered_on' => $deliveredOn, 'lines' => implode(' ; ', $done), 'delivery' => $note, 'proof' => $proof], (string) $r['reference']);
        }));
    }

    /**
     * Autorise la livraison d'une réservation pas encore soldée (allow = 1, credit_note facultative) ou retire cette
     * autorisation (allow = 0). Sans effet sur ce qui est déjà livré ni sur la dette du client.
     */
    public function credit(int $id, array $input): bool
    {
        $data = Validator::validate($input, ['allow' => 'bool', 'credit_note' => 'string|max:255']);
        $this->locked([self::AGREEMENT_LOCK], fn () => $this->db->transaction(function () use ($id, $data): void {
            $r = $this->reservations->lock($id) ?? throw HttpException::notFound();
            if ($r['status'] !== Reservation::OPEN || round((float) $r['total'] - (float) $r['paid_amount'], 2) <= 0) {
                throw ValidationException::withMessage('credit_note', t('credit.error_state'));
            }
            if (($r['credit_at'] !== null) !== (bool) $data['allow']) {
                $this->applyCredit($id, (string) $r['reference'], (bool) $data['allow'], $r['credit_at'] !== null, $data['credit_note']);
            }
        }));

        return (bool) $data['allow'];
    }

    private function applyCredit(int $id, string $reference, bool $allow, bool $before, ?string $note): void
    {
        $this->reservations->setCredit($id, $allow, $this->auth->user()?->id, $note);
        // Accord numéroté : il tient lieu de reçu de caisse. Retiré puis redonné, il garde son numéro.
        if ($allow) {
            $warehouse = (int) $this->db->fetchValue('SELECT warehouse_id FROM reservations WHERE id = :id', ['id' => $id]);
            $this->reservations->setCreditReference($id, $this->numbering->forWarehouse('reservations', 'ACC', date('Y-m-d'), $warehouse, 'Y', 'credit_reference'));
        }
        $this->logger->log('update', 'reservation', $id, ['credit' => $before ? 1 : 0], ['credit' => $allow ? 1 : 0] + ($note !== null ? ['credit_note' => $note] : []), $reference);
    }

    /**
     * Annule une réservation ouverte dont rien n'a été livré : la marchandise redevient disponible et sa facture est
     * annulée avec elle (elle garde son numéro). Un paiement déjà reçu est à rembourser à la main.
     */
    public function cancel(int $id, array $input): void
    {
        $data = Validator::validate($input, ['cancel_reason' => 'required|string|max:255']);
        $this->db->transaction(function () use ($id, $data): void {
            $r = $this->reservations->lock($id) ?? throw HttpException::notFound();
            $lines = $this->reservations->lines($id);
            $delivered = array_sum(array_map(static fn (array $l): float => (float) $l['delivered_quantity'], $lines));
            if ($r['status'] !== Reservation::OPEN) {
                throw ValidationException::withMessage('cancel_reason', t('reservations.error_state'));
            }
            if ($delivered > 0) {
                throw ValidationException::withMessage('cancel_reason', t('reservations.error_cancel'));
            }
            usort($lines, static fn (array $a, array $b): int => (int) $a['product_id'] <=> (int) $b['product_id']);
            foreach ($lines as $line) {
                $this->products->lock((int) $line['product_id']);
                $level = $this->stock->lockLevel((int) $line['product_id'], (int) $r['warehouse_id']);
                $this->stock->setReserved((int) $line['product_id'], (int) $r['warehouse_id'], max(0.0, $level['reserved'] - (float) $line['quantity']));
            }
            $this->reservations->setCancelled($id, $data['cancel_reason']);
            $this->logger->log('update', 'reservation', $id, ['status' => Reservation::OPEN], ['status' => Reservation::CANCELLED, 'cancel_reason' => $data['cancel_reason']], (string) $r['reference']);
        });
    }

    /**
     * Crée la facture d'une réservation (une seule par réservation, jamais pour une réservation annulée). Elle est
     * créée d'office à l'enregistrement de la réservation.
     * Champs : invoiced_on (aujourd'hui par défaut), due_on (échéance, 30 jours par défaut).
     *
     * @return int identifiant de la facture
     */
    public function invoice(int $id, array $input): int
    {
        $invoicedOn = $this->day($input, 'invoiced_on');
        $dueOn = Validator::validate($input, ['due_on' => 'date'])['due_on'] ?? date('Y-m-d', strtotime($invoicedOn . ' +30 days'));
        if ($dueOn < $invoicedOn) {
            throw ValidationException::withMessage('due_on', t('reservations.error_due'));
        }
        if (!$this->stock->lock(self::INVOICE_LOCK)) {
            throw new HttpException(503, 'errors.busy');
        }
        try {
            return $this->db->transaction(function () use ($id, $invoicedOn, $dueOn): int {
                $r = $this->reservations->lock($id) ?? throw HttpException::notFound();
                if ($r['status'] === Reservation::CANCELLED || $this->invoices->existsFor($id)) {
                    throw ValidationException::withMessage('invoiced_on', t('reservations.error_state'));
                }
                $reference = $this->numbering->forWarehouse('invoices', 'FAC', $invoicedOn, (int) $r['warehouse_id']);
                $invoiceId = $this->invoices->insert($reference, $id, $invoicedOn, $dueOn, $this->auth->user()?->id);
                $this->logger->log('create', 'invoice', $invoiceId, null, ['reservation' => $r['reference'], 'invoiced_on' => $invoicedOn, 'due_on' => $dueOn, 'total' => (float) $r['total']], $reference);

                return $invoiceId;
            });
        } finally {
            $this->stock->unlock(self::INVOICE_LOCK);
        }
    }

    /**
     * Modifie les montants d'une facture : prix unitaire et remise de chaque ligne (les quantités, liées au stock, ne
     * changent pas ; la TVA reste celle de la ligne). lines : [idLigne => ['unit_price', 'discount']], le prix dans la
     * monnaie de la ligne, converti au taux figé de la facture. Le total est
     * recalculé ; la réservation redevient « à payer » si le payé ne le couvre plus, « soldée » s'il le couvre.
     * Chaque changement est tracé dans le journal (ancien et nouveau montant).
     */
    public function reprice(int $id, array $input): void
    {
        $wanted = is_array($input['lines'] ?? null) ? $input['lines'] : [];
        $this->db->transaction(function () use ($id, $wanted): void {
            $r = $this->reservations->lock($id) ?? throw HttpException::notFound();
            if ($r['status'] === Reservation::CANCELLED) {
                throw ValidationException::withMessage('lines', t('reservations.error_state'));
            }
            $total = 0.0;
            $changes = [];
            foreach ($this->reservations->lines($id) as $line) {
                $in = is_array($wanted[$line['id']] ?? null) ? $wanted[$line['id']] : [];
                try {
                    $v = Validator::validate($in, ['unit_price' => 'numeric|min:0|max:99999999', 'discount' => 'numeric|min:0|max:100']);
                } catch (ValidationException $e) {
                    throw ValidationException::withMessage('lines', $line['product_name'] . ' : ' . implode(' ', $e->errors));
                }
                $currency = (string) $line['price_currency'];
                $foreign = $currency !== Currency::REFERENCE;
                $old = $foreign ? (float) $line['price_amount'] : round((float) $line['unit_price'], 2);
                $new = Currency::round($currency, (float) ($v['unit_price'] ?? $old));
                $price = $new === $old ? (float) $line['unit_price'] : Currency::unitUsd($currency, $new, $foreign ? (float) $line['price_rate'] : null);
                // Remise vidée = plus de remise ; ligne absente de la saisie = inchangée.
                $discount = array_key_exists('discount', $in) ? round((float) ($v['discount'] ?? 0), 2) : round((float) $line['discount'], 2);
                if ($new !== $old || $discount !== round((float) $line['discount'], 2)) {
                    $this->reservations->updateLinePrice((int) $line['id'], $price, $foreign ? $new : null, $discount);
                    $changes[] = $line['sku'] . ' : ' . format_currency($old, $currency) . ' → ' . format_currency($new, $currency)
                        . ($discount !== round((float) $line['discount'], 2) ? ' (' . format_qty($line['discount']) . ' % → ' . format_qty($discount) . ' %)' : '');
                }
                $total += round(round((float) $line['billed'] * $price * (1 - $discount / 100), 2) * (1 + (float) $line['tax_rate'] / 100), 2);
            }
            if ($changes === []) {
                throw ValidationException::withMessage('lines', t('invoices.error_no_change'));
            }
            $total = round($total, 2);
            $this->reservations->setTotal($id, $total, date('Y-m-d'));
            $this->logger->log('update', 'reservation', $id, ['total' => (float) $r['total']], ['total' => $total, 'lines' => implode(' ; ', $changes)], (string) $r['reference']);
        });
    }

    /**
     * Retour du client : de la marchandise livrée revient au dépôt, sous un avoir numéroté (AV-AAAA-0001). Chaque
     * article rentre en stock (motif retour, pièce = référence de l'avoir), en bon ou en mauvais état, et le total dû
     * diminue du montant TTC des quantités reprises. Champs : returned_on, reason (obligatoire), state (good | bad),
     * lines : [idLigne => quantité]. Réservé au droit returns.approve : le dépôt passe par ReturnRequestService. Si le client avait déjà payé plus que le nouveau total, le trop-perçu est à lui rendre.
     *
     * @return int identifiant de l'avoir
     */
    public function returnGoods(int $id, array $input): int
    {
        $user = $this->auth->user();
        if ($user !== null && !$user->can('returns.approve')) {
            throw HttpException::forbidden();
        }
        $returnedOn = $this->day($input, 'returned_on');
        $data = Validator::validate($input, ['reason' => 'required|string|max:255', 'state' => 'string|in:' . implode(',', Movement::STATES)]);
        $state = $data['state'] ?? Movement::GOOD;
        $wanted = is_array($input['lines'] ?? null) ? $input['lines'] : [];

        return $this->withCreditLock(fn (): int => $this->db->transaction(function () use ($id, $returnedOn, $data, $state, $wanted): int {
            $r = $this->reservations->lock($id) ?? throw HttpException::notFound();
            if ($r['status'] === Reservation::CANCELLED) {
                throw ValidationException::withMessage('reason', t('reservations.error_state'));
            }
            $customer = $this->customers->find((int) $r['customer_id']);
            $reference = $this->numbering->forWarehouse('credit_notes', 'AV', $returnedOn, (int) $r['warehouse_id']);
            $rows = [];
            $done = [];
            $amount = 0.0;
            foreach ($this->reservations->lines($id) as $line) {
                $value = trim(str_replace([' ', ','], ['', '.'], (string) ($wanted[$line['id']] ?? '')));
                $returnable = round((float) $line['returnable'], 3);
                $error = fn (): ValidationException => ValidationException::withMessage('lines', $line['product_name'] . ' : ' . t('reservations.error_return', ['returnable' => format_qty($returnable), 'unit' => $line['unit']]));
                if ($value !== '' && (!is_numeric($value) || (float) $value < 0)) {
                    throw $error();
                }
                $quantity = $value === '' ? 0.0 : round((float) $value, 3);
                if ($quantity > $returnable) {
                    throw $error();
                }
                if ($quantity <= 0) {
                    continue;
                }
                $this->movements->recordLinked([
                    'type' => Movement::IN, 'state' => $state, 'reason' => 'return', 'product_id' => $line['product_id'], 'warehouse_id' => $r['warehouse_id'],
                    'quantity' => $quantity, 'document' => $reference, 'moved_on' => $returnedOn,
                    'notes' => mb_substr(t('reservations.return_note', ['customer' => $customer['name'] ?? '', 'reference' => $r['reference']]), 0, 255),
                ], 0.0, true);
                $credit = Reservation::creditAmount($line, $quantity);
                $amount += $credit;
                $rows[] = [(int) $line['id'], $quantity, $state, $credit];
                $done[] = $line['sku'] . ' × ' . format_qty($quantity) . ' ' . $line['unit'];
            }
            if ($rows === []) {
                throw ValidationException::withMessage('lines', t('reservations.error_nothing_return'));
            }
            $amount = round($amount, 2);
            $noteId = $this->reservations->insertCreditNote($reference, $id, $returnedOn, $data['reason'], $amount, $this->auth->user()?->id, $rows, $returnedOn);
            $this->logger->log('update', 'reservation', $id, ['total' => (float) $r['total']],
                ['total' => round((float) $r['total'] - $amount, 2), 'credit_note' => $reference, 'reason' => $data['reason'], 'state' => $state, 'lines' => implode(' ; ', $done)], (string) $r['reference']);

            return $noteId;
        }));
    }

    /** Verrous des numéros d'avoir et de mouvement, à prendre avant la transaction qui accorde un retour (ReturnRequestService). */
    public function withCreditLock(callable $work): mixed
    {
        return $this->locked([self::CREDIT_LOCK, self::MOVEMENT_LOCK], $work);
    }

    /** Exécute $work en tenant les verrous de numérotation nommés (réentrants), libérés ensuite dans l'ordre inverse. */
    private function locked(array $names, callable $work): mixed
    {
        $held = [];
        try {
            foreach ($names as $name) {
                if (!$this->stock->lock($name)) {
                    throw new HttpException(503, 'errors.busy');
                }
                $held[] = $name;
            }

            return $work();
        } finally {
            foreach (array_reverse($held) as $name) {
                $this->stock->unlock($name);
            }
        }
    }

    /** Date saisie (aujourd'hui par défaut), jamais dans le futur. */
    private function day(array $input, string $field): string
    {
        $day = Validator::validate($input, [$field => 'date'])[$field] ?? date('Y-m-d');
        if ($day > date('Y-m-d')) {
            throw ValidationException::withMessage($field, t('stock.error_future'));
        }

        return $day;
    }
}
