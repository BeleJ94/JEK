<?php
/**
 * Page commune des rapports (ReportController::REPORTS) : filtres, totaux qui suivent les filtres, liste exportable.
 * Le rapport « mauvais état » ajoute le journal des mouvements ayant touché le mauvais état sur la période.
 *
 * @var string $key  @var array $report  @var bool $byItem (approvisionnements : cumul par article)  @var array $filters  @var list<array> $categories  @var list<array> $warehouses  @var list<array> $suppliers
 */
$view->share('pageScripts', ['js/reports.js']);
$sel = static fn (mixed $current, mixed $value): string => $current !== null && (string) $current === (string) $value ? ' selected' : '';
$shown = array_flip($report['filters']);
$table = $report['table'];
$today = date('Y-m-d');
$tones = ['out' => 'alert', 'low' => 'warn', 'unpaid' => 'warn', 'bad_items' => 'warn'];
// Indicateurs qui ouvrent le détail des réservations (articles et clients) dans une fenêtre.
$reservationDrill = static fn (string $payment): string => drill(
    'reservations', '/reservations/data', t('reservation_state.' . $payment),
    ['status' => 'open', 'payment' => $payment, 'warehouse_id' => $filters['warehouse_id'], 'category_id' => $filters['category_id']],
    '/reservations', '/reservations/{id}'
);
$drills = $key === 'reservations'
    ? ['unpaid' => $reservationDrill('unpaid'), 'unpaid_amount' => $reservationDrill('unpaid'), 'paid' => $reservationDrill('paid'), 'paid_amount' => $reservationDrill('paid')]
    : [];
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="<?= e($report['icon']) ?>"></i></span>
        <div><h1><?= e(t('report_title.' . $key)) ?></h1><div class="page-title__meta"><span><?= e(t($byItem ? 'report_intro.supply_items' : 'report_intro.' . $key)) ?></span></div></div>
    </div>
    <div class="page-header__actions">
        <?php if (in_array($key, ['good', 'bad'], true)): ?><?= $view->partial('partials/currency_switch', ['currentUser' => $currentUser, 'currentPath' => $currentPath]) ?><?php endif; ?>
        <?= $view->partial('partials/export_buttons', ['table' => $table, 'exportTitle' => t('report_title.' . $key) . ($key === 'supply' ? ' — ' . t($byItem ? 'reports.supply_items' : 'reports.supply_detail') : '')]) ?>
    </div>
</div>

<div class="kpis kpis--compact" data-report-totals="<?= e($table) ?>">
    <?php foreach ($report['totals'] as $i => $total): ?>
        <?php $drill = $drills[$total] ?? ''; ?>
        <<?= $drill !== '' ? 'button type="button"' : 'div' ?> class="kpi<?= $drill !== '' ? ' kpi--button' : '' ?><?= $i === 0 ? ' kpi--hero' : '' ?>" data-report-tone="<?= e($tones[$total] ?? '') ?>"<?= $drill ?>>
            <div class="kpi__label"><?= e(t('report_total.' . $total)) ?></div>
            <div class="kpi__value" data-report-total="<?= e($total) ?>">—</div>
            <?php if ($drill !== ''): ?><div class="kpi__hint"><?= e(t('reports.open_detail')) ?></div><?php endif; ?>
        </<?= $drill !== '' ? 'button' : 'div' ?>>
    <?php endforeach; ?>
</div>

<section class="card">
    <?php if ($key === 'supply'): /* Deux vues du même rapport ; js/reports.js y reporte les filtres en cours. */ ?>
    <nav class="report-views" aria-label="<?= e(t('filters.view')) ?>">
        <a href="<?= e(url('/reports/supply')) ?>" data-report-view="<?= e($table) ?>"<?= $byItem ? '' : ' aria-current="page"' ?>><i data-lucide="list"></i><?= e(t('reports.supply_detail')) ?></a>
        <a href="<?= e(url('/reports/supply', ['by' => 'item'])) ?>" data-report-view="<?= e($table) ?>"<?= $byItem ? ' aria-current="page"' : '' ?>><i data-lucide="sigma"></i><?= e(t('reports.supply_items')) ?></a>
    </nav>
    <?php endif; ?>
    <form class="filters" data-filters-for="<?= e($table) ?>">
        <?php if ($report['period']): ?>
        <div class="field">
            <label for="filter-from"><?= e(t('common.from')) ?></label>
            <input id="filter-from" type="date" name="from" class="input" value="<?= e($filters['from']) ?>" max="<?= e($today) ?>" data-filter data-report-period>
        </div>
        <div class="field">
            <label for="filter-to"><?= e(t('common.to')) ?></label>
            <input id="filter-to" type="date" name="to" class="input" value="<?= e($filters['to']) ?>" max="<?= e($today) ?>" data-filter data-report-period>
        </div>
        <?php endif; ?>
        <?php if (isset($shown['supplier']) && $suppliers !== []): ?>
        <div class="field">
            <label for="filter-supplier"><?= e(t('fields.supplier_id')) ?></label>
            <select id="filter-supplier" name="supplier_id" class="input" data-filter>
                <option value=""><?= e(t('common.all')) ?></option>
                <?php foreach ($suppliers as $supplier): ?>
                    <option value="<?= e($supplier['id']) ?>"<?= $sel($filters['supplier_id'], $supplier['id']) ?>><?= e($supplier['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <?php if (isset($shown['warehouse']) && count($warehouses) > 1): ?>
        <div class="field">
            <label for="filter-warehouse"><?= e(t('fields.warehouse_id')) ?></label>
            <select id="filter-warehouse" name="warehouse_id" class="input" data-filter>
                <option value=""><?= e(t('filters.all_warehouses')) ?></option>
                <?php foreach ($warehouses as $warehouse): ?>
                    <option value="<?= e($warehouse['id']) ?>"<?= $sel($filters['warehouse_id'], $warehouse['id']) ?>><?= e($warehouse['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <?php if (isset($shown['category'])): ?>
        <div class="field">
            <label for="filter-category"><?= e(t('fields.category_id')) ?></label>
            <select id="filter-category" name="category_id" class="input" data-filter>
                <option value=""><?= e(t('common.all_f')) ?></option>
                <?php foreach ($categories as $category): ?>
                    <option value="<?= e($category['id']) ?>"<?= $sel($filters['category_id'], $category['id']) ?>><?= e($category['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <?php if (isset($shown['level'])): ?>
        <div class="field">
            <label for="filter-level"><?= e(t('filters.level')) ?></label>
            <select id="filter-level" name="level" class="input" data-filter>
                <option value=""><?= e(t('common.all')) ?></option>
                <?php foreach (\App\Controllers\ProductController::LEVELS as $level): ?>
                    <option value="<?= e($level) ?>"<?= $sel($filters['level'], $level) ?>><?= e(t('stock_level.' . $level)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <?php if (isset($shown['view'])): ?>
        <div class="field">
            <label for="filter-view"><?= e(t('filters.view')) ?></label>
            <select id="filter-view" name="view" class="input" data-filter>
                <option value=""><?= e(t('common.all')) ?></option>
                <?php foreach (\App\Controllers\ReportController::VIEWS as $option): ?>
                    <option value="<?= e($option) ?>"<?= $sel($filters['view'], $option) ?>><?= e(t('report_view.' . $option)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
    </form>
    <div class="table-wrap">
        <table class="display" data-table="<?= e($table) ?>" data-source="<?= e(url("/reports/$key/data", $byItem ? ['by' => 'item'] : [])) ?>"<?= $report['row'] !== null ? ' data-row-link="' . e(url($report['row'])) . '"' : '' ?>></table>
    </div>
</section>

<?php if ($key === 'bad'): ?>
<section class="card">
    <div class="card__title">
        <h2><i data-lucide="history"></i><?= e(t('reports.bad_movements')) ?></h2>
        <div class="page-header__actions"><?= $view->partial('partials/export_buttons', ['table' => 'movements', 'exportTitle' => t('reports.bad_movements')]) ?></div>
    </div>
    <?php /* Mêmes période, dépôt et catégorie que le rapport : js/reports.js recopie les filtres dans ce formulaire. */ ?>
    <form class="filters" data-filters-for="movements" data-report-follow="<?= e($table) ?>" hidden>
        <input type="hidden" name="state" value="bad">
        <input type="hidden" name="from" value="<?= e($filters['from']) ?>">
        <input type="hidden" name="to" value="<?= e($filters['to']) ?>">
        <input type="hidden" name="warehouse_id" value="<?= e($filters['warehouse_id']) ?>">
        <input type="hidden" name="category_id" value="<?= e($filters['category_id']) ?>">
    </form>
    <div class="table-wrap">
        <table class="display" data-table="movements" data-source="<?= e(url('/movements/data')) ?>" data-row-link="<?= e(url('/products/{product_id}')) ?>" data-row-modal></table>
    </div>
</section>
<?php endif; ?>
