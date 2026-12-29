<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Domain\Treasury;
use App\Repositories\StockRepository;
use App\Repositories\TreasuryRepository;
use App\Security\Auth;
use App\Security\SiteScope;

/**
 * Trésorerie. Règles :
 * - un compte ne passe jamais sous zéro (on ne sort pas plus que ce qu'il contient) ;
 * - un mouvement ne se modifie pas ; une erreur se corrige par un mouvement inverse ;
 * - une journée de caisse clôturée est verrouillée : plus aucun mouvement daté de ce jour ou d'avant sur ce compte ;
 * - pas de date future ;
 * - chaque compte appartient à un site : on ne sort de l'argent que d'un compte de ses sites, mais un virement peut aller
 *   vers le compte d'un autre site (le site qui reçoit voit l'entrée dans son journal).
 */
final class TreasuryService
{
    private const LOCK = 'jek_treasury_ref';

    /** Autre dossier de rangement des justificatifs (tests) ; null : storage/treasury. */
    public static ?string $storage = null;

    public function __construct(
        private readonly Database $db,
        private readonly TreasuryRepository $treasury,
        private readonly StockRepository $locks,
        private readonly ActivityLogger $logger,
        private readonly Auth $auth,
        private readonly SiteScope $scope,
        private readonly \App\Core\Numbering $numbering,
    ) {
    }

    public static function directory(): string
    {
        return self::$storage ?? dirname(__DIR__, 2) . '/storage/treasury';
    }

    /**
     * Encaissement automatique d'un paiement client (appelé par ReservationService, dans sa transaction),
     * sur le compte qui correspond au mode de paiement. Sans compte actif, rien n'est enregistré.
     */
    public function recordCustomerPayment(int $paymentId, int $reservationId, string $reservationRef, ?string $customer, string $method, float $amount, string $paidOn, ?string $paymentRef, ?int $accountId = null): void
    {
        // Facture confiée à un compte pour encaissement : l'argent entre dans ce compte.
        $account = $accountId !== null ? $this->treasury->lockAccount($accountId) : $this->treasury->defaultAccount(Treasury::kindForMethod($method), $this->treasury->reservationSite($reservationId));
        if ($account === null) {
            return;
        }
        $this->write((int) $account['id'], Treasury::IN, Treasury::CUSTOMER_PAYMENT, $amount, $paidOn, [
            'label' => $reservationRef . ($paymentRef ? ' · ' . $paymentRef : ''), 'counterpart' => $customer,
            'reservation_id' => $reservationId, 'payment_id' => $paymentId, '_field' => 'paid_on',
        ], false);
    }

    /**
     * Recette ou dépense saisie. Champs : type (in | out), account_id, category, amount, moved_on, label, counterpart,
     * supplier_id, document.
     */
    public function record(array $input): int
    {
        $type = (string) ($input['type'] ?? '');
        if (!in_array($type, [Treasury::IN, Treasury::OUT], true)) {
            throw ValidationException::withMessage('type', t('treasury.error_type'));
        }
        $data = Validator::validate($input, [
            'account_id' => 'required|int',
            'category' => 'required|string|in:' . implode(',', Treasury::CATEGORIES[$type]),
            'amount' => 'required|numeric|min:0.01|max:999999999',
            'label' => 'required|string|max:160',
            'counterpart' => 'string|max:120',
            'supplier_id' => 'int',
            'document' => 'string|max:60',
        ]);
        $this->own((int) $data['account_id']);
        $day = $this->day($input);

        return $this->write((int) $data['account_id'], $type, $data['category'], (float) $data['amount'], $day, [
            'label' => $data['label'], 'counterpart' => $data['counterpart'], 'document' => $data['document'],
            'supplier_id' => $type === Treasury::OUT && $data['supplier_id'] ? $data['supplier_id'] : null,
        ]);
    }

    /**
     * Paiement d'une commande fournisseur (appelé par PurchaseService, dans sa transaction) : dépense « Achat fournisseur »
     * sur un compte de mes sites, reliée à la commande et au fournisseur. Champs de $extra : label, counterpart, document,
     * supplier_id, purchase_order_id.
     */
    public function recordSupplierPayment(int $accountId, float $amount, string $day, array $extra): int
    {
        $this->own($accountId);

        return $this->write($accountId, Treasury::OUT, 'supplier_purchase', $amount, $day, $extra, false);
    }

    /** Virement interne (versement en banque, retrait, approvisionnement de caisse). Champs : account_id, to_account_id, amount, moved_on, label. */
    public function transfer(array $input): int
    {
        $data = Validator::validate($input, [
            'account_id' => 'required|int',
            'to_account_id' => 'required|int',
            'amount' => 'required|numeric|min:0.01|max:999999999',
            'label' => 'string|max:160',
            'document' => 'string|max:60',
        ]);
        if ((int) $data['account_id'] === (int) $data['to_account_id']) {
            throw ValidationException::withMessage('to_account_id', t('treasury.error_same_account'));
        }
        $from = $this->own((int) $data['account_id']);
        $to = $this->treasury->lockAccount((int) $data['to_account_id']) ?? throw ValidationException::withMessage('to_account_id', t('treasury.error_account'));
        if (!$this->scope->allowsAccount((int) $to['id'])) {
            // Un Financier ne vire qu'entre ses caisses ; vers une autre, c'est la Direction.
            throw ValidationException::withMessage('to_account_id', t('treasury.error_not_own'));
        }
        $day = $this->day($input);
        $label = $data['label'] ?: t('treasury_category.transfer');
        if ((int) $from['site_id'] !== (int) $to['site_id']) {
            // Virement vers un autre site : le libellé dit d'où vient l'argent et où il va.
            $label .= ' · ' . $from['site_name'] . ' → ' . ($this->siteName((int) $to['site_id']));
        }

        return $this->locked(fn (): int => $this->db->transaction(function () use ($data, $day, $label): int {
            // Verrouillage dans l'ordre des identifiants : deux virements croisés ne se bloquent pas.
            $ids = [(int) $data['account_id'], (int) $data['to_account_id']];
            sort($ids);
            foreach ($ids as $id) {
                $this->treasury->lockAccount($id) ?? throw ValidationException::withMessage('account_id', t('treasury.error_account'));
            }
            $out = $this->write((int) $data['account_id'], Treasury::TRANSFER_OUT, Treasury::TRANSFER, (float) $data['amount'], $day, ['label' => $label, 'document' => $data['document']], false);
            $in = $this->write((int) $data['to_account_id'], Treasury::TRANSFER_IN, Treasury::TRANSFER, (float) $data['amount'], $day, ['label' => $label, 'document' => $data['document'], 'linked_id' => $out], false);
            $this->treasury->link($out, $in);

            return $out;
        }));
    }

    /**
     * Clôture d'une journée de caisse : espèces comptées contre solde théorique ; l'écart devient un mouvement
     * « écart de caisse ». Champs : account_id, closed_on, notes, et soit denominations (coupure => nombre de billets,
     * le compté en est le total), soit counted (montant compté saisi directement).
     */
    public function close(array $input): int
    {
        [$denominations, $fromNotes] = Treasury::countDenominations(is_array($input['denominations'] ?? null) ? $input['denominations'] : [], currency_code());
        if ($denominations !== []) {
            $input['counted'] = (string) $fromNotes;
        }
        $data = Validator::validate($input, [
            'account_id' => 'required|int',
            'counted' => 'required|numeric|min:0|max:999999999',
            'notes' => 'string|max:255',
        ]);
        $day = Validator::validate($input, ['closed_on' => 'date'])['closed_on'] ?? date('Y-m-d');
        if ($day > date('Y-m-d')) {
            throw ValidationException::withMessage('closed_on', t('stock.error_future'));
        }

        $this->own((int) $data['account_id']);

        return $this->locked(fn (): int => $this->db->transaction(function () use ($data, $day, $denominations): int {
            $account = $this->treasury->lockAccount((int) $data['account_id']) ?? throw ValidationException::withMessage('account_id', t('treasury.error_account'));
            if ($account['kind'] !== 'cash') {
                throw ValidationException::withMessage('account_id', t('treasury.error_not_cash'));
            }
            $last = $this->treasury->lastClosing((int) $account['id']);
            if ($last !== null && $day <= $last) {
                throw ValidationException::withMessage('closed_on', t('treasury.error_closed', ['day' => format_date($last)]));
            }
            if ($day < (string) $account['opened_on']) {
                throw ValidationException::withMessage('closed_on', t('treasury.error_before_opening'));
            }
            $expected = $this->treasury->balanceAt((int) $account['id'], $day);
            $counted = round((float) $data['counted'], 2);
            $difference = Treasury::difference($expected, $counted);
            $reference = $this->numbering->next('cash_closings', 'CL', $day, (int) $account['site_id']);
            $id = $this->treasury->insertClosing([
                'reference' => $reference, 'account_id' => (int) $account['id'], 'closed_on' => $day, 'expected' => $expected,
                'counted' => $counted, 'denominations' => $denominations !== [] ? json_encode($denominations) : null,
                'difference' => $difference, 'notes' => $data['notes'], 'created_by' => $this->auth->user()?->id,
            ]);
            if ($difference !== 0.0) {
                if ((float) $account['balance'] + $difference < 0) {
                    throw ValidationException::withMessage('counted', t('treasury.error_balance', ['balance' => format_money((float) $account['balance'])]));
                }
                $this->write((int) $account['id'], Treasury::ADJUST, Treasury::CASH_DIFFERENCE, $difference, $day,
                    ['label' => t('treasury.closing_label', ['ref' => $reference]), 'closing_id' => $id], false, true);
            }
            $this->logger->log('create', 'cash_closing', $id, null,
                ['account' => $account['name'], 'closed_on' => $day, 'expected' => $expected, 'counted' => $counted, 'difference' => $difference], $reference);

            return $id;
        }));
    }

    // ------------------------------------------------------------------ Échéancier

    /** Nouvelle échéance. Champs : direction (in | out), category, label, counterpart, amount, due_on, account_id, recurrence. */
    public function plan(array $input): int
    {
        $direction = (string) ($input['direction'] ?? '');
        if (!in_array($direction, [Treasury::IN, Treasury::OUT], true)) {
            throw ValidationException::withMessage('direction', t('treasury.error_type'));
        }
        $data = Validator::validate($input, [
            'category' => 'required|string|in:' . implode(',', Treasury::CATEGORIES[$direction]),
            'label' => 'required|string|max:160',
            'counterpart' => 'string|max:120',
            'amount' => 'required|numeric|min:0.01|max:999999999',
            'due_on' => 'required|date',
            'account_id' => 'int',
            'recurrence' => 'string|in:' . implode(',', Treasury::RECURRENCES),
        ]);
        if ($data['account_id']) {
            $siteId = (int) $this->own((int) $data['account_id'])['site_id'];
        } else {
            $siteId = (int) ($input['site_id'] ?? 0) ?: $this->scope->defaultSiteId();
            if ($siteId === null || !$this->scope->allowsSite($siteId) || !$this->treasury->activeSiteExists($siteId)) {
                throw ValidationException::withMessage('site_id', t('treasury.error_site'));
            }
        }
        $row = ['site_id' => $siteId, 'direction' => $direction, 'category' => $data['category'], 'label' => $data['label'], 'counterpart' => $data['counterpart'],
            'amount' => round((float) $data['amount'], 2), 'due_on' => $data['due_on'], 'account_id' => $data['account_id'] ?: null,
            'recurrence' => $data['recurrence'] ?: 'none', 'created_by' => $this->auth->user()?->id];
        $id = $this->treasury->insertPlanned($row);
        $this->logger->log('create', 'treasury_planned', $id, null, $row, $row['label']);

        return $id;
    }

    /**
     * Règlement d'une échéance : le mouvement réel est écrit (compte, date et montant confirmés), l'échéance lui est reliée
     * et, si elle est mensuelle, l'échéance du mois suivant est créée. Champs : account_id, moved_on, amount, document.
     */
    public function settle(int $id, array $input): int
    {
        $plan = $this->treasury->findPlanned($id) ?? throw HttpException::notFound();
        if ($plan['movement_id'] !== null) {
            throw ValidationException::withMessage('amount', t('treasury.error_settled'));
        }
        $data = Validator::validate($input + ['account_id' => $plan['account_id'], 'amount' => $plan['amount']], [
            'account_id' => 'required|int',
            'amount' => 'required|numeric|min:0.01|max:999999999',
            'document' => 'string|max:60',
        ]);
        $this->own((int) $data['account_id']);
        $day = $this->day($input);

        return $this->locked(fn (): int => $this->db->transaction(function () use ($plan, $data, $day, $id): int {
            $movement = $this->write((int) $data['account_id'], (string) $plan['direction'], (string) $plan['category'], (float) $data['amount'], $day, [
                'label' => $plan['label'], 'counterpart' => $plan['counterpart'], 'document' => $data['document'],
            ], false);
            $this->treasury->settlePlanned($id, $movement, $day);
            if ($plan['recurrence'] === 'monthly') {
                $this->treasury->insertPlanned(['site_id' => $plan['site_id'], 'direction' => $plan['direction'], 'category' => $plan['category'], 'label' => $plan['label'],
                    'counterpart' => $plan['counterpart'], 'amount' => $plan['amount'], 'due_on' => Treasury::nextMonth((string) $plan['due_on']),
                    'account_id' => $plan['account_id'], 'recurrence' => 'monthly', 'created_by' => $this->auth->user()?->id]);
            }

            return $movement;
        }));
    }

    /** Suppression d'une échéance non réglée (une échéance réglée reste, reliée à son mouvement). */
    public function unplan(int $id): void
    {
        $plan = $this->treasury->findPlanned($id) ?? throw HttpException::notFound();
        if ($plan['movement_id'] !== null) {
            throw ValidationException::withMessage('id', t('treasury.error_settled'));
        }
        $this->treasury->deletePlanned($id);
        $this->logger->log('delete', 'treasury_planned', $id, ['label' => $plan['label'], 'amount' => $plan['amount'], 'due_on' => $plan['due_on']], null, (string) $plan['label']);
    }

    /** Justificatif d'un mouvement (reçu, facture fournisseur…) : PDF, JPG ou PNG ; remplace le précédent. */
    public function attachProof(int $id, ?array $file): void
    {
        $movement = $this->treasury->find($id) ?? throw HttpException::notFound();
        $stored = SignedFileStore::put($file, self::directory(), (string) $movement['reference']);
        $this->treasury->setProof($id, $stored['file'], $stored['name'], $stored['mime'], $this->auth->user()?->id);
        SignedFileStore::remove(self::directory(), $movement['proof_file']);
        $this->logger->log('update', 'treasury_movement', $id, ['proof' => $movement['proof_name']], ['proof' => $stored['name']], (string) $movement['reference']);
    }

    /** @return array{content: string, mime: string, name: string}|null */
    public function proof(int $id): ?array
    {
        $movement = $this->treasury->find($id) ?? throw HttpException::notFound();

        return SignedFileStore::get(self::directory(), $movement['proof_file'], $movement['proof_mime'], $movement['reference'] . '-justificatif');
    }

    /** Compte de trésorerie (Direction). Le solde d'ouverture ne se fixe qu'à la création ; un compte non vide ne se désactive pas. */
    public function saveAccount(?int $id, array $input): int
    {
        $data = Validator::validate($input, [
            'code' => 'required|string|max:10',
            'name' => 'required|string|max:80',
            'kind' => 'string|in:' . implode(',', Treasury::KINDS),
            'number' => 'string|max:60',
            'opening_balance' => 'numeric|min:0|max:999999999',
            'is_active' => 'bool',
        ]);
        $data['code'] = mb_strtoupper($data['code']);
        if ($this->treasury->codeExists($data['code'], $id)) {
            throw Validator::fail('code', 'unique');
        }
        $data['is_active'] = $data['is_active'] ? 1 : 0;

        return $this->db->transaction(function () use ($id, $data, $input): int {
            if ($id === null) {
                if (!isset($data['kind'])) {
                    throw Validator::fail('kind', 'required');
                }
                $siteId = (int) ($input['site_id'] ?? 0) ?: $this->scope->defaultSiteId();
                if ($siteId === null || !$this->scope->allowsSite($siteId) || !$this->treasury->siteExists($siteId)) {
                    throw ValidationException::withMessage('site_id', t('treasury.error_site'));
                }
                // Site désactivé : seule une caisse inactive peut y être rattachée.
                if ($data['is_active'] && !$this->treasury->activeSiteExists($siteId)) {
                    throw ValidationException::withMessage('site_id', t('treasury.error_site_inactive'));
                }
                $row = ['site_id' => $siteId, 'code' => $data['code'], 'name' => $data['name'], 'kind' => $data['kind'], 'number' => $data['number'],
                    'opening_balance' => round((float) ($data['opening_balance'] ?? 0), 2),
                    'opened_on' => Validator::validate($input, ['opened_on' => 'date'])['opened_on'] ?? date('Y-m-d'), 'is_active' => $data['is_active']];
                $id = $this->treasury->createAccount($row);
                $this->logger->log('create', 'treasury_account', $id, null, $row, $row['name']);

                return $id;
            }
            $before = $this->treasury->lockAccount($id) ?? throw HttpException::notFound();
            if ($data['is_active'] === 0 && round((float) $before['balance'], 2) !== 0.0) {
                throw ValidationException::withMessage('is_active', t('treasury.error_account_not_empty'));
            }
            $row = ['code' => $data['code'], 'name' => $data['name'], 'number' => $data['number'], 'is_active' => $data['is_active']];
            $this->treasury->updateAccount($id, $row);
            $this->logger->log('update', 'treasury_account', $id, array_intersect_key($before, $row), $row, $row['name']);

            return $id;
        });
    }

    /**
     * Écrit un mouvement : compte verrouillé, contrôles (compte actif, journée non clôturée, solde suffisant), numéro, solde.
     * $guard : contrôle du solde (faux pour une entrée qui ne peut pas le faire baisser) ; $signedAmount : montant déjà signé (écart).
     */
    private function write(int $accountId, string $type, string $category, float $amount, string $day, array $extra, bool $standalone = true, bool $signedAmount = false): int
    {
        // Champ du formulaire qui porte la date (paid_on pour un paiement client), pour signaler l'erreur au bon endroit.
        $field = $extra['_field'] ?? 'moved_on';
        unset($extra['_field']);
        $work = function () use ($accountId, $type, $category, $amount, $day, $extra, $field): int {
            $account = $this->treasury->lockAccount($accountId) ?? throw ValidationException::withMessage('account_id', t('treasury.error_account'));
            if (!(int) $account['is_active']) {
                throw ValidationException::withMessage('account_id', t('treasury.error_inactive'));
            }
            if ($day < (string) $account['opened_on']) {
                throw ValidationException::withMessage($field, t('treasury.error_before_opening'));
            }
            $last = $this->treasury->lastClosing($accountId);
            if ($last !== null && $day <= $last && $category !== Treasury::CASH_DIFFERENCE) {
                throw ValidationException::withMessage($field, t('treasury.error_closed', ['day' => format_date($last)]));
            }
            $value = $type === Treasury::ADJUST ? round($amount, 2) : Treasury::signed($type, $amount);
            $balance = round((float) $account['balance'] + $value, 2);
            if ($value < 0 && $balance < 0) {
                throw ValidationException::withMessage('amount', t('treasury.error_balance', ['balance' => format_money((float) $account['balance'])]));
            }
            $reference = $this->numbering->next('treasury_movements', 'TR', $day, (int) $account['site_id']);
            $id = $this->treasury->insertMovement($extra + [
                'reference' => $reference, 'account_id' => $accountId, 'type' => $type, 'category' => $category,
                'amount' => $value, 'balance_after' => $balance, 'moved_on' => $day, 'created_by' => $this->auth->user()?->id,
            ]);
            $this->treasury->setBalance($accountId, $balance);
            $this->logger->log('create', 'treasury_movement', $id, null,
                ['account' => $account['name'], 'type' => $type, 'category' => $category, 'amount' => $value, 'moved_on' => $day, 'label' => $extra['label'] ?? null], $reference);

            return $id;
        };

        return $standalone ? $this->locked(fn (): int => $this->db->transaction($work)) : $this->locked($work);
    }

    /** Compte d'un site autorisé, dont on peut sortir de l'argent ou qu'on peut clôturer. */
    private function own(int $accountId): array
    {
        return $this->treasury->account($accountId) ?? throw ValidationException::withMessage('account_id', t('treasury.error_account'));
    }

    private function siteName(int $siteId): string
    {
        return (string) $this->db->fetchValue('SELECT name FROM sites WHERE id = :id', ['id' => $siteId]);
    }

    /** Numérotation tenue jusqu'à la fin de la transaction (verrou nommé réentrant). */
    private function locked(callable $work): mixed
    {
        if (!$this->locks->lock(self::LOCK)) {
            throw new HttpException(503, 'errors.busy');
        }
        try {
            return $work();
        } finally {
            $this->locks->unlock(self::LOCK);
        }
    }

    private function day(array $input): string
    {
        $day = Validator::validate($input, ['moved_on' => 'date'])['moved_on'] ?? date('Y-m-d');
        if ($day > date('Y-m-d')) {
            throw ValidationException::withMessage('moved_on', t('stock.error_future'));
        }

        return $day;
    }
}
