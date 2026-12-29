<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Numbering;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Domain\Movement;
use App\Domain\Reservation;
use App\Repositories\ReservationRepository;
use App\Repositories\ReturnRequestRepository;
use App\Repositories\StockRepository;
use App\Security\Auth;

/**
 * Retour client en deux temps : le dépôt constate ce qui revient, puis le Financier ou la Direction (droit returns.approve)
 * accorde l'avoir. Le stock, l'avoir et la dette du client ne changent qu'à l'accord, daté du jour.
 */
final class ReturnRequestService
{
    private const LOCK = 'jek_return_request_reference';

    public function __construct(
        private readonly Database $db,
        private readonly ReturnRequestRepository $requests,
        private readonly ReservationRepository $reservations,
        private readonly ReservationService $sales,
        private readonly StockRepository $stock,
        private readonly Auth $auth,
        private readonly ActivityLogger $logger,
        private readonly Numbering $numbering,
    ) {
    }

    /**
     * Champs : returned_on, reason (obligatoire), state (good | bad), lines : [idLigne => quantité].
     *
     * @return string numéro du retour (DR-AAAA-0001)
     */
    public function create(int $reservationId, array $input): string
    {
        $data = Validator::validate($input, ['returned_on' => 'date', 'reason' => 'required|string|max:255', 'state' => 'string|in:' . implode(',', Movement::STATES)]);
        $day = $data['returned_on'] ?? date('Y-m-d');
        if ($day > date('Y-m-d')) {
            throw ValidationException::withMessage('returned_on', t('stock.error_future'));
        }
        $wanted = is_array($input['lines'] ?? null) ? $input['lines'] : [];

        return $this->locked(fn (): string => $this->db->transaction(function () use ($reservationId, $data, $day, $wanted): string {
            $r = $this->reservations->lock($reservationId) ?? throw HttpException::notFound();
            if ($r['status'] === Reservation::CANCELLED) {
                throw ValidationException::withMessage('reason', t('reservations.error_state'));
            }
            $waiting = $this->requests->pendingLines($reservationId);
            $rows = [];
            $names = [];
            foreach ($this->reservations->lines($reservationId) as $line) {
                $raw = $wanted[$line['id']] ?? '';
                $value = is_scalar($raw) ? trim(str_replace([' ', ','], ['', '.'], (string) $raw)) : '';
                $left = max(0.0, round((float) $line['returnable'] - ($waiting[(int) $line['id']] ?? 0.0), 3));
                $quantity = is_numeric($value) ? round((float) $value, 3) : 0.0;
                if (($value !== '' && !is_numeric($value)) || $quantity < 0 || $quantity > $left) {
                    throw ValidationException::withMessage('lines', $line['product_name'] . ' : ' . t('reservations.error_return', ['returnable' => format_qty($left), 'unit' => $line['unit']]));
                }
                if ($quantity > 0) {
                    $rows[(int) $line['id']] = $quantity;
                    $names[] = $line['sku'] . ' × ' . format_qty($quantity) . ' ' . $line['unit'];
                }
            }
            if ($rows === []) {
                throw ValidationException::withMessage('lines', t('reservations.error_nothing_return'));
            }
            $reference = $this->numbering->forWarehouse('return_requests', 'DR', date('Y-m-d'), (int) $r['warehouse_id']);
            $id = $this->requests->insert([
                'reference' => $reference, 'reservation_id' => $reservationId, 'state' => $data['state'] ?? Movement::GOOD, 'reason' => $data['reason'],
                'returned_on' => $day, 'created_by' => $this->auth->user()?->id,
            ], $rows);
            $this->logger->log('create', 'return_request', $id, null,
                ['reservation' => $r['reference'], 'reason' => $data['reason'], 'state' => $data['state'] ?? Movement::GOOD, 'lines' => implode(' ; ', $names)], $reference);

            return $reference;
        }));
    }

    /** Accord : la marchandise entre en stock et l'avoir est créé, aujourd'hui. @return array le retour accordé */
    public function approve(int $id): array
    {
        $this->authorize();

        return $this->sales->withCreditLock(fn (): array => $this->db->transaction(function () use ($id): array {
            $q = $this->pending($id);
            $note = $this->sales->returnGoods((int) $q['reservation_id'], ['reason' => $q['reason'], 'state' => $q['state'], 'returned_on' => date('Y-m-d'), 'lines' => $this->requests->lines($id)]);
            $this->requests->decide($id, 'approved', $this->auth->user()?->id, null, $note);
            $this->logger->log('update', 'return_request', $id, ['status' => 'pending'], ['status' => 'approved'], (string) $q['reference']);

            return $q;
        }));
    }

    /** @return array le retour refusé */
    public function refuse(int $id, array $input): array
    {
        $this->authorize();

        return $this->close($id, 'refused', Validator::validate($input, ['decision_note' => 'required|string|max:255'])['decision_note']);
    }

    /** L'auteur retire son retour tant qu'il n'est pas traité. @return array le retour retiré */
    public function cancel(int $id): array
    {
        return $this->close($id, 'cancelled', null);
    }

    private function close(int $id, string $status, ?string $note): array
    {
        return $this->db->transaction(function () use ($id, $status, $note): array {
            $q = $this->pending($id);
            if ($status === 'cancelled' && (int) $q['created_by'] !== $this->auth->user()?->id) {
                throw HttpException::forbidden();
            }
            $this->requests->decide($id, $status, $this->auth->user()?->id, $note, null);
            $this->logger->log('update', 'return_request', $id, ['status' => 'pending'], ['status' => $status] + ($note !== null ? ['decision_note' => $note] : []), (string) $q['reference']);

            return $q;
        });
    }

    private function pending(int $id): array
    {
        $q = $this->requests->lock($id) ?? throw HttpException::notFound();
        if ($q['status'] !== ReturnRequestRepository::PENDING) {
            throw ValidationException::withMessage('lines', t('returns.error_decided'));
        }

        return $q;
    }

    private function authorize(): void
    {
        if (!($this->auth->user()?->can('returns.approve') ?? false)) {
            throw HttpException::forbidden();
        }
    }

    private function locked(callable $work): mixed
    {
        if (!$this->stock->lock(self::LOCK)) {
            throw new HttpException(503, 'errors.busy');
        }
        try {
            return $work();
        } finally {
            $this->stock->unlock(self::LOCK);
        }
    }
}
