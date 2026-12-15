<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Domain\Movement;
use App\Repositories\ProductRepository;
use App\Repositories\ReferenceRepository;
use App\Repositories\StockRepository;
use App\Repositories\TransferRepository;
use App\Security\Auth;
use App\Security\SiteScope;

/**
 * Transfert entre sites, en deux temps (bon TS-AAAA-0001) :
 *  1. expédition par le site d'origine : chaque article sort de son dépôt (sortie « transit ») ; le bon est « en transit » ;
 *  2. réception par le site d'arrivée : les quantités reçues entrent dans le dépôt de destination (entrée « transit ») ;
 *     un manque est un écart, expliqué dans une note obligatoire ;
 *  ou annulation par le site d'origine tant que rien n'est reçu : tout revient dans le dépôt d'origine.
 * Chaque étape est enregistrée entièrement, ou pas du tout.
 */
final class TransferService
{
    private const LOCK = 'jek_site_transfer_reference';

    public function __construct(
        private readonly Database $db,
        private readonly TransferRepository $transfers,
        private readonly StockService $movements,
        private readonly StockRepository $stock,
        private readonly ProductRepository $products,
        private readonly ReferenceRepository $reference,
        private readonly ActivityLogger $logger,
        private readonly Auth $auth,
        private readonly SiteScope $sites,
        private readonly \App\Core\Numbering $numbering,
    ) {
    }

    /** Le dépôt de destination est-il sur un autre site que celui d'origine ? (aiguillage du formulaire de mouvement) */
    public function crossesSites(mixed $from, mixed $to): bool
    {
        $a = is_scalar($from) ? $this->reference->warehouse((int) $from) : null;
        $b = is_scalar($to) ? $this->reference->warehouse((int) $to) : null;

        return $a !== null && $b !== null && (int) $a['site_id'] !== (int) $b['site_id'];
    }

    /**
     * Expédie des articles vers un dépôt d'un autre site. $common : warehouse_id (origine), to_warehouse_id, state,
     * moved_on (date d'expédition), document (transporteur ou n° de pièce), notes ; $lines : [idArticle => ['quantity' => …]].
     *
     * @return int identifiant du bon
     */
    public function ship(array $common, array $lines): int
    {
        $this->authorize();
        $data = Validator::validate($common, [
            'warehouse_id' => 'required|int|min:1', 'to_warehouse_id' => 'required|int|min:1', 'moved_on' => 'required|date',
            'document' => 'string|max:120', 'notes' => 'string|max:255',
        ]);
        $state = Movement::state(Movement::TRANSFER, is_string($common['state'] ?? null) ? $common['state'] : null);
        if ($data['moved_on'] > date('Y-m-d')) {
            throw ValidationException::withMessage('moved_on', t('stock.error_future'));
        }
        $from = $this->reference->warehouse($data['warehouse_id']);
        if ($from === null || (int) $from['is_active'] !== 1 || !$this->sites->allowsWarehouse((int) $from['id'])) {
            throw Validator::fail('warehouse_id', 'in');
        }
        $to = $this->reference->warehouse($data['to_warehouse_id']);
        if ($to === null || (int) $to['is_active'] !== 1) {
            throw Validator::fail('to_warehouse_id', 'in');
        }
        if ((int) $to['site_id'] === (int) $from['site_id']) {
            throw ValidationException::withMessage('to_warehouse_id', t('transfers.error_same_site'));
        }
        $rows = [];
        foreach ($lines as $productId => $line) {
            $value = is_array($line) && is_scalar($line['quantity'] ?? null) ? trim((string) $line['quantity']) : '';
            if ($value !== '') {
                $rows[(int) $productId] = $value;
            }
        }
        if ($rows === []) {
            throw ValidationException::withMessage('lines', t('stock.error_no_line'));
        }
        if (count($rows) > StockService::BATCH_MAX) {
            throw ValidationException::withMessage('lines', t('stock.error_too_many_lines', ['max' => StockService::BATCH_MAX]));
        }

        return $this->locked(function () use ($data, $state, $from, $to, $rows): int {
            $user = $this->auth->user();
            $reference = $this->numbering->forWarehouse('site_transfers', 'TS', $data['moved_on'], (int) $from['id']);
            $id = $this->transfers->insert([
                'reference' => $reference, 'from_warehouse_id' => (int) $from['id'], 'to_warehouse_id' => (int) $to['id'], 'state' => $state,
                'shipped_on' => $data['moved_on'], 'carrier' => $data['document'], 'notes' => $data['notes'], 'created_by' => $user?->id,
            ]);
            foreach ($rows as $productId => $quantity) {
                $movementId = $this->line($productId, fn (): int => $this->movements->recordTransit([
                    'type' => Movement::OUT, 'state' => $state, 'product_id' => $productId, 'warehouse_id' => (int) $from['id'],
                    'quantity' => $quantity, 'moved_on' => $data['moved_on'], 'document' => $reference,
                    'notes' => t('transfers.movement_note_out', ['site' => $to['site_name'], 'warehouse' => $to['name']]),
                ], $id));
                $movement = $this->stock->find($movementId) ?? throw new HttpException(500, 'errors.server');
                $this->transfers->insertLine($id, $productId, (float) $movement['quantity'], (float) $movement['unit_cost']);
            }
            $this->logger->log('create', 'site_transfer', $id, null, [
                'from' => $from['site_name'] . ' · ' . $from['name'], 'to' => $to['site_name'] . ' · ' . $to['name'],
                'state' => $state, 'shipped_on' => $data['moved_on'], 'items' => count($rows), 'carrier' => $data['document'],
            ], $reference);

            return $id;
        });
    }

    /**
     * Réceptionne un bon en transit : received_on, notes, lines [idLigne => quantité reçue]. Une ligne laissée vide est
     * reçue en entier ; recevoir moins que l'envoyé exige une note qui explique l'écart.
     */
    public function receive(int $id, array $input): void
    {
        $this->authorize();
        $data = Validator::validate($input, ['received_on' => 'required|date', 'notes' => 'string|max:255']);
        if ($data['received_on'] > date('Y-m-d')) {
            throw ValidationException::withMessage('received_on', t('stock.error_future'));
        }
        $given = is_array($input['lines'] ?? null) ? $input['lines'] : [];

        $this->locked(function () use ($id, $data, $given): void {
            $t = $this->transfers->lock($id) ?? throw HttpException::notFound();
            if ($t['status'] !== 'transit') {
                throw ValidationException::withMessage('received_on', t('transfers.error_not_in_transit'));
            }
            if (!$this->sites->allowsWarehouse((int) $t['to_warehouse_id'])) {
                throw HttpException::forbidden();
            }
            if ($data['received_on'] < $t['shipped_on']) {
                throw ValidationException::withMessage('received_on', t('transfers.error_before_shipping'));
            }
            $gap = false;
            $received = [];
            foreach ($this->transfers->lines($id) as $line) {
                $sent = (float) $line['quantity'];
                $raw = is_scalar($given[$line['id']] ?? null) ? trim(str_replace(',', '.', (string) $given[$line['id']])) : '';
                if ($raw === '') {
                    $qty = $sent;
                } elseif (!is_numeric($raw) || (float) $raw < 0 || round((float) $raw, 3) > $sent) {
                    throw ValidationException::withMessage('lines', t('transfers.error_received', ['product' => $line['product_name'], 'max' => format_qty($sent), 'unit' => $line['unit']]));
                } else {
                    $qty = round((float) $raw, 3);
                }
                $gap = $gap || $qty < $sent;
                $received[] = [$line, $qty];
            }
            if ($gap && $data['notes'] === null) {
                throw ValidationException::withMessage('notes', t('transfers.error_gap_note'));
            }
            $reference = (string) $t['reference'];
            foreach ($received as [$line, $qty]) {
                if ($qty > 0) {
                    $this->line((int) $line['product_id'], fn (): int => $this->movements->recordTransit([
                        'type' => Movement::IN, 'state' => $t['state'], 'product_id' => (int) $line['product_id'], 'warehouse_id' => (int) $t['to_warehouse_id'],
                        'quantity' => $qty, 'moved_on' => $data['received_on'], 'document' => $reference, 'notes' => t('transfers.movement_note_in'),
                    ], $id));
                }
                $this->transfers->setLineReceived((int) $line['id'], $qty);
            }
            $this->transfers->setReceived($id, $data['received_on'], $data['notes'], $this->auth->user()?->id);
            $this->logger->log('update', 'site_transfer', $id, ['status' => 'transit'], [
                'status' => 'received', 'received_on' => $data['received_on'], 'gap' => $gap ? 'yes' : 'no', 'notes' => $data['notes'],
            ], $reference);
        });
    }

    /** Annule un bon en transit (site d'origine) : toute la marchandise revient dans le dépôt d'origine. */
    public function cancel(int $id, array $input): void
    {
        $this->authorize();
        $data = Validator::validate($input, ['reason' => 'required|string|max:255']);

        $this->locked(function () use ($id, $data): void {
            $t = $this->transfers->lock($id) ?? throw HttpException::notFound();
            if ($t['status'] !== 'transit') {
                throw ValidationException::withMessage('reason', t('transfers.error_not_in_transit'));
            }
            if (!$this->sites->allowsWarehouse((int) $t['from_warehouse_id'])) {
                throw HttpException::forbidden();
            }
            $reference = (string) $t['reference'];
            foreach ($this->transfers->lines($id) as $line) {
                $this->movements->recordTransit([
                    'type' => Movement::IN, 'state' => $t['state'], 'product_id' => (int) $line['product_id'], 'warehouse_id' => (int) $t['from_warehouse_id'],
                    'quantity' => (float) $line['quantity'], 'moved_on' => date('Y-m-d'), 'document' => $reference, 'notes' => t('transfers.movement_note_back'),
                ], $id);
            }
            $this->transfers->setCancelled($id, $data['reason'], $this->auth->user()?->id);
            $this->logger->log('update', 'site_transfer', $id, ['status' => 'transit'], ['status' => 'cancelled', 'reason' => $data['reason']], $reference);
        });
    }

    private function authorize(): void
    {
        if (!$this->auth->user()?->can('stock.move')) {
            throw HttpException::forbidden();
        }
    }

    /**
     * Mouvement d'une ligne : une erreur propre à l'article (quantité, stock insuffisant…) est rapportée avec son nom.
     *
     * @param callable(): int $record
     */
    private function line(int $productId, callable $record): int
    {
        try {
            return $record();
        } catch (ValidationException $e) {
            $own = array_intersect_key($e->errors, ['product_id' => 1, 'quantity' => 1]);
            if ($own === []) {
                throw $e;
            }
            $product = $this->products->find($productId);
            throw ValidationException::withMessage('lines', ($product['name'] ?? '#' . $productId) . ' : ' . implode(' ', $own));
        }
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
