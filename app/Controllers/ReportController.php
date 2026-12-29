<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\DataTableRequest;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Reservation;
use App\Repositories\ProductRepository;
use App\Repositories\ReferenceRepository;
use App\Repositories\ReportRepository;
use App\Repositories\ReservationRepository;
use App\Repositories\SupplierRepository;

/**
 * Rapports : une même page (reports/show) pour tous, décrite par REPORTS. La liste et ses totaux viennent de
 * /reports/{report}/data ; les totaux suivent les filtres (clé « totals » de la réponse, affichée par js/reports.js).
 */
final class ReportController extends Controller
{
    /**
     * icône ; table (définition JEKTables) ; filtres affichés ; totaux [clé, libellé] ; lien d'une ligne ;
     * period : filtre de période, prérempli sur le mois en cours.
     */
    public const REPORTS = [
        'good' => [
            'permission' => 'stock_reports.view', 'icon' => 'package-check', 'table' => 'report_good', 'filters' => ['warehouse', 'category', 'level'], 'period' => false,
            'totals' => ['good_items', 'good_value', 'good_sale_value', 'reserved_items', 'out', 'low'], 'row' => '/products/{id}',
        ],
        'bad' => [
            'permission' => 'stock_reports.view', 'icon' => 'package-x', 'table' => 'report_bad', 'filters' => ['warehouse', 'category'], 'period' => true,
            'totals' => ['bad_items', 'bad_value', 'bad_sale_value', 'downgrades', 'downgrade_value'], 'row' => '/products/{id}',
        ],
        'supply' => [
            'icon' => 'truck', 'table' => 'report_supply', 'filters' => ['supplier', 'warehouse', 'category'], 'period' => true,
            'totals' => ['entries', 'amount', 'suppliers', 'products'], 'row' => null,
        ],
        'movements' => [
            'permission' => 'stock_reports.view', 'icon' => 'arrow-left-right', 'table' => 'report_movements', 'filters' => ['warehouse', 'category'], 'period' => true,
            'totals' => ['moves', 'entries', 'exits', 'products', 'value_in', 'value_out'], 'row' => '/movements?product_id={id}',
        ],
        'reservations' => [
            'icon' => 'bookmark-check', 'table' => 'report_reservations', 'filters' => ['warehouse', 'category', 'view'], 'period' => false,
            'totals' => ['unpaid', 'unpaid_amount', 'paid', 'paid_amount', 'free_items'], 'row' => '/products/{id}',
        ],
    ];

    /** Approvisionnements : vue Détail par défaut (une ligne par arrivage), ou cumul par fournisseur et par article (?by=item). */
    public const SUPPLY_ITEMS = 'item';

    public const VIEWS = ['reserved', 'unpaid', 'paid', 'free'];

    public function __construct(
        ControllerContext $ctx,
        private readonly ReportRepository $reports,
        private readonly ProductRepository $products,
        private readonly ReservationRepository $reservations,
        private readonly ReferenceRepository $reference,
        private readonly SupplierRepository $suppliers,
    ) {
        parent::__construct($ctx);
    }

    public function show(Request $request, array $params): Response
    {
        $key = (string) ($params['report'] ?? '');
        $report = self::REPORTS[$key] ?? throw HttpException::notFound();
        $this->authorizeReport($report);
        // Sans accès au stock (Financier), une ligne n'ouvre pas la fiche article.
        if (!$this->user()->can('stock.view')) {
            $report['row'] = null;
        }
        $byItem = $key === 'supply' && $request->string('by') === self::SUPPLY_ITEMS;
        if ($byItem) {
            $report['table'] = 'report_supply_items';
        }
        $filters = $this->filters($request);
        if ($report['period'] && $filters['from'] === null && $filters['to'] === null) {
            $filters['from'] = date('Y-m-01');
            $filters['to'] = date('Y-m-d');
        }

        return $this->render('reports/show', [
            'title' => t('report_title.' . $key),
            'key' => $key,
            'report' => $report,
            'byItem' => $byItem,
            'filters' => $filters,
            'categories' => $this->reference->categories(),
            'warehouses' => $this->reference->scopedWarehouses(),
            'suppliers' => $this->suppliers->options(),
        ]);
    }

    /** Rapport réservé à une permission plus étroite que reports.view (rapports de stock : pas le Financier). */
    private function authorizeReport(array $report): void
    {
        if (isset($report['permission']) && !$this->user()->can($report['permission'])) {
            throw HttpException::forbidden();
        }
    }

    public function data(Request $request, array $params): Response
    {
        $key = (string) ($params['report'] ?? '');
        if (!isset(self::REPORTS[$key])) {
            throw HttpException::notFound();
        }
        $this->authorizeReport(self::REPORTS[$key]);
        $f = $this->filters($request);
        $money = static fn (float $v): string => format_money($v);
        $stockValue = static fn (float $v): string => format_stock_value($v);
        $count = static fn (int $v): string => format_number($v);

        switch ($key) {
            case 'good':
            case 'bad':
                $dt = DataTableRequest::fromQuery($request->query, ProductRepository::SORTABLE, ['p.name', 'ASC']);
                $result = $this->products->datatable($dt, $f + ['condition' => $key === 'bad' ? 'bad' : null]);
                $stock = $this->reports->stockTotals($f);
                if ($key === 'good') {
                    $totals = ['good_items' => $count($stock['good_items']), 'good_value' => $stockValue($stock['good_value']), 'good_sale_value' => $stockValue($stock['good_sale_value']), 'reserved_items' => $count($stock['reserved_items']),
                        'out' => $count($stock['out']), 'low' => $count($stock['low'])];
                } else {
                    $down = $this->reports->downgradeTotals($f);
                    $totals = ['bad_items' => $count($stock['bad_items']), 'bad_value' => $stockValue($stock['bad_value']), 'bad_sale_value' => $stockValue($stock['bad_sale_value']),
                        'downgrades' => $count($down['count']), 'downgrade_value' => $stockValue($down['value'])];
                }
                break;
            case 'supply':
                if ($request->string('by') === self::SUPPLY_ITEMS) {
                    $result = $this->reports->supply(DataTableRequest::fromQuery($request->query, ReportRepository::SUPPLY_SORTABLE, ['r.amount', 'DESC']), $f);
                    // Chaque cumul porte les critères qui ouvrent ses arrivages dans la fenêtre de détail.
                    foreach ($result['data'] as &$row) {
                        $row['criteria'] = array_filter(['product_id' => $row['product_id'], 'supplier_id' => $row['supplier_id'], 'no_supplier' => $row['supplier_id'] === null ? 1 : null,
                            'warehouse_id' => $f['warehouse_id'], 'from' => $f['from'], 'to' => $f['to']], static fn ($v): bool => $v !== null);
                    }
                    unset($row);
                } else {
                    $result = $this->reports->supplyLines(DataTableRequest::fromQuery($request->query, ReportRepository::SUPPLY_LINES_SORTABLE, ['r.moved_on', 'DESC']), $f);
                    if (!$this->user()->can('stock.view')) {
                        // Le Financier n'ouvre pas les bons de stock : la référence reste affichée, sans lien.
                        foreach ($result['data'] as &$row) {
                            $row['voucher_id'] = null;
                        }
                        unset($row);
                    }
                }
                $t = $this->reports->supplyTotals($f);
                $totals = ['entries' => $count($t['entries']), 'amount' => $money($t['amount']), 'suppliers' => $count($t['suppliers']), 'products' => $count($t['products'])];
                break;
            case 'movements':
                $result = $this->reports->movements(DataTableRequest::fromQuery($request->query, ReportRepository::MOVEMENTS_SORTABLE, ['r.name', 'ASC']), $f);
                $t = $this->reports->movementTotals($f);
                $totals = ['moves' => $count($t['moves']), 'entries' => $count($t['entries']), 'exits' => $count($t['exits']), 'products' => $count($t['products']),
                    'value_in' => $money($t['value_in']), 'value_out' => $money($t['value_out'])];
                break;
            default:
                $result = $this->reports->reservations(DataTableRequest::fromQuery($request->query, ReportRepository::RESERVATIONS_SORTABLE, ['r.name', 'ASC']), $f);
                $open = $this->reservations->totals(['status' => Reservation::OPEN, 'warehouse_id' => $f['warehouse_id'], 'category_id' => $f['category_id']]);
                $stock = $this->reports->stockTotals($f);
                $totals = ['unpaid' => $count($open['unpaid']), 'unpaid_amount' => $money($open['unpaid_amount']), 'paid' => $count($open['paid']),
                    'paid_amount' => $money($open['paid_amount']), 'free_items' => $count($stock['free_items'])];
        }

        return $this->json($result + ['totals' => $totals]);
    }

    private function filters(Request $request): array
    {
        $day = static function (?string $d): ?string {
            $date = $d !== null ? \DateTimeImmutable::createFromFormat('!Y-m-d', $d) : false;

            return $date !== false && $date->format('Y-m-d') === $d ? $d : null;
        };
        $level = $request->string('level');
        $view = $request->string('view');

        return [
            'warehouse_id' => $request->int('warehouse_id'),
            'category_id' => $request->int('category_id'),
            'supplier_id' => $request->int('supplier_id'),
            'product_id' => $request->int('product_id'),
            'no_supplier' => $request->string('no_supplier') === '1',
            'level' => in_array($level, ProductController::LEVELS, true) ? $level : null,
            'view' => in_array($view, self::VIEWS, true) ? $view : null,
            'from' => $day($request->string('from')),
            'to' => $day($request->string('to')),
        ];
    }
}
