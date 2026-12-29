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
        private readonly \App\Repositories\DemandRepository $demand,
        private readonly \App\Repositories\TransferRepository $transfers,
        private readonly \App\Repositories\PurchaseRepository $purchases,
        private readonly \App\Services\RateService $rates,
    ) {
        parent::__construct($ctx);
    }

    /**
     * Classement de la demande (JSON DataTables) : ventes nettes de la période choisie comparées à la précédente,
     * classes forte / moyenne / faible (App\Domain\Demand), courbe des 12 derniers mois. « totals » alimente les
     * indicateurs du bloc ; ils sont calculés avant les filtres de classe et de tendance.
     */
    public function demand(Request $request): Response
    {
        $days = (int) $request->int('period');
        $days = in_array($days, \App\Domain\Demand::PERIODS, true) ? $days : \App\Domain\Demand::DEFAULT_PERIOD;
        $today = new \DateTimeImmutable('today');
        $from = $today->modify('-' . ($days - 1) . ' days');
        $period = [
            'from' => $from->format('Y-m-d'), 'to' => $today->format('Y-m-d'),
            'prev_from' => $from->modify("-$days days")->format('Y-m-d'), 'prev_to' => $from->modify('-1 day')->format('Y-m-d'),
        ];
        $filters = ['category_id' => $request->int('category_id'), 'warehouse_id' => $request->int('warehouse_id')];

        $rows = \App\Domain\Demand::rank($this->demand->totals($period, $filters));

        // Courbe : les 12 derniers mois, mois en cours compris.
        $months = [];
        for ($i = 11; $i >= 0; $i--) {
            $months[] = $today->modify('first day of this month')->modify("-$i months")->format('Y-m');
        }
        $monthly = $this->demand->monthly($months[0] . '-01', $period['to'], $filters);

        $counts = array_fill_keys(\App\Domain\Demand::CLASSES, 0);
        $shares = array_fill_keys(\App\Domain\Demand::CLASSES, 0.0);
        foreach ($rows as &$row) {
            $counts[$row['class']]++;
            $shares[$row['class']] += $row['share'];
            $row['months'] = array_map(static fn (string $m): float => $monthly[(int) $row['id']][$m] ?? 0.0, $months);
            // Jours de stock au rythme de la période (null : aucune vente, la couverture n'a pas de sens).
            $perDay = (float) $row['sold'] / $days;
            $row['cover_days'] = $perDay > 0 ? (int) floor((float) $row['available'] / $perDay) : null;
            foreach (['sold', 'previous', 'available'] as $key) {
                $row[$key] = (float) $row[$key];
            }
        }
        unset($row);
        $total = count($rows);

        $class = $request->string('demand_class');
        $trend = $request->string('trend');
        $search = mb_strtolower(trim((string) (($request->query['search']['value'] ?? '') ?: '')));
        $rows = array_values(array_filter($rows, static fn (array $r): bool =>
            (!in_array($class, \App\Domain\Demand::CLASSES, true) || $r['class'] === $class)
            && (!in_array($trend, \App\Domain\Demand::TRENDS, true) || $r['trend'] === $trend)
            && ($search === '' || str_contains(mb_strtolower($r['sku'] . ' ' . $r['name'] . ' ' . ($r['category_name'] ?? '')), $search))));

        $dt = DataTableRequest::fromQuery($request->query, \App\Repositories\DemandRepository::SORTABLE, ['rank', 'ASC']);
        [$key, $dir] = $dt->order[0];
        usort($rows, static function (array $a, array $b) use ($key, $dir): int {
            // Valeurs absentes (pas d'évolution, pas de couverture) toujours en fin de liste.
            if ($a[$key] === null || $b[$key] === null) {
                return ($a[$key] === null) <=> ($b[$key] === null) ?: $a['rank'] <=> $b['rank'];
            }
            $cmp = is_string($a[$key]) ? strcasecmp($a[$key], (string) $b[$key]) : $a[$key] <=> $b[$key];

            return ($dir === 'DESC' ? -$cmp : $cmp) ?: $a['rank'] <=> $b['rank'];
        });

        $response = $dt->response($total, count($rows), array_slice($rows, $dt->start, $dt->length));
        $response['months'] = $months;
        $response['days'] = $days;
        // Répartition par classe (nombre d'articles, part des ventes en %), avant les filtres de classe et de tendance.
        $response['summary'] = array_map(static fn (string $c): array => ['class' => $c, 'count' => $counts[$c], 'share' => round($shares[$c], 1)], \App\Domain\Demand::CLASSES);
        $response['totals'] = [];
        foreach (\App\Domain\Demand::CLASSES as $c) {
            $response['totals'][$c] = format_number($counts[$c]);
            $response['totals'][$c . '_share'] = t('demand.share_hint', ['share' => format_number(round($shares[$c]))]);
        }
        $response['totals']['period'] = t('demand.period_hint', ['from' => format_date($period['from']), 'to' => format_date($period['to'])]);

        return $this->json($response);
    }

    public function index(Request $request): Response
    {
        return $this->render('products/index', [
            'title' => t('nav.products'),
            'counts' => $this->products->counts(),
            'categories' => $this->reference->categories(),
            'warehouses' => $this->reference->scopedWarehouses(),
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
                unset($row['cost'], $row['value'], $row['good_value'], $row['bad_value']);
            }
            unset($row);
        }
        $result = $this->withoutAmounts($result, ['price', 'price_currency', 'price_amount', 'sale_value', 'bad_sale_value']);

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
            'transit' => $this->transfers->inTransitForProduct((int) $product['id']),
            'purchases' => $user->can('purchases.view') ? $this->purchases->openForProduct((int) $product['id']) : [],
            'deletable' => !$this->products->hasMovements((int) $product['id']),
            'canCosts' => $user->can('costs.view'),
            'canManage' => $user->can('products.manage'),
            'canMove' => $user->can('stock.move'),
            'canAdjust' => $user->can('stock.adjust'),
            'canReserve' => $user->can('reservations.manage'),
        ]);
    }

    /**
     * Résumé d'un article pour la fenêtre de détail de la liste (JSON) : fiche, stock par dépôt, derniers mouvements.
     * Coûts et valeurs retirés sans le droit costs.view.
     */
    public function summary(Request $request, array $params): Response
    {
        $product = $this->products->find($this->id($params)) ?? throw HttpException::notFound();
        $canCosts = $this->user()->can('costs.view');
        $movements = $this->stock->forProduct((int) $product['id'], 8);
        if (!$this->user()->can('amounts.view')) {
            unset($product['price'], $product['price_currency'], $product['price_amount']);
        }
        if (!$canCosts) {
            unset($product['cost']);
            foreach ($movements as &$m) {
                unset($m['unit_cost'], $m['cost_currency'], $m['cost_amount']);
            }
            unset($m);
        }

        return $this->json([
            'product' => $product,
            'levels' => $this->products->levels((int) $product['id']),
            'movements' => $movements,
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
            'warehouses' => $this->reference->scopedWarehouses(true),
            'canCosts' => $this->user()->can('costs.view'),
            'rates' => $this->rates->table(),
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
