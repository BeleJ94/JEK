<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\DataTableRequest;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Treasury;
use App\Repositories\SupplierRepository;
use App\Repositories\TreasuryRepository;
use App\Services\TreasuryService;

/**
 * Trésorerie : journal et soldes (/treasury), saisie d'une recette, d'une dépense ou d'un virement, clôtures de caisse,
 * comptes (Direction) et rapports. Lecture : treasury.view ; saisie : treasury.manage ; comptes : treasury.accounts.
 */
final class TreasuryController extends Controller
{
    public const CHART_DAYS = 30;
    public const FORECAST_DAYS = 15;

    public function __construct(
        ControllerContext $ctx,
        private readonly TreasuryRepository $treasury,
        private readonly TreasuryService $service,
        private readonly SupplierRepository $suppliers,
        private readonly \App\Security\SiteScope $scope,
        private readonly \App\Repositories\ReservationRepository $reservations,
        private readonly \App\Services\ReservationService $sales,
    ) {
        parent::__construct($ctx);
    }

    /** Aperçu : cartes indicateurs, liquidité réelle et prévue, état des comptes. */
    public function index(Request $request): Response
    {
        $forecast = $this->treasury->dailyForecast(self::FORECAST_DAYS);
        $planned30 = $this->treasury->dailyForecast(30);

        return $this->render('treasury/index', [
            'title' => t('treasury.title'),
            'accounts' => $this->treasury->accounts(true),
            'receivables' => $this->treasury->forecast(),
            'chart' => ['real' => $this->treasury->dailyBalances(self::CHART_DAYS), 'forecast' => $forecast],
            'next30' => ['in' => round(array_sum(array_column($planned30, 'in')), 2), 'out' => round(array_sum(array_column($planned30, 'out')), 2)],
            'proofs' => $this->treasury->missingProofs(Treasury::PROOF_GRACE_DAYS),
            'cash' => $this->treasury->cashStatus(),
            'planned' => $this->treasury->planned('open'),
            'rates' => $this->treasury->rates(),
            'canTransfer' => $this->canTransfer(),
            'canManage' => $this->user()->can('treasury.manage'),
            'canEditAccounts' => $this->user()->can('treasury.accounts'),
        ]);
    }

    /**
     * Mouvements : onglet « Liste » (tous les mouvements, filtres, totaux) et onglet « Synthèse » (relevé par compte,
     * entrées et sorties par nature, encaissements attendus) sur une période, mois en cours par défaut.
     */
    public function journal(Request $request): Response
    {
        $to = $this->date($request, 'to') ?? date('Y-m-d');
        $from = $this->date($request, 'from') ?? date('Y-m-01', strtotime($to));
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        $accountId = $request->int('account_id');

        return $this->render('treasury/journal', [
            'title' => t('treasury.journal'),
            'accounts' => $this->treasury->accounts(),
            'filters' => $this->filters($request),
            'canTransfer' => $this->canTransfer(),
            'canManage' => $this->user()->can('treasury.manage'),
            'tab' => $request->string('tab') === 'summary' ? 'summary' : 'list',
            'from' => $from, 'to' => $to, 'accountId' => $accountId,
            'statement' => $this->treasury->statement($from, $to),
            'categories' => $this->treasury->byCategory($from, $to, $accountId),
            'forecast' => $this->treasury->forecast(),
            'previous' => $this->previousPeriod($from, $to, $accountId),
        ]);
    }

    /** Un virement demande au moins deux comptes : inutile pour un Financier qui ne tient qu'une caisse. */
    private function canTransfer(): bool
    {
        return count($this->treasury->transferTargets()) > 1;
    }

    /** Période précédente de même durée (comparaison de la synthèse) : bornes, entrées et sorties hors virements internes. */
    private function previousPeriod(string $from, string $to, ?int $accountId): array
    {
        $days = (int) round((strtotime($to) - strtotime($from)) / 86400) + 1;
        $pTo = date('Y-m-d', strtotime("$from -1 day"));
        $pFrom = date('Y-m-d', strtotime("$pTo -" . ($days - 1) . ' days'));
        $in = 0.0;
        $out = 0.0;
        foreach ($this->treasury->byCategory($pFrom, $pTo, $accountId) as $c) {
            $in += (float) $c['in'];
            $out += (float) $c['out'];
        }

        return ['from' => $pFrom, 'to' => $pTo, 'in' => round($in, 2), 'out' => round($out, 2)];
    }

    /** Position de trésorerie : comptes × jours, détail par catégorie. */
    public function position(Request $request): Response
    {
        $days = (int) $request->int('days');
        $days = in_array($days, Treasury::POSITION_DAYS, true) ? $days : Treasury::POSITION_DAYS[0];

        return $this->render('treasury/position', ['title' => t('treasury.position'), 'days' => $days, 'position' => $this->treasury->position($days)]);
    }

    public function data(Request $request): Response
    {
        $dt = DataTableRequest::fromQuery($request->query, TreasuryRepository::SORTABLE, ['m.id', 'DESC']);
        $filters = $this->filters($request);
        $t = $this->treasury->totals($filters);

        return $this->json($this->treasury->datatable($dt, $filters) + ['totals' => [
            'count' => format_number($t['count']), 'in' => format_currency($t['in'], $t['currency']), 'out' => format_currency($t['out'], $t['currency']), 'net' => format_currency($t['net'], $t['currency']),
        ]]);
    }

    /** Détail d'un jour du graphique de liquidité (fenêtre) : mouvements réels, ou encaissements et échéances prévus. */
    public function day(Request $request): Response
    {
        $day = $this->date($request, 'day') ?? throw HttpException::notFound();
        $d = $this->treasury->dayDetail($day);

        return $this->json(['day' => $day, 'real' => $day <= date('Y-m-d'),
            'movements' => array_map(static fn (array $m): array => [
                'id' => (int) $m['id'], 'reference' => $m['reference'], 'account' => $m['account_name'], 'category' => $m['category'],
                'label' => $m['label'] ?: ($m['counterpart'] ?: ''), 'amount' => (float) $m['amount_usd'],
                'native' => $m['currency'] === \App\Domain\Currency::REFERENCE ? null : format_currency(abs((float) $m['amount']), $m['currency']),
            ], $d['movements']),
            'receipts' => array_map(static fn (array $r): array => ['reference' => $r['reference'], 'customer' => $r['customer'], 'amount' => (float) $r['amount']], $d['receipts']),
            'planned' => array_map(static fn (array $p): array => ['label' => $p['label'], 'category' => $p['category'], 'direction' => $p['direction'],
                'due_on' => $p['due_on'], 'account' => $p['account_name'], 'amount' => $p['amount_usd']], $d['planned']),
        ]);
    }

    /** Soldes entre sites : qui doit combien à qui, et le détail des opérations. Bornes facultatives from / to. */
    public function sites(Request $request): Response
    {
        $from = $this->date($request, 'from');
        $to = $this->date($request, 'to');
        $balances = $this->treasury->siteBalances($from, $to);
        // Règlement proposé : virement d'un compte du site débiteur vers un compte du site créancier.
        $own = array_map('intval', array_column($this->treasury->transferTargets(), 'id'));
        $settle = [];
        foreach ($balances['pairs'] as $p) {
            $pair = [$this->treasury->siteAccount((int) $p['debtor']), $this->treasury->siteAccount((int) $p['creditor'])];
            $settle[$p['key']] = array_diff($pair, $own) === [] ? $pair : [null, null];
        }

        return $this->render('treasury/sites', ['title' => t('treasury.sites_title'), 'balances' => $balances, 'from' => $from, 'to' => $to, 'settle' => $settle, 'partial' => $this->scope->accountIds() !== null,
            'canManage' => $this->user()->can('treasury.manage'), 'canCosts' => $this->user()->can('costs.view')]);
    }

    /** Formulaire : type = in (recette) | out (dépense) | transfer (virement interne). */
    public function create(Request $request): Response
    {
        $type = $request->string('type');
        $type = in_array($type, [Treasury::IN, Treasury::OUT, 'transfer'], true) ? $type : Treasury::OUT;
        $canTransfer = $this->canTransfer();
        if ($type === 'transfer' && !$canTransfer) {
            $type = Treasury::OUT;
        }

        return $this->render('treasury/form', [
            'title' => ['in' => t('treasury.new_in'), 'out' => t('treasury.new_out'), 'transfer' => t('treasury.new_transfer')][$type],
            'type' => $type,
            'accounts' => $this->treasury->accounts(true),
            'targets' => $this->treasury->transferTargets(),
            'rates' => $this->treasury->rates(),
            'canTransfer' => $canTransfer,
            'suppliers' => $this->suppliers->options(),
            // Recette « Vente » : les réservations et factures qui restent à payer.
            'sales' => $type === Treasury::IN && $this->user()->can('payments.manage') ? $this->reservations->unpaidSales() : null,
            'canReserve' => $this->user()->can('reservations.manage'),
            'presetCategory' => $request->string('category'),
            'accountId' => $request->int('account_id'),
            'toAccountId' => $request->int('to_account_id'),
            'presetAmount' => is_numeric($request->string('amount')) ? $request->string('amount') : null,
            'presetLabel' => $request->string('label'),
            'day' => $this->date($request, 'moved_on') ?? date('Y-m-d'),
            'back' => self::back($request->string('back')),
        ]);
    }

    public function store(Request $request): Response
    {
        $type = (string) ($request->body['type'] ?? '');
        if ($type === Treasury::IN && ($request->body['category'] ?? '') === Treasury::SALE) {
            $this->authorize('payments.manage');
            $sale = $this->sales->paySale($request->body);

            // La fiche s'ouvre sur le reçu (js/invoice.js lit la fin de l'adresse).
            return $this->saved($request, ($sale['invoice'] !== null ? '/invoices/' . $sale['invoice'] : '/reservations/' . $sale['reservation']) . '#receipt-' . $sale['payment'], t('treasury.sale_saved', ['receipt' => $sale['receipt']]));
        }
        $id = $type === 'transfer' ? $this->service->transfer($request->body) : $this->service->record($request->body);
        $movement = $this->treasury->find($id);

        return $this->saved($request, self::back($request->body['back'] ?? null) ?? '/treasury', t('treasury.saved', ['ref' => (string) ($movement['reference'] ?? '')]));
    }

    /** Détail d'un mouvement (fenêtre d'aperçu). */
    public function show(Request $request, array $params): Response
    {
        $m = $this->treasury->find($this->id($params)) ?? throw HttpException::notFound();
        unset($m['proof_file'], $m['proof_mime']);

        return $this->json($m);
    }

    public function attachProof(Request $request, array $params): Response
    {
        $this->service->attachProof($this->id($params), $request->file('proof_file'));

        return $this->saved($request, '/treasury/journal', t('treasury.proof_saved'));
    }

    public function proof(Request $request, array $params): Response
    {
        $file = $this->service->proof($this->id($params)) ?? throw HttpException::notFound();

        return new Response($file['content'], 200, [
            'Content-Type' => $file['mime'],
            'Content-Disposition' => 'inline; filename="' . $file['name'] . '"',
            'Content-Length' => (string) strlen($file['content']),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    // ------------------------------------------------------------------ Clôtures de caisse

    /**
     * Journal de caisse d'une journée : écritures, soldes, comptage par coupures et clôture ; historique des clôtures.
     * Par défaut : première caisse active, et le premier jour non clôturé (aujourd'hui au plus tard).
     */
    public function closings(Request $request): Response
    {
        $active = $this->treasury->accounts(true);
        $cash = array_values(array_filter($active, static fn (array $a): bool => $a['kind'] === 'cash'));
        $account = null;
        foreach ($cash as $a) {
            if ($account === null || (int) $a['id'] === (int) $request->int('account_id')) {
                $account = $a;
            }
        }
        $view = ['title' => t('treasury.closings'), 'accounts' => $cash, 'account' => $account, 'canManage' => $this->user()->can('treasury.manage')];
        if ($account === null) {
            return $this->render('treasury/closings', $view);
        }
        $id = (int) $account['id'];
        $last = $this->treasury->lastClosing($id);
        $today = date('Y-m-d');
        $default = $last !== null ? min($today, date('Y-m-d', strtotime($last . ' +1 day'))) : $today;
        $day = min($this->date($request, 'day') ?? $default, $today);

        return $this->render('treasury/closings', $view + [
            'day' => $day, 'lastClosing' => $last,
            'book' => $this->treasury->dayBook($id, $day),
            'closing' => $this->treasury->closingFor($id, $day),
            'status' => array_values(array_filter($this->treasury->cashStatus(), static fn (array $s): bool => $s['id'] === $id))[0] ?? null,
            'targets' => array_values(array_filter($active, static fn (array $a): bool => (int) $a['id'] !== $id)),
            'rates' => $this->treasury->rates(),
        ]);
    }

    public function closingsData(Request $request): Response
    {
        $dt = DataTableRequest::fromQuery($request->query, TreasuryRepository::CLOSING_SORTABLE, ['c.closed_on', 'DESC']);
        $gap = $request->string('gap');

        return $this->json($this->treasury->closingsDatatable($dt, [
            'account_id' => $request->int('account_id'), 'gap' => $gap === 'yes' ? 'yes' : null,
            'from' => $this->date($request, 'from'), 'to' => $this->date($request, 'to'),
        ]));
    }

    /** Brouillard de caisse d'un jour : ouverture, mouvements, solde théorique (formulaire de clôture, fiche imprimable). */
    public function dayBook(Request $request): Response
    {
        $accountId = (int) $request->int('account_id');
        $account = $this->treasury->account($accountId) ?? throw HttpException::notFound();
        $day = $this->date($request, 'day') ?? date('Y-m-d');

        return $this->json(['account' => ['id' => (int) $account['id'], 'name' => $account['name'], 'code' => $account['code'], 'currency' => $account['currency']], 'day' => $day,
            'last_closing' => $this->treasury->lastClosing($accountId), 'closed' => $this->treasury->closingExists($accountId, $day)]
            + $this->treasury->dayBook($accountId, $day));
    }

    public function close(Request $request): Response
    {
        $this->service->close($request->body);

        return $this->saved($request, '/treasury/closings?' . http_build_query(['account_id' => $request->body['account_id'] ?? null, 'day' => $request->body['closed_on'] ?? null]), t('treasury.closing_saved'));
    }

    // ------------------------------------------------------------------ Comptes

    public function accounts(Request $request): Response
    {
        return $this->render('treasury/accounts', ['title' => t('treasury.accounts'), 'rates' => $this->treasury->rates(), 'accounts' => $this->treasury->accounts(),
            'cash' => array_column($this->treasury->cashStatus(), null, 'id'),
            'canEdit' => $this->user()->can('treasury.accounts'), 'canManage' => $this->user()->can('treasury.manage')]);
    }

    /** Répertoire des comptes (DataTables) avec ses totaux en dollars : solde total, par nature, entrées et sorties du jour. */
    public function accountsData(Request $request): Response
    {
        $dt = DataTableRequest::fromQuery($request->query, TreasuryRepository::ACCOUNT_SORTABLE, ['kind', 'ASC']);
        $kind = $request->string('kind');
        $status = $request->string('status');
        [$response, $rows] = $this->treasury->accountsDatatable($dt, [
            'kind' => in_array($kind, Treasury::KINDS, true) ? $kind : null,
            'status' => in_array($status, ['active', 'inactive'], true) ? $status : null,
        ]);
        $sum = static fn (string $key, ?string $kind = null): float => array_sum(array_map(
            static fn (array $a): float => $kind === null || $a['kind'] === $kind ? (float) $a[$key] : 0.0, $rows));

        return $this->json($response + ['totals' => [
            'count' => format_number(count($rows)), 'balance' => format_money($sum('balance_usd')),
            'cash' => format_money($sum('balance_usd', 'cash')), 'mobile' => format_money($sum('balance_usd', 'mobile')), 'bank' => format_money($sum('balance_usd', 'bank')),
            'today_in' => format_money($sum('today_in_usd')), 'today_out' => format_money($sum('today_out_usd')),
        ]]);
    }

    /** Fiche d'un compte : informations, mouvements, clôtures (caisse). */
    public function account(Request $request, array $params): Response
    {
        $account = $this->treasury->account($this->id($params)) ?? throw HttpException::notFound();
        $stats = array_values(array_filter($this->treasury->accounts(), static fn (array $a): bool => (int) $a['id'] === (int) $account['id']))[0];

        $from = date('Y-m-01');
        $to = date('Y-m-d');
        $month = array_values(array_filter($this->treasury->statement($from, $to), static fn (array $s): bool => (int) $s['id'] === (int) $account['id']))[0] ?? null;

        return $this->render('treasury/account', ['title' => $account['name'], 'account' => $stats, 'month' => $month,
            'categories' => $this->treasury->byCategory($from, $to, (int) $account['id']),
            'cash' => array_values(array_filter($this->treasury->cashStatus(), static fn (array $c): bool => (int) $c['id'] === (int) $account['id']))[0] ?? null,
            'others' => $this->canTransfer(),
            'canEdit' => $this->user()->can('treasury.accounts'), 'canManage' => $this->user()->can('treasury.manage')]);
    }

    public function storeAccount(Request $request): Response
    {
        $this->service->saveAccount(null, $request->body);

        return $this->saved($request, ($request->body['_back'] ?? '') === 'settings' ? '/settings/accounts' : '/treasury/accounts', t('treasury.account_saved'));
    }

    public function updateAccount(Request $request, array $params): Response
    {
        $id = $this->service->saveAccount($this->id($params), $request->body);

        return $this->saved($request, ($request->body['_back'] ?? '') === 'settings' ? '/settings/accounts' : '/treasury/accounts/' . $id, t('treasury.account_saved'));
    }

    // ------------------------------------------------------------------ Échéancier

    /** Ancienne page de l'échéancier : les échéances sont désormais sur le tableau de bord. */
    public function planned(Request $request): Response
    {
        return $this->redirect('/treasury');
    }

    public function plan(Request $request): Response
    {
        $this->service->plan($request->body);

        return $this->saved($request, '/treasury', t('treasury.planned_saved'));
    }

    public function settle(Request $request, array $params): Response
    {
        $id = $this->service->settle($this->id($params), $request->body);
        $movement = $this->treasury->find($id);

        return $this->saved($request, '/treasury', t('treasury.planned_settled_msg', ['ref' => (string) ($movement['reference'] ?? '')]));
    }

    public function unplan(Request $request, array $params): Response
    {
        $this->service->unplan($this->id($params));

        return $this->saved($request, '/treasury', t('treasury.planned_deleted'));
    }

    // ------------------------------------------------------------------ Rapports

    /** Ancien rapport des comptes : c'est maintenant l'onglet « Synthèse » des mouvements. */
    public function reports(Request $request): Response
    {
        return $this->redirect('/treasury/journal?' . http_build_query(['tab' => 'summary',
            'from' => $this->date($request, 'from'), 'to' => $this->date($request, 'to'), 'account_id' => $request->int('account_id')]));
    }

    /** @return array{account_id: ?int, type: ?string, category: ?string, direction: ?string, proof: ?string, from: ?string, to: ?string} */
    private function filters(Request $request): array
    {
        $type = $request->string('type');
        $category = $request->string('category');
        $direction = $request->string('direction');
        $proof = $request->string('proof');

        return [
            'account_id' => $request->int('account_id'),
            'type' => in_array($type, Treasury::TYPES, true) ? $type : null,
            'category' => in_array($category, Treasury::allCategories(), true) ? $category : null,
            'direction' => in_array($direction, ['in', 'out'], true) ? $direction : null,
            'proof' => in_array($proof, ['with', 'without'], true) ? $proof : null,
            'from' => $this->date($request, 'from'),
            'to' => $this->date($request, 'to'),
        ];
    }

    /** Retour après saisie : seulement une page de la trésorerie (pas de redirection ouverte). */
    private static function back(mixed $path): ?string
    {
        return is_string($path) && preg_match('#^/treasury(/[a-z/]*)?(\?[A-Za-z0-9_=&%.-]*)?$#', $path) === 1 ? $path : null;
    }

    private function date(Request $request, string $key): ?string
    {
        $v = $request->string($key);

        return $v !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 && strtotime($v) !== false ? $v : null;
    }
}
