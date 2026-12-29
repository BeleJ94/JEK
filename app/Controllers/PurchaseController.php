<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\DataTableRequest;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Repositories\ProductRepository;
use App\Repositories\PurchaseRepository;
use App\Repositories\ReferenceRepository;
use App\Repositories\SupplierRepository;
use App\Repositories\TreasuryRepository;
use App\Services\PurchaseService;

/**
 * Commandes fournisseurs : répertoire, saisie, fiche (réception, paiement, annulation ou clôture) et bon de commande PDF.
 * Lecture : purchases.view (le magasinier sans montant) ; saisie, annulation : purchases.manage ; réception : stock.move ;
 * paiement : treasury.manage.
 */
final class PurchaseController extends Controller
{
    private const AMOUNTS = ['total', 'received_value', 'paid_amount', 'due', 'ordered', 'to_receive_value'];

    public function __construct(
        ControllerContext $ctx,
        private readonly PurchaseRepository $orders,
        private readonly PurchaseService $service,
        private readonly SupplierRepository $suppliers,
        private readonly ProductRepository $products,
        private readonly ReferenceRepository $reference,
        private readonly TreasuryRepository $treasury,
    ) {
        parent::__construct($ctx);
    }

    public function index(Request $request): Response
    {
        return $this->render('purchases/index', [
            'title' => t('nav.purchases'),
            'filters' => $this->filters($request),
            'suppliers' => $this->suppliers->options(),
            'canManage' => $this->user()->can('purchases.manage'),
            'amounts' => $this->user()->can('amounts.view'),
        ]);
    }

    public function data(Request $request): Response
    {
        $dt = DataTableRequest::fromQuery($request->query, PurchaseRepository::SORTABLE, ['o.id', 'DESC']);
        $filters = $this->filters($request);
        $t = $this->orders->totals($filters);
        $result = $this->orders->datatable($dt, $filters) + ['totals' => [
            'count' => format_number($t['count']), 'to_receive' => format_number($t['to_receive']), 'late' => format_number($t['late']),
            'ordered' => format_money($t['ordered']), 'to_receive_value' => format_money($t['to_receive_value']), 'due' => format_money($t['due']),
        ]];

        return $this->json($this->withoutAmounts($result, self::AMOUNTS));
    }

    public function create(Request $request): Response
    {
        $lines = is_array(old('lines')) ? old('lines') : [];

        return $this->render('purchases/form', [
            'title' => t('purchases.new'),
            'suppliers' => $this->suppliers->options(),
            'warehouses' => $this->reference->scopedWarehouses(),
            'products' => $this->products->options(),
            'supplierId' => old('supplier_id', $request->int('supplier_id')),
            'productId' => $request->int('product_id'),
            'lines' => $lines,
            'rates' => $this->treasury->rates(),
        ]);
    }

    public function store(Request $request): Response
    {
        $id = $this->service->create($request->body);

        return $this->redirect('/purchases/' . $id, t('purchases.saved'));
    }

    public function show(Request $request, array $params): Response
    {
        $order = $this->orders->find($this->id($params)) ?? throw HttpException::notFound();
        $user = $this->user();
        $open = in_array($order['status'], ['open', 'partial'], true);
        $lines = $this->orders->lines((int) $order['id']);
        $amounts = $user->can('amounts.view');

        return $this->render('purchases/show', [
            'title' => $order['reference'],
            'o' => $order,
            'lines' => $lines,
            'receipts' => $this->orders->receipts((int) $order['id']),
            'payments' => $amounts ? $this->orders->payments((int) $order['id']) : [],
            'amounts' => $amounts,
            'canReceive' => $open && $user->can('stock.move'),
            'canClose' => $open && $user->can('purchases.manage') && !($order['status'] === 'open' && (float) $order['paid_amount'] > 0),
            'canPay' => $order['status'] !== 'cancelled' && $user->can('treasury.manage'),
            'accounts' => $user->can('treasury.manage') ? $this->treasury->accounts(true) : [],
            'rates' => $this->treasury->rates(),
            'pdf' => SalesDocuments::purchaseOrder($order, $lines, $amounts),
        ]);
    }

    public function receive(Request $request, array $params): Response
    {
        $id = $this->id($params);
        $this->service->receive($id, $request->body);

        return $this->redirect('/purchases/' . $id, t('purchases.received_flash'));
    }

    public function pay(Request $request, array $params): Response
    {
        $id = $this->id($params);
        $this->service->pay($id, $request->body);

        return $this->redirect('/purchases/' . $id, t('purchases.paid_flash'));
    }

    public function close(Request $request, array $params): Response
    {
        $id = $this->id($params);
        $this->service->close($id, $request->body);

        return $this->redirect('/purchases/' . $id, t('purchases.closed_flash'));
    }

    private function filters(Request $request): array
    {
        $status = $request->string('status');
        $isDate = static fn (?string $d): bool => $d !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1;

        return [
            'status' => in_array($status, [...PurchaseRepository::STATUSES, 'to_receive', 'late'], true) ? $status : null,
            'supplier_id' => $request->int('supplier_id'),
            'due' => $request->string('due') === 'yes' ? 'yes' : null,
            'from' => $isDate($request->string('from')) ? $request->string('from') : null,
            'to' => $isDate($request->string('to')) ? $request->string('to') : null,
        ];
    }
}
