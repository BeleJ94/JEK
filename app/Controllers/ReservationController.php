<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\DataTableRequest;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Reservation;
use App\Repositories\CustomerRepository;
use App\Repositories\ProductRepository;
use App\Repositories\ReferenceRepository;
use App\Repositories\ReservationRepository;
use App\Services\ReservationService;

/** Réservations des clients : liste filtrable, saisie (plusieurs articles), fiche avec paiements, livraisons, facture et annulation. */
final class ReservationController extends Controller
{
    public function __construct(
        ControllerContext $ctx,
        private readonly ReservationRepository $reservations,
        private readonly CustomerRepository $customers,
        private readonly ProductRepository $products,
        private readonly ReferenceRepository $reference,
        private readonly ReservationService $service,
        private readonly \App\Repositories\TreasuryRepository $treasury,
        private readonly \App\Repositories\ReturnRequestRepository $returnRequests,
        private readonly \App\Services\ReturnRequestService $returns,
        private readonly \App\Services\PrintSettings $prints,
    ) {
        parent::__construct($ctx);
    }

    public function index(Request $request): Response
    {
        return $this->render('reservations/index', [
            'title' => t('nav.reservations'),
            'filters' => self::filters($request),
            'customers' => $this->customers->options(),
            'warehouses' => $this->reference->scopedWarehouses(),
            'open' => $this->reservations->totals(['status' => Reservation::OPEN]),
            'canManage' => $this->user()->can('reservations.manage'),
        ]);
    }

    /** Champs monétaires des listes de réservations, retirés pour le magasinier (paid_on : l'état de paiement). */
    public const MONEY_FIELDS = ['total', 'paid_amount', 'balance', 'paid_on', 'amount', 'unpaid_amount', 'unit_price', 'price_currency', 'price_amount', 'price_rate', 'discount', 'tax_rate', 'line_total', 'billed', 'unpaid', 'paid'];

    public function data(Request $request): Response
    {
        $dt = DataTableRequest::fromQuery($request->query, ReservationRepository::SORTABLE, ['r.id', 'DESC']);
        $filters = self::filters($request);
        $t = $this->reservations->totals($filters);

        // Totaux des réservations qui répondent aux filtres (tableau de bord : pastilles au-dessus de la liste).
        return $this->json($this->withoutAmounts($this->reservations->datatable($dt, $filters) + ['totals' => [
            'count' => format_number($t['count']), 'amount' => format_money($t['amount']),
            'unpaid' => format_number($t['unpaid']), 'unpaid_amount' => format_money($t['unpaid_amount']),
            'paid' => format_number($t['paid']), 'paid_amount' => format_money($t['paid_amount']),
        ]], self::MONEY_FIELDS));
    }

    /** Détail par article réservé : fenêtre « qui a réservé cet article » des rapports. */
    public function lines(Request $request): Response
    {
        $dt = DataTableRequest::fromQuery($request->query, ReservationRepository::LINE_SORTABLE, ['r.id', 'DESC']);

        return $this->json($this->withoutAmounts($this->reservations->lineDatatable($dt, self::filters($request)), self::MONEY_FIELDS));
    }

    public function create(Request $request): Response
    {
        return $this->render('reservations/form', [
            'title' => t('reservations.new'),
            'customers' => $this->customers->options(),
            'products' => $this->products->options(),
            'warehouses' => $this->reference->scopedWarehouses(true),
            'customerId' => old('customer_id', $request->int('customer_id')),
            'productId' => $request->int('product_id'),
            'warehouseId' => old('warehouse_id', $request->int('warehouse_id')),
            'lines' => is_array(old('lines')) ? old('lines') : [],
            'canCredit' => $this->user()->can('credit.approve'),
            'currencies' => $this->treasury->paymentCurrencies(null),
            'currencyStates' => $this->treasury->currencyStates(null),
            'rates' => $this->treasury->rates(),
        ]);
    }

    public function store(Request $request): Response
    {
        $id = $this->service->create($request->body);
        $reservation = $this->reservations->find($id) ?? [];
        $message = t('reservations.saved', ['reference' => $reservation['reference'] ?? '', 'customer' => $reservation['customer_name'] ?? '']);
        // Saisie en série : une autre réservation pour le même client.
        if ($request->string('then') === 'again') {
            $this->ctx->session->flash('success', $message);

            return Response::redirect(url('/reservations/create', ['customer_id' => $reservation['customer_id'] ?? null, 'warehouse_id' => $reservation['warehouse_id'] ?? null]));
        }

        return $this->saved($request, '/reservations/' . $id, $message);
    }

    public function show(Request $request, array $params): Response
    {
        $reservation = $this->reservations->find($this->id($params)) ?? throw HttpException::notFound();
        $lines = $this->reservations->lines((int) $reservation['id']);

        return $this->render('reservations/show', [
            'prints' => $this->prints,
            'title' => $reservation['reference'],
            'r' => $reservation,
            'lines' => $lines,
            'payments' => $this->reservations->payments((int) $reservation['id']),
            'deliveries' => $this->reservations->deliveries((int) $reservation['id']),
            'credits' => $this->reservations->creditNotes((int) $reservation['id']),
            'totals' => InvoiceController::totals($lines, (float) $reservation['total'], (float) $reservation['paid_amount']),
            'state' => Reservation::state((string) $reservation['status'], $reservation['paid_on']),
            'canManage' => $this->user()->can('reservations.manage'),
            'canDeliver' => $this->user()->can('deliveries.manage'),
            'returnRequests' => $this->returnRequests->forReservation((int) $reservation['id']),
            'canReturn' => $this->user()->can('returns.approve'),
            'userId' => $this->user()->id,
            'canPay' => $this->user()->can('payments.manage'),
            'currencies' => $this->treasury->paymentCurrencies($site = $this->treasury->reservationSite((int) $reservation['id'])),
            'currencyStates' => $this->treasury->currencyStates($site),
            'rates' => $this->treasury->rates(),
            'canCredit' => $this->user()->can('credit.approve'),
            'canInvoice' => $this->user()->can('invoices.manage'),
            // Sans ce droit (magasinier) : la fiche ne montre que les quantités, ni prix, ni totaux, ni paiements.
            'amounts' => $this->user()->can('amounts.view'),
        ]);
    }

    public function pay(Request $request, array $params): Response
    {
        $payment = $this->service->pay($this->id($params), $request->body);

        return $this->saved($request, $this->back($request, $params), t('reservations.paid_saved'), false, 'receipt-' . $payment);
    }

    public function deliver(Request $request, array $params): Response
    {
        $this->service->deliver($this->id($params), $request->body);

        return $this->saved($request, '/reservations/' . $this->id($params), t('reservations.delivered_saved'));
    }

    /** Livraison à crédit : autoriser (allow = 1) ou retirer l'autorisation. */
    public function credit(Request $request, array $params): Response
    {
        $allowed = $this->service->credit($this->id($params), $request->body);

        return $this->saved($request, $this->back($request, $params), t($allowed ? 'credit.saved_allowed' : 'credit.saved_withdrawn'));
    }

    public function cancel(Request $request, array $params): Response
    {
        $this->service->cancel($this->id($params), $request->body);

        return $this->saved($request, '/reservations/' . $this->id($params), t('reservations.cancelled_saved'));
    }

    /** Retour du client : la marchandise rentre en stock et un avoir diminue ce qu'il doit ; constaté par le dépôt, il attend d'abord un accord. */
    public function returnGoods(Request $request, array $params): Response
    {
        if (!$this->user()->can('returns.approve')) {
            $reference = $this->returns->create($this->id($params), $request->body);

            return $this->saved($request, '/reservations/' . $this->id($params), t('returns.saved', ['reference' => $reference]));
        }
        $this->service->returnGoods($this->id($params), $request->body);

        return $this->saved($request, '/reservations/' . $this->id($params), t('reservations.returned_saved'));
    }

    /** Crée la facture de la réservation et l'ouvre. */
    public function invoice(Request $request, array $params): Response
    {
        $invoiceId = $this->service->invoice($this->id($params), $request->body);

        // Fiche vivante : la page de la facture remplace celle de la réservation.
        if ($request->wantsJson()) {
            $this->ctx->session->flash('success', t('invoices.created'));

            return $this->json(['ok' => true, 'redirect' => url('/invoices/' . $invoiceId)]);
        }

        return $this->saved($request, '/invoices/' . $invoiceId, t('invoices.created'));
    }

    /** Page de retour après un encaissement : la facture si l'action en vient, sinon la réservation. */
    private function back(Request $request, array $params): string
    {
        $invoice = $request->int('invoice_id');

        return $invoice !== null ? '/invoices/' . $invoice : '/reservations/' . $this->id($params);
    }

    public static function filters(Request $request): array
    {
        $status = $request->string('status');
        $payment = $request->string('payment');
        $isDate = static fn (?string $d): bool => $d !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1;

        return [
            'status' => in_array($status, Reservation::STATUSES, true) ? $status : null,
            'payment' => in_array($payment, Reservation::PAYMENTS, true) ? $payment : null,
            'customer_id' => $request->int('customer_id'),
            'product_id' => $request->int('product_id'),
            'warehouse_id' => $request->int('warehouse_id'),
            'category_id' => $request->int('category_id'),
            'from' => $isDate($request->string('from')) ? $request->string('from') : null,
            'to' => $isDate($request->string('to')) ? $request->string('to') : null,
        ];
    }
}
