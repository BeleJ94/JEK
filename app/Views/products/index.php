<?php
/**
 * Articles et niveaux de stock : indicateurs cliquables, filtres, liste triable et exportable (colonne principale),
 * et à droite un panneau discret « Tendance des ventes » qui suit la catégorie et le dépôt choisis. Un clic sur une ligne de
 * l'un ou l'autre ouvre sa fenêtre de détail, exportable (products.js).
 * @var array $counts  @var list<array> $categories  @var list<array> $warehouses  @var array $filters filtres préremplis par l'URL
 * @var bool $canCosts  @var bool $canManage  @var bool $canMove
 */
$sel = static fn (mixed $current, mixed $value): string => $current !== null && (string) $current === (string) $value ? ' selected' : '';
$view->share('pageScripts', ['js/products.js']);
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="package"></i></span>
        <div><h1><?= e(t('nav.products')) ?></h1><div class="page-title__meta"><span><?= e(t('products.intro')) ?></span></div></div>
    </div>
    <div class="page-header__actions">
        <?= $view->partial('partials/currency_switch', ['currentUser' => $currentUser, 'currentPath' => $currentPath]) ?>
        <?= $view->partial('partials/export_buttons', ['table' => 'products', 'exportTitle' => t('products.export_title')]) ?>
        <?php if ($canMove): ?><a class="btn" href="<?= e(url('/movements/create')) ?>"><i data-lucide="arrow-left-right"></i><?= e(t('movements.new')) ?></a><?php endif; ?>
        <?php if ($canManage): ?><a class="btn btn--primary" href="<?= e(url('/products/create')) ?>"><i data-lucide="plus"></i><?= e(t('products.new')) ?></a><?php endif; ?>
    </div>
</div>

<div class="with-aside">
<div class="with-aside__main">

<div class="kpis kpis--compact">
    <button type="button" class="kpi kpi--button kpi--hero" data-set-filter="level" data-value="">
        <div class="kpi__label"><?= e(t('dashboard.products_active')) ?></div>
        <div class="kpi__value"><?= e(format_number($counts['active'])) ?></div>
        <div class="kpi__hint"><?= e(t('dashboard.products_inactive', ['count' => $counts['inactive']])) ?></div>
    </button>
    <button type="button" class="kpi kpi--button<?= $counts['out'] > 0 ? ' kpi--alert' : '' ?>" data-set-filter="level" data-value="out">
        <div class="kpi__label"><?= e(t('dashboard.stock_out')) ?></div>
        <div class="kpi__value"><?= e(format_number($counts['out'])) ?></div>
        <div class="kpi__hint"><?= e(t('dashboard.stock_out_hint')) ?></div>
    </button>
    <button type="button" class="kpi kpi--button<?= $counts['low'] > 0 ? ' kpi--warn' : '' ?>" data-set-filter="level" data-value="low">
        <div class="kpi__label"><?= e(t('dashboard.stock_low')) ?></div>
        <div class="kpi__value"><?= e(format_number($counts['low'])) ?></div>
        <div class="kpi__hint"><?= e(t('dashboard.stock_low_hint')) ?></div>
    </button>
    <?php if ($canCosts): ?>
    <div class="kpi">
        <div class="kpi__label"><?= e(t('dashboard.stock_value')) ?></div>
        <div class="kpi__value"><?= e(format_stock_value($counts['value'])) ?></div>
        <div class="kpi__split"><span><?= e(t('stock_state.good')) ?> <strong><?= e(format_stock_value($counts['good_value'])) ?></strong></span><span><?= e(t('stock_state.bad')) ?> <strong><?= e(format_stock_value($counts['bad_value'])) ?></strong></span></div>
        <?php if ($counts['no_cost'] > 0): ?><div class="kpi__hint kpi__hint--warn"><?= e(t('dashboard.no_cost', ['n' => (string) $counts['no_cost']])) ?></div>
        <?php else: ?><div class="kpi__hint"><?= e(t('dashboard.stock_value_hint')) ?></div><?php endif; ?>
    </div>
    <?php endif; ?>
    <?php if ($currentUser->can('amounts.view')): ?>
    <div class="kpi">
        <div class="kpi__label"><?= e(t('dashboard.sale_value')) ?></div>
        <div class="kpi__value"><?= e(format_stock_value($counts['sale_value'])) ?></div>
        <?php if ($counts['no_price'] > 0): ?><div class="kpi__hint kpi__hint--warn"><?= e(t('dashboard.no_price', ['n' => (string) $counts['no_price']])) ?></div>
        <?php else: ?><div class="kpi__hint"><?= e(t('dashboard.sale_value_hint')) ?></div><?php endif; ?>
    </div>
    <?php endif; ?>
</div>

<section class="card">
    <form class="filters" data-filters-for="products">
        <div class="field">
            <label for="filter-level"><?= e(t('filters.level')) ?></label>
            <select id="filter-level" name="level" class="input" data-filter>
                <option value=""><?= e(t('common.all')) ?></option>
                <?php foreach (\App\Controllers\ProductController::LEVELS as $level): ?>
                    <option value="<?= e($level) ?>"<?= $sel($filters['level'], $level) ?>><?= e(t('stock_level.' . $level)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="filter-category"><?= e(t('fields.category_id')) ?></label>
            <select id="filter-category" name="category_id" class="input" data-filter>
                <option value=""><?= e(t('common.all_f')) ?></option>
                <?php foreach ($categories as $category): ?>
                    <option value="<?= e($category['id']) ?>"<?= $sel($filters['category_id'], $category['id']) ?>><?= e($category['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php if (count($warehouses) > 1): ?>
        <div class="field">
            <label for="filter-warehouse"><?= e(t('fields.warehouse_id')) ?></label>
            <select id="filter-warehouse" name="warehouse_id" class="input" data-filter title="<?= e(t('filters.warehouse_hint')) ?>">
                <option value=""><?= e(t('filters.all_warehouses')) ?></option>
                <?php foreach ($warehouses as $warehouse): ?>
                    <option value="<?= e($warehouse['id']) ?>"<?= $sel($filters['warehouse_id'], $warehouse['id']) ?>><?= e($warehouse['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <div class="field">
            <label for="filter-state"><?= e(t('fields.state')) ?></label>
            <select id="filter-state" name="state" class="input" data-filter>
                <option value=""><?= e(t('common.all')) ?></option>
                <?php foreach (\App\Controllers\ProductController::STATES as $state): ?>
                    <option value="<?= e($state) ?>"<?= $sel($filters['state'], $state) ?>><?= e(t('user_state.' . $state)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </form>
    <div class="table-wrap">
        <table class="display" data-table="products" data-row-modal data-summary-url="<?= e(url('/products/{id}/summary')) ?>" data-source="<?= e(url('/products/data')) ?>" data-row-link="<?= e(url('/products/{id}')) ?>"></table>
    </div>
</section>

</div>

<aside class="trend-panel" data-demand data-source="<?= e(url('/products/demand')) ?>" data-product-url="<?= e(url('/products/{id}')) ?>" aria-labelledby="trend-title">
    <header class="trend-panel__head">
        <h2 id="trend-title"><i data-lucide="trending-up"></i><?= e(t('demand.title')) ?></h2>
        <select name="period" class="input input--sm" aria-label="<?= e(t('demand.period')) ?>" data-demand-period>
            <?php foreach (\App\Domain\Demand::PERIODS as $days): ?>
                <option value="<?= e($days) ?>"<?= $days === \App\Domain\Demand::DEFAULT_PERIOD ? ' selected' : '' ?>><?= e(t('demand.days_short', ['days' => $days])) ?></option>
            <?php endforeach; ?>
        </select>
    </header>

    <div class="trend-panel__mix" data-demand-mix aria-hidden="true"></div>
    <div class="trend-tabs" role="tablist" aria-label="<?= e(t('demand.class')) ?>">
        <?php foreach (\App\Domain\Demand::CLASSES as $i => $class): ?>
        <button type="button" role="tab" class="trend-tab trend-tab--<?= e($class) ?>" data-demand-class="<?= e($class) ?>" aria-selected="<?= $i === 0 ? 'true' : 'false' ?>">
            <span class="trend-tab__dot"></span><?= e(t('demand_tab.' . $class)) ?> <strong data-demand-count="<?= e($class) ?>">—</strong>
        </button>
        <?php endforeach; ?>
    </div>

    <ol class="trend-list" data-demand-list aria-live="polite"><li class="trend-list__empty muted"><?= e(t('common.loading')) ?></li></ol>

    <footer class="trend-panel__foot">
        <button type="button" class="link-btn" data-demand-more hidden></button>
        <p class="muted" data-demand-period-hint></p>
        <p class="muted"><?= e(t('demand.rule')) ?></p>
    </footer>
</aside>
</div>
