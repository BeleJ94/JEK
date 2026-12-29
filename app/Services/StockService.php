<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Domain\Currency;
use App\Domain\Movement;
use App\Domain\StockSettings;
use App\Repositories\ProductRepository;
use App\Repositories\ReferenceRepository;
use App\Repositories\StockRepository;
use App\Repositories\SupplierRepository;
use App\Repositories\VoucherRepository;
use App\Security\Auth;
use App\Security\SiteScope;

/**
 * Mouvements de stock : entrée, sortie, transfert entre dépôts, ajustement d'inventaire, déclassement et remise en état.
 * Chaque mouvement touche le stock en bon état ou le stock en mauvais état (App\Domain\Movement).
 *
 * Un mouvement et la mise à jour des niveaux qu'il entraîne forment une seule transaction ; les niveaux touchés sont
 * verrouillés, deux saisies simultanées ne peuvent donc pas se marcher dessus. Un mouvement enregistré ne se modifie
 * pas : une erreur se corrige par un mouvement inverse ou par un ajustement, et tout reste traçable.
 *
 * La part du bon état réservée à des clients (stock_levels.reserved_quantity) est intouchable : aucun mouvement ne peut
 * faire passer le bon état sous cette quantité, sauf la livraison de la réservation elle-même ($release).
 *
 * Tout mouvement saisi à la main est justifié par un bon de stock (stock_vouchers) qui réunit ses articles : record()
 * et recordBatch() le créent. Les mouvements d'une livraison ou d'un retour client ont déjà leur pièce (bon de
 * livraison, avoir) : ils passent par recordLinked(), sans bon de stock.
 */
final class StockService
{
    private const NUMBERING_LOCK = 'jek_movement_reference';

    /** Vrai pendant recordPurchase : le coût de la commande s'applique même si l'utilisateur ne voit pas les coûts. */
    private bool $purchaseCost = false;

    public function __construct(
        private readonly Database $db,
        private readonly StockRepository $stock,
        private readonly ProductRepository $products,
        private readonly ReferenceRepository $reference,
        private readonly SupplierRepository $suppliers,
        private readonly ActivityLogger $logger,
        private readonly Auth $auth,
        private readonly StockSettings $settings,
        private readonly VoucherRepository $vouchers,
        private readonly SiteScope $sites,
        private readonly \App\Core\Numbering $numbering,
        private readonly RateService $rates,
    ) {
    }

    /** Nombre maximal d'articles d'une saisie par lot. */
    public const BATCH_MAX = 200;

    /**
     * Enregistre le même mouvement pour plusieurs articles (sortie de plusieurs articles, réception d'une livraison,
     * inventaire d'un rayon…) : tout est enregistré, ou rien. $common porte les champs partagés (type, state,
     * warehouse_id, to_warehouse_id, reason, supplier_id, document, moved_on, notes, cost_currency) ; $lines est indexé par article :
     * [id => ['quantity' => …, 'unit_cost' => …]] (ou 'counted' pour un inventaire). Les lignes sans quantité sont ignorées.
     *
     * Les articles du lot forment un seul bon de stock.
     *
     * @return list<int> identifiants des mouvements, dans l'ordre des lignes
     */
    public function recordBatch(array $common, array $lines): array
    {
        $this->guardManual($common);
        $field = ($common['type'] ?? '') === Movement::ADJUST ? 'counted' : 'quantity';
        $rows = [];
        foreach ($lines as $productId => $line) {
            $value = is_array($line) && is_scalar($line[$field] ?? null) ? trim((string) $line[$field]) : '';
            if ($value !== '') {
                $rows[(int) $productId] = [$field => $value, 'unit_cost' => is_scalar($line['unit_cost'] ?? null) ? $line['unit_cost'] : null];
            }
        }
        if ($rows === []) {
            throw ValidationException::withMessage('lines', t('stock.error_no_line'));
        }
        if (count($rows) > self::BATCH_MAX) {
            throw ValidationException::withMessage('lines', t('stock.error_too_many_lines', ['max' => self::BATCH_MAX]));
        }
        unset($common['product_id'], $common['quantity'], $common['counted'], $common['unit_cost'], $common['lines']);

        // Le verrou de numérotation est tenu pendant tout le lot (il est réentrant) : les références se suivent.
        if (!$this->stock->lock(self::NUMBERING_LOCK)) {
            throw new HttpException(503, 'errors.busy');
        }
        try {
            return $this->db->transaction(function () use ($common, $rows): array {
                $ids = [];
                foreach ($rows as $productId => $row) {
                    try {
                        $ids[] = $this->apply($row + ['product_id' => $productId] + $common, 0.0);
                    } catch (ValidationException $e) {
                        // Erreur propre à la ligne : elle est rapportée avec le nom de l'article ; les autres (date, dépôt…) telles quelles.
                        $own = array_intersect_key($e->errors, ['product_id' => 1, 'quantity' => 1, 'counted' => 1, 'unit_cost' => 1]);
                        if ($own === []) {
                            throw $e;
                        }
                        $product = $this->products->find($productId);
                        throw ValidationException::withMessage('lines', ($product['name'] ?? '#' . $productId) . ' : ' . implode(' ', $own));
                    }
                }
                $this->issueVoucher($ids);

                return $ids;
            });
        } finally {
            $this->stock->unlock(self::NUMBERING_LOCK);
        }
    }

    /**
     * Réception d'une commande fournisseur : entrées « Achat » au coût de la commande, réunies sur un bon d'entrée.
     * $common : warehouse_id, supplier_id, moved_on, document, notes ; $lines : [idArticle => [quantity, unit_cost]].
     * Appel réservé à PurchaseService, dans sa transaction.
     *
     * @return int identifiant du bon d'entrée
     */
    public function recordPurchase(array $common, array $lines): int
    {
        $this->purchaseCost = true;
        try {
            $ids = $this->recordBatch(['type' => Movement::IN, 'state' => Movement::GOOD, 'reason' => 'purchase'] + $common, $lines);
        } finally {
            $this->purchaseCost = false;
        }

        return (int) ($this->stock->find($ids[0])['voucher_id'] ?? 0);
    }

    /**
     * Enregistre le mouvement d'un seul article, justifié par son bon de stock. Mêmes champs que apply().
     *
     * @return int identifiant du mouvement
     */
    public function record(array $input): int
    {
        $this->guardManual($input);
        if (!$this->stock->lock(self::NUMBERING_LOCK)) {
            throw new HttpException(503, 'errors.busy');
        }
        try {
            return $this->db->transaction(function () use ($input): int {
                $id = $this->apply($input, 0.0);
                $this->issueVoucher([$id]);

                return $id;
            });
        } finally {
            $this->stock->unlock(self::NUMBERING_LOCK);
        }
    }

    /**
     * Une entrée ou une sortie saisie à la main n'est directe que pour la Direction : les autres passent par ExitRequestService,
     * et un achat par la réception de sa commande (recordPurchase).
     */
    private function guardManual(array $input): void
    {
        $user = $this->auth->user();
        if (in_array($input['type'] ?? '', [Movement::IN, Movement::OUT], true) && !$this->purchaseCost && $user !== null && !$user->can('exits.approve')) {
            throw HttpException::forbidden();
        }
    }

    /**
     * Mouvement qui a déjà sa pièce (sortie d'une livraison : bon de livraison ; entrée d'un retour client : avoir) :
     * aucun bon de stock n'est créé. Appel réservé à ReservationService.
     *
     * @param float $release quantité réservée que ce mouvement livre
     * @param bool  $granted retour accordé par qui n'a pas le droit de mouvement (Financier) : l'accord en tient lieu
     */
    public function recordLinked(array $input, float $release = 0.0, bool $granted = false): int
    {
        return $this->apply($input, $release, null, $granted);
    }

    /**
     * Mouvement d'un transfert entre sites (sortie à l'expédition, entrée à la réception ou au retour) : motif « transit »,
     * rattaché au bon TS, sans bon de stock. Appel réservé à TransferService, dans sa transaction.
     */
    public function recordTransit(array $input, int $transferId): int
    {
        return $this->apply(['reason' => Movement::TRANSIT] + $input, 0.0, $transferId);
    }

    /**
     * Crée le bon de stock des mouvements qui viennent d'être enregistrés (mêmes type, dépôt, motif, date) et les y
     * rattache. À appeler dans la transaction, sous le verrou de numérotation.
     *
     * @param list<int> $ids
     */
    private function issueVoucher(array $ids): int
    {
        $m = $this->stock->find($ids[0]) ?? throw new HttpException(500, 'errors.server');
        $id = $this->vouchers->insert([
            'reference' => $this->numbering->forWarehouse('stock_vouchers', VoucherRepository::PREFIXES[(string) $m['type']] ?? 'BE', (string) $m['moved_on'], (int) $m['warehouse_id']),
            'type' => $m['type'], 'state' => $m['state'], 'reason' => $m['reason'], 'warehouse_id' => $m['warehouse_id'],
            'to_warehouse_id' => $m['to_warehouse_id'], 'supplier_id' => $m['supplier_id'], 'document' => $m['document'],
            'moved_on' => $m['moved_on'], 'notes' => $m['notes'], 'created_by' => $this->auth->user()?->id,
        ]);
        $this->vouchers->attach($id, $ids);

        return $id;
    }

    /**
     * Enregistre un mouvement. Champs : type, state (good | bad), product_id, warehouse_id, quantity (ou counted pour
     * un ajustement), to_warehouse_id (transfert), unit_cost, cost_currency et supplier_id (entrée), reason, document, moved_on, notes.
     *
     * @param float $release quantité réservée que ce mouvement livre : elle est libérée du dépôt avant le contrôle du
     *                       disponible (appel réservé à ReservationService)
     * @param ?int  $transferId  bon de transfert entre sites (motif « transit », appel de recordTransit seulement)
     * @param bool  $granted     droit de mouvement déjà vérifié par l'appelant (recordLinked)
     * @return int identifiant du mouvement
     */
    private function apply(array $input, float $release, ?int $transferId = null, bool $granted = false): int
    {
        $type = (string) ($input['type'] ?? '');
        if (!in_array($type, Movement::TYPES, true)) {
            throw Validator::fail('type', 'in');
        }
        $user = $this->auth->user();
        if (!$granted && $user !== null && !$user->can(Movement::permission($type))) {
            throw HttpException::forbidden();
        }
        $adjust = $type === Movement::ADJUST;
        $state = Movement::state($type, is_string($input['state'] ?? null) ? $input['state'] : null);
        $data = Validator::validate($input, [
            'product_id' => 'required|int|min:1',
            'warehouse_id' => 'required|int|min:1',
            'to_warehouse_id' => ($type === Movement::TRANSFER ? 'required|' : '') . 'int|min:1',
            'quantity' => ($adjust ? '' : 'required|') . 'numeric|min:0.001|max:99999999',
            'counted' => ($adjust ? 'required|' : '') . 'numeric|min:0|max:99999999',
            'unit_cost' => 'numeric|min:0|max:99999999',
            'cost_currency' => 'string|in:' . implode(',', Currency::codes()),
            'supplier_id' => 'int|min:1',
            'reason' => 'string|in:' . implode(',', Movement::reasonsFor($type, $state)),
            'document' => 'string|max:60',
            'moved_on' => 'required|date',
            'notes' => 'string|max:255',
        ]);
        if ($data['moved_on'] > date('Y-m-d')) {
            throw ValidationException::withMessage('moved_on', t('stock.error_future'));
        }
        // Vente : seulement par la livraison d'une réservation (qui libère une retenue), jamais à la main —
        // sinon la marchandise sortirait sans facture ni suivi de paiement, ou deux fois.
        if ($data['reason'] === Movement::SALE && $release <= 0) {
            throw ValidationException::withMessage('reason', t('stock.error_sale_manual'));
        }
        // Transit : seulement par un transfert entre sites (expédition, réception), jamais à la main.
        if ($data['reason'] === Movement::TRANSIT && $transferId === null) {
            throw ValidationException::withMessage('reason', t('stock.error_transit_manual'));
        }
        $data['reason'] ??= array_values(array_diff(Movement::reasonsFor($type, $state), [Movement::SALE, Movement::TRANSIT]))[0];
        // Le dépôt touché (l'origine d'un transfert) appartient à un site de l'utilisateur ; la destination peut être ailleurs.
        $warehouse = $this->reference->warehouse($data['warehouse_id']);
        if ($warehouse === null || (int) $warehouse['is_active'] !== 1 || !$this->sites->allowsWarehouse((int) $warehouse['id'])) {
            throw Validator::fail('warehouse_id', 'in');
        }
        $destination = null;
        if ($type === Movement::TRANSFER) {
            $destination = $this->reference->warehouse($data['to_warehouse_id']);
            if ($destination === null || (int) $destination['is_active'] !== 1) {
                throw Validator::fail('to_warehouse_id', 'in');
            }
            if ((int) $destination['id'] === (int) $warehouse['id']) {
                throw ValidationException::withMessage('to_warehouse_id', t('stock.error_same_warehouse'));
            }
            // Vers un autre site, la marchandise voyage : expédition puis réception (TransferService), pas de transfert immédiat.
            if ((int) $destination['site_id'] !== (int) $warehouse['site_id']) {
                throw ValidationException::withMessage('to_warehouse_id', t('stock.error_other_site'));
            }
        }
        $supplier = null;
        if ($type === Movement::IN && $data['supplier_id'] !== null) {
            $supplier = $this->suppliers->find($data['supplier_id']) ?? throw Validator::fail('supplier_id', 'in');
        }
        // Seuls ceux qui voient les coûts peuvent en saisir un ; sinon l'entrée est valorisée au coût actuel de l'article.
        // Coût saisi par qui voit les coûts ; coût d'une commande fournisseur quel que soit l'utilisateur (le magasinier réceptionne).
        $unitCost = $type === Movement::IN && ($user === null || $user->can('costs.view') || $this->purchaseCost) ? $data['unit_cost'] : null;
        // Coût en francs ou en euros : converti au taux du jour de l'entrée ; la saisie est gardée sur le mouvement.
        $costCurrency = null;
        $costAmount = null;
        if ($unitCost !== null && ($data['cost_currency'] ?? Currency::REFERENCE) !== Currency::REFERENCE) {
            $costCurrency = $data['cost_currency'];
            $costAmount = round((float) $unitCost, 4);
            $unitCost = Currency::unitUsd($costCurrency, $costAmount, $this->rates->rate($costCurrency, $data['moved_on'], 'cost_currency'));
        }

        if (!$this->stock->lock(self::NUMBERING_LOCK)) {
            throw new HttpException(503, 'errors.busy');
        }
        try {
            return $this->db->transaction(function () use ($type, $state, $data, $warehouse, $destination, $supplier, $unitCost, $costCurrency, $costAmount, $user, $release, $transferId): int {
                $product = $this->products->lock($data['product_id']);
                if ($product === null || (int) $product['is_active'] !== 1) {
                    throw Validator::fail('product_id', 'in');
                }
                $productId = (int) $product['id'];
                $warehouseId = (int) $warehouse['id'];
                $unit = (string) $product['unit'];
                // Verrous pris dans l'ordre des identifiants de dépôt : deux transferts croisés ne se bloquent pas.
                $levels = [];
                $ids = $destination !== null ? [$warehouseId, (int) $destination['id']] : [$warehouseId];
                sort($ids);
                foreach ($ids as $id) {
                    $levels[$id] = $this->stock->lockLevel($productId, $id);
                }
                $here = $levels[$warehouseId];
                $before = $here[$state];
                // Changement d'état : le bon état du même dépôt varie en sens inverse du mauvais.
                $swap = $type === Movement::DOWNGRADE || $type === Movement::RESTORE;

                if ($type === Movement::ADJUST) {
                    $quantity = round((float) $data['counted'] - $before, 3);
                    if ($quantity === 0.0) {
                        throw ValidationException::withMessage('counted', t('stock.error_no_gap', ['quantity' => format_qty($before), 'unit' => $unit]));
                    }
                } else {
                    $quantity = round((float) $data['quantity'], 3);
                }
                $after = round($before + Movement::sign($type, $quantity), 3);
                $goodAfter = $swap ? round($here['good'] - Movement::sign($type, $quantity), 3) : ($state === Movement::GOOD ? $after : $here['good']);

                // État dont le stock devient insuffisant : celui du mouvement, ou le bon état pour un déclassement.
                $field = $type === Movement::ADJUST ? 'counted' : 'quantity';
                $short = $goodAfter < 0 ? [Movement::GOOD, $here['good']] : ($after < 0 ? [$state, $before] : null);
                if ($short !== null && !$this->settings->allowNegative) {
                    throw ValidationException::withMessage($field, t('stock.error_insufficient', [
                        'available' => format_qty($short[1]), 'unit' => $unit, 'warehouse' => $warehouse['name'],
                        'state' => mb_strtolower(t('stock_state.' . $short[0])),
                    ]));
                }
                // Marchandise réservée à des clients : elle ne sort que par la livraison de sa réservation.
                $reserved = $here['reserved'];
                if ($release > 0) {
                    $reserved = max(0.0, round($reserved - $release, 3));
                    $this->stock->setReserved($productId, $warehouseId, $reserved);
                }
                if ($goodAfter < $here['good'] && $goodAfter < $reserved) {
                    throw ValidationException::withMessage($field, t('stock.error_reserved', [
                        'available' => format_qty(max(0.0, $here['good'] - $reserved)), 'reserved' => format_qty($reserved), 'unit' => $unit, 'warehouse' => $warehouse['name'],
                    ]));
                }

                $cost = (float) $product['cost'];
                if ($type === Movement::IN && $unitCost !== null) {
                    // Coût unitaire moyen pondéré : le stock présent garde son coût, l'entrée apporte le sien.
                    $total = max(0.0, $this->stock->total($productId));
                    $newCost = $total + $quantity > 0 ? ($total * $cost + $quantity * (float) $unitCost) / ($total + $quantity) : (float) $unitCost;
                    $this->products->setCost($productId, $newCost);
                    $cost = (float) $unitCost;
                }

                $this->stock->setLevel($productId, $warehouseId, $state, $after);
                if ($swap) {
                    $this->stock->setLevel($productId, $warehouseId, Movement::GOOD, $goodAfter);
                }
                if ($destination !== null) {
                    $this->stock->setLevel($productId, (int) $destination['id'], $state, $levels[(int) $destination['id']][$state] + $quantity);
                }
                $movement = [
                    'reference' => $this->numbering->forWarehouse('stock_movements', 'MV', $data['moved_on'], $warehouseId, 'Ym'),
                    'type' => $type, 'state' => $state, 'reason' => $data['reason'], 'product_id' => $productId, 'warehouse_id' => $warehouseId,
                    'to_warehouse_id' => $destination !== null ? (int) $destination['id'] : null,
                    'quantity' => $quantity, 'unit_cost' => round($cost, 4), 'cost_currency' => $costCurrency, 'cost_amount' => $costAmount, 'balance_after' => $after,
                    'supplier_id' => $supplier !== null ? (int) $supplier['id'] : null,
                    'document' => $data['document'], 'moved_on' => $data['moved_on'], 'notes' => $data['notes'],
                    'created_by' => $user?->id, 'transfer_id' => $transferId,
                ];
                $id = $this->stock->insert($movement);

                $this->logger->log('create', 'stock_movement', $id, null, [
                    'type' => $type, 'state' => $state, 'reason' => $data['reason'], 'product' => $product['sku'] . ' — ' . $product['name'],
                    'warehouse' => $warehouse['name'], 'to_warehouse' => $destination['name'] ?? null,
                    'quantity' => format_qty($quantity) . ' ' . $unit, 'balance_after' => format_qty($after) . ' ' . $unit,
                    'supplier' => $supplier['name'] ?? null, 'document' => $data['document'], 'moved_on' => $data['moved_on'],
                ], $movement['reference'] . ' · ' . $product['name']);

                return $id;
            });
        } finally {
            $this->stock->unlock(self::NUMBERING_LOCK);
        }
    }
}
