<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\DataTableRequest;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Repositories\ProductRepository;
use App\Repositories\ReferenceRepository;
use App\Repositories\StockRepository;
use App\Services\ProductService;

/** Articles : catalogue, niveaux de stock, fiche d'un article. */
final class ProductController extends Controller
{
    public const LEVELS = ['out', 'low', 'ok'];
    public const STATES = ['active', 'inactive'];

    public function __construct(
        ControllerContext $ctx,
        private readonly ProductRepository $products,
        private readonly ReferenceRepository $reference,
        private readonly StockRepository $stock,
        private readonly ProductService $service,
        private readonly \App\Domain\StockSettings $settings,
        private readonly \App\Repositories\ReservationRepository $reservations,
    ) {
        parent::__construct($ctx);
    }

    public function index(Request $request): Response
    {
        return $this->render('products/index', [
            'title' => t('nav.products'),
            'counts' => $this->products->counts(),
            'categories' => $this->reference->categories(),
            'warehouses' => $this->reference->warehouses(),
            'filters' => $this->filters($request),
            'canCosts' => $this->user()->can('costs.view'),
            'canManage' => $this->user()->can('products.manage'),
            'canMove' => $this->user()->can('stock.move'),
        ]);
    }

    public function data(Request $request): Response
    {
        $dt = DataTableRequest::fromQuery($request->query, ProductRepository::SORTABLE, ['p.name', 'ASC']);
        $result = $this->products->datatable($dt, $this->filters($request));
        if (!$this->user()->can('costs.view')) {
            // Coûts et valeur du stock : réservés à ceux qui en ont le droit, y compris dans les exports.
            foreach ($result['data'] as &$row) {
                unset($row['cost'], $row['value'], $row['bad_value']);
            }
        }

        return $this->json($result);
    }

    public function show(Request $request, array $params): Response
    {
        $product = $this->products->find($this->id($params)) ?? throw HttpException::notFound();
        $user = $this->user();

        return $this->render('products/show', [
            'title' => $product['name'],
            'product' => $product,
            'levels' => $this->products->levels((int) $product['id']),
            'movements' => $this->stock->forProduct((int) $product['id'], 12),
            'reservations' => $this->reservations->openForProduct((int) $product['id']),
            'deletable' => !$this->products->hasMovements((int) $product['id']),
            'canCosts' => $user->can('costs.view'),
            'canManage' => $user->can('products.manage'),
            'canMove' => $user->can('stock.move'),
            'canAdjust' => $user->can('stock.adjust'),
            'canReserve' => $user->can('reservations.manage'),
        ]);
    }

    public function create(Request $request): Response
    {
        return $this->form(['unit' => t('products.unit_default'), 'is_active' => 1, 'alert_threshold' => 0, 'tax_enabled' => 0, 'tax_rate' => $this->settings->taxRate], null);
    }

    public function store(Request $request): Response
    {
        $id = $this->service->create($request->body);

        return $this->redirect('/products/' . $id, t('flash.created'));
    }

    public function edit(Request $request, array $params): Response
    {
        $product = $this->products->find($this->id($params)) ?? throw HttpException::notFound();

        return $this->form($product, (int) $product['id']);
    }

    public function update(Request $request, array $params): Response
    {
        $this->service->update($this->id($params), $request->body);

        return $this->redirect('/products/' . $this->id($params), t('flash.updated'));
    }

    /** Active ou désactive l'article depuis sa fiche (mise à jour sur place). */
    public function status(Request $request, array $params): Response
    {
        $active = (string) $request->string('is_active') === '1';
        $this->service->setActive($this->id($params), $active);

        return $this->saved($request, '/products/' . $this->id($params), t($active ? 'products.activated' : 'products.deactivated'));
    }

    public function destroy(Request $request, array $params): Response
    {
        $this->service->delete($this->id($params));

        return $this->redirect('/products', t('products.deleted'));
    }

    private function form(array $product, ?int $id): Response
    {
        if ($id !== null) {
            $this->ctx->view->share('crumbs', [[$product['name'], url('/products/' . $id)]]);
        }

        return $this->render('products/form', [
            'title' => $id === null ? t('products.new') : t('products.edit'),
            'item' => $product,
            'id' => $id,
            'categories' => $this->reference->categories(true),
            'warehouses' => $this->reference->warehouses(true),
            'canCosts' => $this->user()->can('costs.view'),
        ]);
    }

    /** Filtres validés, communs à la page (préremplissage par l'URL) et à la liste. */
    private function filters(Request $request): array
    {
        $level = $request->string('level');
        $state = $request->string('state');

        return [
            'category_id' => $request->int('category_id'),
            'warehouse_id' => $request->int('warehouse_id'),
            'level' => in_array($level, self::LEVELS, true) ? $level : null,
            'state' => in_array($state, self::STATES, true) ? $state : null,
        ];
    }
}
