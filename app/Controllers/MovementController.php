<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\DataTableRequest;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Movement;
use App\Repositories\ProductRepository;
use App\Repositories\ReferenceRepository;
use App\Repositories\StockRepository;
use App\Repositories\SupplierRepository;
use App\Services\StockService;
use App\Services\TransferService;

/** Mouvements de stock : journal filtrable et saisie d'un mouvement. */
final class MovementController extends Controller
{
    public function __construct(
        ControllerContext $ctx,
        private readonly StockRepository $stock,
        private readonly ProductRepository $products,
        private readonly ReferenceRepository $reference,
        private readonly SupplierRepository $suppliers,
        private readonly StockService $service,
        private readonly TransferService $transfers,
        private readonly \App\Services\RateService $rates,
        private readonly \App\Repositories\ReservationRepository $reservations,
        private readonly \App\Services\ExitRequestService $exits,
    ) {
        parent::__construct($ctx);
    }

    public function index(Request $request): Response
    {
        $user = $this->user();

        return $this->render('movements/index', [
            'title' => t('nav.movements'),
            'filters' => $this->filters($request),
            'product' => ($id = $request->int('product_id')) !== null ? $this->products->find($id) : null,
            'categories' => $this->reference->categories(),
            'warehouses' => $this->reference->scopedWarehouses(),
            'suppliers' => $this->suppliers->options(),
            'today' => $this->stock->dayCounts(date('Y-m-d')),
            'types' => $this->types(),
            'canMove' => $user->can('stock.move'),
            'canCosts' => $user->can('costs.view'),
        ]);
    }

    public function data(Request $request): Response
    {
        $dt = DataTableRequest::fromQuery($request->query, StockRepository::SORTABLE, ['m.id', 'DESC']);
        $result = $this->stock->datatable($dt, $this->filters($request));
        if (!$this->user()->can('costs.view')) {
            foreach ($result['data'] as &$row) {
                unset($row['unit_cost'], $row['cost_currency'], $row['cost_amount']);
            }
        }

        return $this->json($result);
    }

    public function create(Request $request): Response
    {
        $types = $this->types();
        $type = $request->string('type');
        $type = in_array($type, $types, true) ? $type : $types[0];
        $back = $request->int('product_id');
        // Motif « Vente » d'une sortie : les réservations à livrer. sale_id : livraison refusée, à reprendre au même endroit.
        $canSell = $this->user()->can('deliveries.manage') && in_array(Movement::OUT, $types, true);
        $sales = $canSell ? $this->reservations->pendingSales() : [];
        $saleId = (int) old('sale_id', 0);
        $sale = array_column($sales, null, 'id')[$saleId] ?? null;

        return $this->render('movements/form', [
            'title' => t('movements.new'),
            'types' => $types,
            'type' => $sale !== null ? Movement::OUT : (string) old('type', $type),
            'state' => Movement::state('', (string) old('state', $request->string('state'))),
            'productId' => old('product_id', $back),
            'lines' => $saleId === 0 && is_array(old('lines')) ? old('lines') : [],
            'warehouseId' => $sale['warehouse_id'] ?? old('warehouse_id', $request->int('warehouse_id')),
            'needsApproval' => !$this->user()->can('exits.approve'),
            'canSell' => $canSell,
            'sales' => $sales,
            'saleId' => $sale['id'] ?? null,
            'back' => $back,
            // Sans droit sur les coûts (Magasinier), ni prix ni coût dans les données de la page.
            'products' => $this->user()->can('costs.view') ? $this->products->options()
                : array_map(static fn (array $p): array => array_diff_key($p, array_flip(['cost', 'price', 'price_currency', 'price_amount'])), $this->products->options()),
            // Origine : dépôts du site choisi (ou des sites de l'utilisateur) ; destination d'un transfert : tout dépôt actif.
            'warehouses' => $this->reference->scopedWarehouses(true),
            'destinations' => $this->reference->warehouses(true),
            'suppliers' => $this->suppliers->options(),
            'canCosts' => $this->user()->can('costs.view'),
            'rates' => $this->rates->table(),
        ]);
    }

    public function store(Request $request): Response
    {
        // Saisie par lot (tableau des articles du formulaire) ou mouvement d'un seul article.
        $lines = $request->body['lines'] ?? null;
        // Transfert vers un dépôt d'un autre site : la marchandise voyage, on crée une expédition (bon TS) à réceptionner.
        if (($request->body['type'] ?? null) === Movement::TRANSFER && $this->transfers->crossesSites($request->body['warehouse_id'] ?? null, $request->body['to_warehouse_id'] ?? null)) {
            $single = isset($request->body['product_id']) ? [(int) $request->body['product_id'] => ['quantity' => $request->body['quantity'] ?? '']] : [];
            $id = $this->transfers->ship($request->body, is_array($lines) ? $lines : $single);

            return $this->saved($request, '/transfers/' . $id, t('transfers.shipped'));
        }
        // Entrée, ou sortie hors vente, sans être de la Direction : une demande, le stock ne bouge qu'après l'accord.
        $type = $request->body['type'] ?? null;
        if (in_array($type, [Movement::IN, Movement::OUT], true) && !$this->user()->can('exits.approve')) {
            $single = isset($request->body['product_id']) ? [(int) $request->body['product_id'] => ['quantity' => $request->body['quantity'] ?? '']] : [];
            $reference = $this->exits->create($request->body, is_array($lines) ? $lines : $single);

            return $this->saved($request, $request->string('then') === 'again' ? '/movements/create?type=' . $type : '/exits', t($type === Movement::IN ? 'exits.saved_in' : 'exits.saved', ['reference' => $reference]));
        }
        $ids = is_array($lines) ? $this->service->recordBatch($request->body, $lines) : [$this->service->record($request->body)];
        $movement = $this->stock->find($ids[0]) ?? [];
        $message = count($ids) > 1
            ? t('movements.saved_batch', ['voucher' => $movement['voucher_reference'] ?? '', 'count' => count($ids), 'type' => t('movement_type.' . ($movement['type'] ?? 'in')), 'warehouse' => $movement['warehouse_name'] ?? ''])
            : t('movements.saved', [
                'reference' => $movement['voucher_reference'] ?? $movement['reference'] ?? '', 'product' => $movement['product_name'] ?? '',
                'balance' => format_qty($movement['balance_after'] ?? 0) . ' ' . ($movement['unit'] ?? ''), 'warehouse' => $movement['warehouse_name'] ?? '',
            ]);
        // Saisie en série : « Enregistrer et continuer » rouvre le formulaire sur le même type et le même dépôt.
        if ($request->string('then') === 'again') {
            $this->ctx->session->flash('success', $message);

            return Response::redirect(url('/movements/create', ['type' => $movement['type'] ?? null, 'warehouse_id' => $movement['warehouse_id'] ?? null]));
        }
        $back = $request->int('back');
        $voucher = $movement['voucher_id'] ?? null;

        return $this->saved($request, $back !== null ? '/products/' . $back : ($voucher !== null ? '/vouchers/' . $voucher : '/movements'), $message);
    }

    /** Types de mouvement que l'utilisateur peut saisir. */
    private function types(): array
    {
        $user = $this->user();

        return array_values(array_filter(Movement::TYPES, static fn (string $type): bool => $user->can(Movement::permission($type))));
    }

    private function filters(Request $request): array
    {
        $type = $request->string('type');
        $reason = $request->string('reason');
        $state = $request->string('state');
        $from = $request->string('from');
        $to = $request->string('to');
        $isDate = static fn (?string $d): bool => $d !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1;

        return [
            'type' => in_array($type, Movement::TYPES, true) ? $type : null,
            'reason' => in_array($reason, Movement::reasons(), true) ? $reason : null,
            'state' => in_array($state, Movement::STATES, true) ? $state : null,
            'product_id' => $request->int('product_id'),
            'warehouse_id' => $request->int('warehouse_id'),
            'supplier_id' => $request->int('supplier_id'),
            'category_id' => $request->int('category_id'),
            'from' => $isDate($from) ? $from : null,
            'to' => $isDate($to) ? $to : null,
        ];
    }
}
