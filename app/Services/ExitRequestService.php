<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Numbering;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Domain\Movement;
use App\Repositories\ExitRequestRepository;
use App\Repositories\ProductRepository;
use App\Repositories\ReferenceRepository;
use App\Repositories\StockRepository;
use App\Security\Auth;
use App\Security\SiteScope;

/**
 * Sorties hors vente (perte, consommation, périmé…) : sans client ni reçu de caisse, elles attendent l'accord de la Direction
 * (droit exits.approve). La demande ne touche pas au stock ; l'accord enregistre la sortie du jour et son bon (BS).
 */
final class ExitRequestService
{
    private const LOCK = 'jek_exit_request_reference';
    /** Verrou de numérotation des mouvements (StockService), pris avant la transaction : les numéros lus sont à jour. */
    private const MOVEMENT_LOCK = 'jek_movement_reference';

    public function __construct(
        private readonly Database $db,
        private readonly ExitRequestRepository $requests,
        private readonly StockService $movements,
        private readonly StockRepository $stock,
        private readonly ProductRepository $products,
        private readonly ReferenceRepository $reference,
        private readonly SiteScope $sites,
        private readonly Auth $auth,
        private readonly ActivityLogger $logger,
        private readonly Numbering $numbering,
    ) {
    }

    /**
     * Champs : state, warehouse_id, reason, document, notes (obligatoires avec le motif « Autre ») ; lines : [idArticle => ['quantity' => …]].
     *
     * @return string numéro de la demande (DS-AAAA-0001)
     */
    public function create(array $input, array $lines): string
    {
        $state = Movement::state(Movement::OUT, is_string($input['state'] ?? null) ? $input['state'] : null);
        if (($input['reason'] ?? '') === Movement::SALE) {
            throw ValidationException::withMessage('reason', t('stock.error_sale_manual'));
        }
        $data = Validator::validate($input, [
            'warehouse_id' => 'required|int|min:1',
            'reason' => 'required|string|in:' . implode(',', array_diff(Movement::reasonsFor(Movement::OUT, $state), [Movement::SALE, Movement::TRANSIT])),
            'document' => 'string|max:60',
            'notes' => (($input['reason'] ?? '') === 'other' ? 'required|' : '') . 'string|max:255',
        ]);
        $warehouse = $this->reference->warehouse($data['warehouse_id']);
        if ($warehouse === null || (int) $warehouse['is_active'] !== 1 || !$this->sites->allowsWarehouse((int) $warehouse['id'])) {
            throw Validator::fail('warehouse_id', 'in');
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

        return $this->locked([self::LOCK], fn (): string => $this->db->transaction(function () use ($data, $state, $warehouse, $rows): string {
            $names = [];
            foreach ($rows as $productId => $value) {
                $product = $this->products->find($productId);
                $fail = static fn (string $m): ValidationException => ValidationException::withMessage('lines', ($product['name'] ?? '#' . $productId) . ' : ' . $m);
                if ($product === null || (int) $product['is_active'] !== 1) {
                    throw $fail(t('reservations.error_product'));
                }
                try {
                    $quantity = round((float) Validator::validate(['quantity' => $value], ['quantity' => 'required|numeric|min:0.001|max:99999999'])['quantity'], 3);
                } catch (ValidationException $e) {
                    throw $fail(implode(' ', $e->errors));
                }
                // Contrôle du jour, pour ne pas demander l'impossible ; le stock est revérifié à l'accord.
                $level = $this->stock->lockLevel($productId, (int) $warehouse['id']);
                $free = round($state === Movement::BAD ? $level['bad'] : $level['good'] - $level['reserved'], 3);
                if ($quantity > $free) {
                    throw $fail(t('exits.error_stock', ['available' => format_qty(max(0.0, $free)), 'unit' => $product['unit'], 'warehouse' => $warehouse['name']]));
                }
                $rows[$productId] = $quantity;
                $names[] = $product['sku'] . ' × ' . format_qty($quantity) . ' ' . $product['unit'];
            }
            $reference = $this->numbering->forWarehouse('stock_requests', 'DS', date('Y-m-d'), (int) $warehouse['id']);
            $id = $this->requests->insert([
                'reference' => $reference, 'state' => $state, 'reason' => $data['reason'], 'warehouse_id' => (int) $warehouse['id'],
                'document' => $data['document'], 'notes' => $data['notes'], 'created_by' => $this->auth->user()?->id,
            ], $rows);
            $this->logger->log('create', 'stock_request', $id, null, ['warehouse' => $warehouse['name'], 'reason' => $data['reason'], 'notes' => $data['notes'], 'lines' => implode(' ; ', $names)], $reference);

            return $reference;
        }));
    }

    /** Accord : la sortie est enregistrée aujourd'hui. @return int bon de sortie */
    public function approve(int $id): int
    {
        $this->authorize();

        return $this->locked([self::MOVEMENT_LOCK], fn (): int => $this->db->transaction(function () use ($id): int {
            $q = $this->pending($id);
            $requester = (string) $this->db->fetchValue("SELECT CONCAT(first_name, ' ', last_name) FROM users WHERE id = :id", ['id' => (int) $q['created_by']]);
            $ids = $this->movements->recordBatch([
                'type' => Movement::OUT, 'state' => $q['state'], 'reason' => $q['reason'], 'warehouse_id' => (int) $q['warehouse_id'], 'moved_on' => date('Y-m-d'),
                'document' => $q['document'] ?? $q['reference'],
                'notes' => mb_substr(implode(' · ', array_filter([$q['reference'], $requester, $q['notes']])), 0, 255),
            ], array_map(static fn (float $quantity): array => ['quantity' => (string) $quantity], $this->requests->lines($id)));
            $voucher = (int) ($this->stock->find($ids[0])['voucher_id'] ?? 0);
            $this->requests->decide($id, 'approved', $this->auth->user()?->id, null, $voucher);
            $this->logger->log('update', 'stock_request', $id, ['status' => 'pending'], ['status' => 'approved'], (string) $q['reference']);

            return $voucher;
        }));
    }

    public function refuse(int $id, array $input): void
    {
        $this->authorize();
        $note = Validator::validate($input, ['decision_note' => 'required|string|max:255'])['decision_note'];
        $this->close($id, 'refused', $note);
    }

    /** Le demandeur retire sa demande tant que la Direction n'a pas décidé. */
    public function cancel(int $id): void
    {
        $this->close($id, 'cancelled', null);
    }

    private function close(int $id, string $status, ?string $note): void
    {
        $this->db->transaction(function () use ($id, $status, $note): void {
            $q = $this->pending($id);
            if ($status === 'cancelled' && (int) $q['created_by'] !== $this->auth->user()?->id) {
                throw HttpException::forbidden();
            }
            $this->requests->decide($id, $status, $this->auth->user()?->id, $note, null);
            $this->logger->log('update', 'stock_request', $id, ['status' => 'pending'], ['status' => $status] + ($note !== null ? ['decision_note' => $note] : []), (string) $q['reference']);
        });
    }

    private function pending(int $id): array
    {
        $q = $this->requests->lock($id) ?? throw HttpException::notFound();
        if ($q['status'] !== ExitRequestRepository::PENDING) {
            throw ValidationException::withMessage('lines', t('exits.error_decided'));
        }

        return $q;
    }

    private function authorize(): void
    {
        if (!($this->auth->user()?->can('exits.approve') ?? false)) {
            throw HttpException::forbidden();
        }
    }

    /** @param list<string> $names */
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
}
