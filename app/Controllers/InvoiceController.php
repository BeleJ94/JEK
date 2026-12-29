<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\DataTableRequest;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Currency;
use App\Domain\Reservation;
use App\Repositories\CustomerRepository;
use App\Repositories\InvoiceRepository;
use App\Repositories\ReservationRepository;

/**
 * Factures clients : liste et fiche. Une facture se crée depuis sa réservation (ReservationController::invoice) et
 * s'encaisse par les paiements de celle-ci ; la fiche fournit aussi le contenu du PDF imprimable.
 */
final class InvoiceController extends Controller
{
    public function __construct(
        ControllerContext $ctx,
        private readonly InvoiceRepository $invoices,
        private readonly ReservationRepository $reservations,
        private readonly CustomerRepository $customers,
        private readonly \App\Services\ReservationService $service,
        private readonly \App\Repositories\TreasuryRepository $treasury,
        private readonly \App\Security\SiteScope $scope,
        private readonly \App\Services\PrintSettings $prints,
    ) {
        parent::__construct($ctx);
    }

    public function index(Request $request): Response
    {
        return $this->render('invoices/index', [
            'title' => t('nav.invoices'),
            'filters' => $this->filters($request),
            'customers' => $this->customers->options(),
        ]);
    }

    public function data(Request $request): Response
    {
        $dt = DataTableRequest::fromQuery($request->query, InvoiceRepository::SORTABLE, ['i.id', 'DESC']);
        $filters = $this->filters($request);
        $t = $this->invoices->totals($filters);

        return $this->json($this->invoices->datatable($dt, $filters) + ['totals' => [
            'count' => format_number($t['count']), 'amount' => format_money($t['amount']), 'paid_amount' => format_money($t['paid_amount']),
            'balance' => format_money($t['balance']), 'unpaid' => format_number($t['unpaid']),
        ]]);
    }

    public function show(Request $request, array $params): Response
    {
        $invoice = $this->invoices->find($this->id($params)) ?? throw HttpException::notFound();
        // Site de la facture (origine) ou site du compte qui l'a reçue pour encaissement.
        $isOrigin = $this->scope->allowsSite((int) $invoice['origin_site_id']);
        $isCollector = $invoice['collect_account_id'] !== null && $this->scope->allowsSite((int) $invoice['collect_site_id']) && $this->scope->allowsAccount((int) $invoice['collect_account_id']);
        $reservation = ($isOrigin ? $this->reservations->find((int) $invoice['reservation_id']) : $this->reservations->findForCollection((int) $invoice['reservation_id']))
            ?? throw HttpException::notFound();
        $lines = $this->reservations->lines((int) $reservation['id']);
        $payments = $this->reservations->payments((int) $reservation['id']);
        $totals = self::totals($lines, (float) $reservation['total'], (float) $reservation['paid_amount']);
        $state = $reservation['status'] === Reservation::CANCELLED ? 'cancelled' : self::state($invoice, $totals);

        $targets = $isOrigin && $this->user()->can('invoices.manage') ? $this->treasury->transferTargets() : [];
        if ($this->scope->accountIds() !== null && count($targets) < 2 && $invoice['collect_account_id'] === null) {
            $targets = []; // Financier d'une seule caisse : rien à choisir, il encaisse chez lui.
        }

        // Reste à payer dans les autres monnaies, au taux du jour où la facture est affichée ou imprimée.
        $rates = $this->treasury->rates();
        $equivalents = $state === 'cancelled' ? [] : self::equivalents($rates, $totals['balance']);

        return $this->render('invoices/show', [
            'title' => $invoice['reference'],
            'invoice' => $invoice,
            'r' => $reservation,
            'lines' => $lines,
            'payments' => $payments,
            'deliveries' => $this->reservations->deliveries((int) $reservation['id']),
            'credits' => $this->reservations->creditNotes((int) $reservation['id']),
            'totals' => $totals,
            'state' => $state,
            'pdf' => $this->pdf($invoice, $reservation, $lines, $payments, $totals, $state) + ['equivalents' => $equivalents === [] ? null : ['title' => t('fx.equivalents', ['day' => format_date(date('Y-m-d'))]), 'rows' => $equivalents], 'print' => $this->prints->forSale((int) $reservation['warehouse_id'])],
            'prints' => $this->prints,
            'canManage' => $isOrigin && $this->user()->can('invoices.manage'),
            'canPay' => ($isOrigin || $isCollector) && $this->user()->can('payments.manage'),
            'canDeliver' => $isOrigin && $this->user()->can('deliveries.manage'),
            'canCredit' => $isOrigin && $this->user()->can('credit.approve'),
            'payUrl' => $isCollector ? '/invoices/' . $invoice['id'] . '/collect-pay' : null,
            'isOrigin' => $isOrigin,
            'isCollector' => $isCollector,
            'collectTargets' => $targets,
            // Facture confiée : monnaie du compte qui l'a reçue ; sinon, celles des comptes du site.
            'currencies' => $isCollector ? [(string) ($this->treasury->account((int) $invoice['collect_account_id'])['currency'] ?? 'USD')] : $this->treasury->paymentCurrencies((int) $invoice['origin_site_id']),
            'currencyStates' => $this->treasury->currencyStates((int) $invoice['origin_site_id'], $isCollector ? (string) ($this->treasury->account((int) $invoice['collect_account_id'])['currency'] ?? 'USD') : null),
            'rates' => $rates,
            'equivalents' => $equivalents,
        ]);
    }

    /** Confie la facture à un compte d'un autre site pour encaissement, ou reprend ce transfert (account_id vide). */
    public function collect(Request $request, array $params): Response
    {
        $id = $this->id($params);
        $this->service->transferCollection($id, $request->body);

        return $this->saved($request, '/invoices/' . $id, t(empty($request->body['account_id']) ? 'invoices.collect_cancelled' : 'invoices.collect_saved'));
    }

    /** Encaissement d'une facture reçue d'un autre site : l'argent entre dans le compte qui l'a reçue. */
    public function collectPay(Request $request, array $params): Response
    {
        $id = $this->id($params);
        $payment = $this->service->payCollected($id, $request->body);

        return $this->saved($request, '/invoices/' . $id, t('reservations.paid_saved'), false, 'receipt-' . $payment);
    }

    /** Modifie les montants de la facture : prix unitaire et remise de chaque ligne. */
    public function update(Request $request, array $params): Response
    {
        $invoice = $this->invoices->find($this->id($params)) ?? throw HttpException::notFound();
        $this->service->reprice((int) $invoice['reservation_id'], $request->body);

        return $this->saved($request, '/invoices/' . $invoice['id'], t('invoices.updated'));
    }

    /**
     * Totaux d'un document : avant remise, remise, hors taxe, TVA, TTC, payé, reste à payer. La TVA vient des lignes
     * (taux de chaque article) ; tax_label nomme le taux quand toutes les lignes taxées ont le même.
     *
     * @return array{gross: float, discount: float, net: float, tax: float, total: float, paid: float, balance: float, tax_label: string}
     */
    public static function totals(array $lines, float $total, float $paid): array
    {
        $gross = 0.0;
        $net = 0.0;
        $rates = [];
        foreach ($lines as $line) {
            $gross += round((float) ($line['billed'] ?? $line['quantity']) * (float) $line['unit_price'], 2);
            $net += (float) $line['line_total'];
            if ((float) $line['tax_rate'] > 0) {
                $rates[(string) (float) $line['tax_rate']] = (float) $line['tax_rate'];
            }
        }
        $label = count($rates) === 1 ? t('invoices.total_tax', ['rate' => format_qty(reset($rates))]) : t('invoices.total_tax_mixed');

        return ['gross' => round($gross, 2), 'discount' => round($gross - $net, 2), 'net' => round($net, 2), 'tax' => round($total - $net, 2), 'total' => round($total, 2),
            'paid' => round($paid, 2), 'balance' => round($total - $paid, 2), 'tax_label' => $label];
    }

    /** @return list<array{0: string, 1: string}> [taux, somme à payer] par monnaie qui a un taux aujourd'hui */
    private static function equivalents(\App\Domain\RateTable $rates, float $balance): array
    {
        $rows = [];
        foreach ($balance > 0 ? array_keys(Currency::FOREIGN) : [] as $code) {
            if (($rate = $rates->rate($code, date('Y-m-d'))) !== null) {
                $rows[] = [Currency::sentence($code, $rate), format_currency(Currency::fromUsd($code, $balance, $rate, true), $code)];
            }
        }

        return $rows;
    }

    /** État d'une facture : paid (soldée), late (échéance dépassée), partial (en partie payée), due (rien de payé). */
    private static function state(array $invoice, array $totals): string
    {
        if ($totals['balance'] <= 0) {
            return 'paid';
        }
        if ($invoice['due_on'] !== null && $invoice['due_on'] < date('Y-m-d')) {
            return 'late';
        }

        return $totals['paid'] > 0 ? 'partial' : 'due';
    }

    /** Contenu du PDF de la facture, déjà traduit et formaté (JEKExport.invoiceDocDefinition). */
    private function pdf(array $invoice, array $r, array $lines, array $payments, array $totals, string $state): array
    {
        $rows = SalesDocuments::saleRows($lines);
        $summary = [[t('invoices.total_gross'), format_money($totals['gross'])]];
        if ($totals['discount'] > 0) {
            $summary[] = [t('invoices.total_discount'), '− ' . format_money($totals['discount'])];
        }
        $summary[] = [t('invoices.total_net'), format_money($totals['net'])];
        if ($totals['tax'] > 0) {
            $summary[] = [$totals['tax_label'], format_money($totals['tax'])];
        }
        $summary[] = [t('invoices.total_ttc'), format_money($totals['total'])];
        if (($native = price_total($lines, (float) $totals['total'])) !== '') {
            $summary[] = [t('invoices.native_total'), $native];
        }
        if ($totals['paid'] > 0) {
            $summary[] = [t('invoices.total_paid'), '− ' . format_money($totals['paid'])];
        }

        return [
            'doc' => 'invoice', 'site' => '', 'word' => t('invoices.word'), 'number' => $invoice['reference'],
            'stamp' => t('invoice_state.' . $state), 'state' => $state,
            'customer' => ['title' => t('invoices.billed_to'), 'lines' => array_values(array_filter([$r['customer_name'], $r['customer_contact'], $r['customer_phone'], $r['customer_address']]))],
            'meta' => array_values(array_filter([
                [t('fields.invoiced_on'), format_date($invoice['invoiced_on']), false],
                $invoice['due_on'] !== null ? [t('fields.invoice_due_on'), format_date($invoice['due_on']), false] : null,
                [t('entity.reservation'), $r['reference'], false],
                $r['customer_ref'] ? [t('fields.customer_ref'), $r['customer_ref'], false] : null,
                [t('invoices.total_ttc'), format_money($totals['total']), true],
            ])),
            'head' => ['#', t('fields.product_id'), t('fields.quantity'), t('invoices.amount_net')],
            'lines' => $rows,
            'payments' => ['title' => t('invoices.payments'), 'rows' => array_map(static fn (array $p): array => [
                format_date($p['paid_on']), SalesDocuments::paymentLabel($p), format_money($p['amount']),
            ], $payments)],
            'notes' => array_values(array_filter([$r['notes'], t('invoices.pdf_note', ['warehouse' => $r['warehouse_name']])])),
            'totals' => $summary,
            'due' => [t($totals['balance'] > 0 ? 'invoices.balance' : 'invoices.settled'), format_money(max(0.0, $totals['balance']))],
            'footer' => $invoice['reference'] . ' · ' . format_date($invoice['invoiced_on']),
            'file' => strtolower($invoice['reference']) . '.pdf',
            'title' => t('invoices.word') . ' ' . $invoice['reference'],
            'signatures' => SalesDocuments::signatures([[t('sign.issued_by'), null], [t('sign.customer'), $r['customer_name']]])['signatures'],
            'sign' => SalesDocuments::signatures([])['sign'],
            'by' => false, // facture sur ticket : rien à signer
        ];
    }

    private function filters(Request $request): array
    {
        $payment = $request->string('payment');
        $collect = $request->string('collect');
        $isDate = static fn (?string $d): bool => $d !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1;

        return [
            'payment' => in_array($payment, Reservation::PAYMENTS, true) ? $payment : null,
            'collect' => in_array($collect, ['here', 'away'], true) ? $collect : null,
            'customer_id' => $request->int('customer_id'),
            'from' => $isDate($request->string('from')) ? $request->string('from') : null,
            'to' => $isDate($request->string('to')) ? $request->string('to') : null,
            'paid_from' => $isDate($request->string('paid_from')) ? $request->string('paid_from') : null,
            'paid_to' => $isDate($request->string('paid_to')) ? $request->string('paid_to') : null,
        ];
    }
}
