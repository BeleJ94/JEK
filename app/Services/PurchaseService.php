<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Numbering;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Domain\Currency;
use App\Repositories\ProductRepository;
use App\Repositories\PurchaseRepository;
use App\Repositories\ReferenceRepository;
use App\Repositories\StockRepository;
use App\Repositories\SupplierRepository;
use App\Security\Auth;
use App\Security\SiteScope;

/**
 * Commandes fournisseurs (CF-AAAA-0001). Règles :
 *  - une commande vise un fournisseur actif et un dépôt de mes sites ; chaque ligne a une quantité et un coût unitaire ;
 *  - une réception (partielle ou totale) fait entrer les quantités reçues au coût de la commande (motif « Achat », bon
 *    d'entrée BE) ; on ne reçoit pas plus que le reste à recevoir ;
 *  - un paiement au fournisseur est une dépense « Achat fournisseur » d'un compte de mes sites, reliée à la commande ;
 *    on peut payer d'avance, jusqu'au total de la commande (après clôture : jusqu'à la valeur reçue) ;
 *  - annulation tant que rien n'est reçu ni payé ; clôture d'une commande en partie reçue (le reste n'est plus attendu).
 * Dette fournisseur = valeur reçue − payé.
 */
final class PurchaseService
{
    private const LOCK = 'jek_purchase_reference';

    public function __construct(
        private readonly Database $db,
        private readonly PurchaseRepository $orders,
        private readonly SupplierRepository $suppliers,
        private readonly ProductRepository $products,
        private readonly ReferenceRepository $reference,
        private readonly StockRepository $stock,
        private readonly StockService $movements,
        private readonly TreasuryService $treasury,
        private readonly RateService $rates,
        private readonly ActivityLogger $logger,
        private readonly Auth $auth,
        private readonly SiteScope $sites,
        private readonly Numbering $numbering,
    ) {
    }

    /**
     * Nouvelle commande. Champs : supplier_id, warehouse_id, ordered_on, expected_on, supplier_ref, notes,
     * currency (monnaie des coûts, dollar par défaut ; convertis au taux de ordered_on, figé), lines [idArticle => [quantity, unit_cost]].
     */
    public function create(array $input): int
    {
        $data = Validator::validate($input, [
            'supplier_id' => 'required|int|min:1', 'warehouse_id' => 'required|int|min:1', 'ordered_on' => 'required|date',
            'expected_on' => 'date', 'supplier_ref' => 'string|max:60', 'notes' => 'string|max:255',
            'currency' => 'string|in:' . implode(',', Currency::codes()),
        ]);
        if ($data['ordered_on'] > date('Y-m-d')) {
            throw ValidationException::withMessage('ordered_on', t('stock.error_future'));
        }
        if ($data['expected_on'] !== null && $data['expected_on'] < $data['ordered_on']) {
            throw ValidationException::withMessage('expected_on', t('purchases.error_expected'));
        }
        $supplier = $this->suppliers->find($data['supplier_id']);
        if ($supplier === null || (int) $supplier['is_active'] !== 1) {
            throw Validator::fail('supplier_id', 'in');
        }
        $warehouse = $this->reference->warehouse($data['warehouse_id']);
        if ($warehouse === null || (int) $warehouse['is_active'] !== 1 || !$this->sites->allowsWarehouse((int) $warehouse['id'])) {
            throw Validator::fail('warehouse_id', 'in');
        }
        $currency = $data['currency'] ?? Currency::REFERENCE;
        $foreign = $currency !== Currency::REFERENCE;
        $rate = $this->rates->rate($currency, $data['ordered_on'], 'currency');
        $rows = [];
        $total = 0.0;
        foreach (is_array($input['lines'] ?? null) ? $input['lines'] : [] as $productId => $line) {
            $q = is_array($line) && is_scalar($line['quantity'] ?? null) ? trim(str_replace(',', '.', (string) $line['quantity'])) : '';
            if ($q === '') {
                continue;
            }
            $c = is_array($line) && is_scalar($line['unit_cost'] ?? null) ? trim(str_replace([',', ' '], ['.', ''], (string) $line['unit_cost'])) : '';
            $product = $this->products->find((int) $productId);
            $name = $product['name'] ?? '#' . $productId;
            if ($product === null || (int) $product['is_active'] !== 1) {
                throw ValidationException::withMessage('lines', t('purchases.error_product', ['product' => $name]));
            }
            if (!is_numeric($q) || (float) $q <= 0 || (float) $q > 99999999) {
                throw ValidationException::withMessage('lines', t('purchases.error_quantity', ['product' => $name]));
            }
            if (!is_numeric($c) || (float) $c < 0 || (float) $c > 99999999) {
                throw ValidationException::withMessage('lines', t('purchases.error_cost', ['product' => $name]));
            }
            $cost = $foreign ? Currency::unitUsd($currency, round((float) $c, 4), $rate) : round((float) $c, 4);
            $rows[(int) $productId] = [round((float) $q, 3), $cost, $foreign ? round((float) $c, 4) : null];
            $total += round((float) $q * $cost, 2);
        }
        if ($rows === []) {
            throw ValidationException::withMessage('lines', t('stock.error_no_line'));
        }
        if (count($rows) > StockService::BATCH_MAX) {
            throw ValidationException::withMessage('lines', t('stock.error_too_many_lines', ['max' => StockService::BATCH_MAX]));
        }

        return $this->locked(function () use ($data, $rows, $total, $supplier, $warehouse, $currency, $rate): int {
            $reference = $this->numbering->forWarehouse('purchase_orders', 'CF', $data['ordered_on'], (int) $warehouse['id']);
            $id = $this->orders->insert([
                'reference' => $reference, 'supplier_id' => (int) $supplier['id'], 'warehouse_id' => (int) $warehouse['id'],
                'ordered_on' => $data['ordered_on'], 'expected_on' => $data['expected_on'], 'supplier_ref' => $data['supplier_ref'],
                'notes' => $data['notes'], 'currency' => $currency, 'rate' => $rate, 'total' => round($total, 2), 'created_by' => $this->auth->user()?->id,
            ]);
            foreach ($rows as $productId => [$quantity, $cost, $costAmount]) {
                $this->orders->insertLine($id, $productId, $quantity, $cost, $costAmount);
            }
            $this->logger->log('create', 'purchase_order', $id, null, [
                'supplier' => $supplier['name'], 'warehouse' => $warehouse['name'], 'ordered_on' => $data['ordered_on'],
                'expected_on' => $data['expected_on'], 'items' => count($rows), 'total' => round($total, 2),
            ], $reference);

            return $id;
        });
    }

    /**
     * Réception : received_on, document (bon de livraison du fournisseur), notes, lines [idLigne => quantité reçue].
     * Une ligne vide ou à zéro n'est pas reçue cette fois.
     *
     * @return int identifiant du bon d'entrée créé
     */
    public function receive(int $id, array $input): int
    {
        $data = Validator::validate($input, ['received_on' => 'required|date', 'document' => 'string|max:60', 'notes' => 'string|max:255']);
        if ($data['received_on'] > date('Y-m-d')) {
            throw ValidationException::withMessage('received_on', t('stock.error_future'));
        }
        $given = is_array($input['lines'] ?? null) ? $input['lines'] : [];

        return $this->locked(function () use ($id, $data, $given): int {
            $o = $this->orders->lock($id) ?? throw HttpException::notFound();
            if (!in_array($o['status'], ['open', 'partial'], true)) {
                throw ValidationException::withMessage('received_on', t('purchases.error_not_open'));
            }
            if ($data['received_on'] < $o['ordered_on']) {
                throw ValidationException::withMessage('received_on', t('purchases.error_before_order'));
            }
            $lines = $this->orders->lines($id);
            $stockLines = [];
            $taken = [];
            $value = 0.0;
            $left = 0.0;
            foreach ($lines as $line) {
                $remaining = (float) $line['remaining'];
                $raw = is_scalar($given[$line['id']] ?? null) ? trim(str_replace(',', '.', (string) $given[$line['id']])) : '';
                $qty = 0.0;
                if ($raw !== '') {
                    if (!is_numeric($raw) || (float) $raw < 0 || round((float) $raw, 3) > round($remaining, 3)) {
                        throw ValidationException::withMessage('lines', t('purchases.error_received', ['product' => $line['product_name'], 'max' => format_qty($remaining), 'unit' => $line['unit']]));
                    }
                    $qty = round((float) $raw, 3);
                }
                if ($qty > 0) {
                    $stockLines[(int) $line['product_id']] = ['quantity' => (string) $qty, 'unit_cost' => (string) (float) $line['unit_cost']];
                    $taken[] = [(int) $line['id'], $qty];
                    $value += round($qty * (float) $line['unit_cost'], 2);
                }
                $left += max(0.0, round($remaining - $qty, 3));
            }
            if ($stockLines === []) {
                throw ValidationException::withMessage('lines', t('purchases.error_nothing'));
            }
            $reference = (string) $o['reference'];
            $voucherId = $this->movements->recordPurchase([
                'warehouse_id' => (int) $o['warehouse_id'], 'supplier_id' => (int) $o['supplier_id'], 'moved_on' => $data['received_on'],
                'document' => $data['document'] !== null ? mb_substr($reference . ' · ' . $data['document'], 0, 60) : $reference,
                'notes' => $data['notes'] ?? t('purchases.movement_note', ['ref' => $reference]),
            ], $stockLines);
            foreach ($taken as [$lineId, $qty]) {
                $this->orders->addReceived($lineId, $qty);
            }
            $status = $left > 0 ? 'partial' : 'received';
            $this->orders->setReceived($id, $value, $status);
            $this->orders->insertReceipt($id, $voucherId, $data['received_on'], $data['document'], $value, $this->auth->user()?->id);
            $this->logger->log('update', 'purchase_order', $id, ['status' => $o['status']], [
                'status' => $status, 'received_on' => $data['received_on'], 'items' => count($taken), 'value' => round($value, 2), 'document' => $data['document'],
            ], $reference);

            return $voucherId;
        });
    }

    /** Paiement au fournisseur : account_id, amount (dans la monnaie du compte ; la commande reste en dollars), moved_on, document. */
    public function pay(int $id, array $input): int
    {
        $data = Validator::validate($input, ['account_id' => 'required|int', 'amount' => 'required|numeric|min:0.01|max:999999999', 'document' => 'string|max:60']);
        $day = Validator::validate($input, ['moved_on' => 'date'])['moved_on'] ?? date('Y-m-d');
        if ($day > date('Y-m-d')) {
            throw ValidationException::withMessage('moved_on', t('stock.error_future'));
        }

        return $this->locked(function () use ($id, $data, $day): int {
            $o = $this->orders->lock($id) ?? throw HttpException::notFound();
            if ($o['status'] === 'cancelled') {
                throw ValidationException::withMessage('amount', t('purchases.error_cancelled'));
            }
            $cap = round((in_array($o['status'], ['received', 'closed'], true) ? (float) $o['received_value'] : (float) $o['total']) - (float) $o['paid_amount'], 2);
            $money = $this->treasury->receive((float) $data['amount'], max(0.0, $cap), $this->treasury->currencyOf((int) $data['account_id']), $day, 'amount', 'purchases.error_pay_max', 'amount');
            $amount = $money['usd'];
            $supplier = $this->suppliers->find((int) $o['supplier_id']);
            $movement = $this->treasury->recordSupplierPayment((int) $data['account_id'], $money, $day, [
                'label' => t('purchases.payment_label', ['ref' => $o['reference']]), 'counterpart' => $supplier['name'] ?? null,
                'document' => $data['document'], 'supplier_id' => (int) $o['supplier_id'], 'purchase_order_id' => $id,
            ]);
            $this->orders->addPaid($id, $amount);
            $this->logger->log('update', 'purchase_order', $id, ['paid_amount' => (float) $o['paid_amount']], ['paid_amount' => round((float) $o['paid_amount'] + $amount, 2)], (string) $o['reference']);

            return $movement;
        });
    }

    /**
     * Annule une commande sans réception ni paiement, ou clôture une commande en partie reçue (le reste n'est plus
     * attendu). Champ : reason.
     */
    public function close(int $id, array $input): void
    {
        $data = Validator::validate($input, ['reason' => 'required|string|max:255']);
        $this->locked(function () use ($id, $data): void {
            $o = $this->orders->lock($id) ?? throw HttpException::notFound();
            if ($o['status'] === 'open') {
                if ((float) $o['paid_amount'] > 0) {
                    throw ValidationException::withMessage('reason', t('purchases.error_paid'));
                }
                $status = 'cancelled';
            } elseif ($o['status'] === 'partial') {
                $status = 'closed';
            } else {
                throw ValidationException::withMessage('reason', t('purchases.error_not_open'));
            }
            $this->orders->setClosed($id, $status, $data['reason'], $this->auth->user()?->id);
            $this->logger->log('update', 'purchase_order', $id, ['status' => $o['status']], ['status' => $status, 'reason' => $data['reason']], (string) $o['reference']);
        });
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function locked(callable $work): mixed
    {
        if (!$this->stock->lock(self::LOCK)) {
            throw new HttpException(503, 'errors.busy');
        }
        try {
            return $this->db->transaction(static fn () => $work());
        } finally {
            $this->stock->unlock(self::LOCK);
        }
    }
}
