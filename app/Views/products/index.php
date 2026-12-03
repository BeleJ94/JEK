<?php
/**
 * Articles et niveaux de stock : indicateurs cliquables, filtres, liste triable et exportable.
 * @var array $counts  @var list<array> $categories  @var list<array> $warehouses  @var array $filters filtres préremplis par l'URL
 * @var bool $canCosts  @var bool $canManage  @var bool $canMove
 */
$sel = static fn (mixed $current, mixed $value): string => $current !== null && (string) $current === (string) $value ? ' selected' : '';
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="package"></i></span>
        <div><h1><?= e(t('nav.products')) ?></h1><div class="page-title__meta"><span><?= e(t('products.intro')) ?></span></div></div>
    </div>
    <div class="page-header__actions">
        <?= $view->partial('partials/export_buttons', ['table' => 'products', 'exportTitle' => t('products.export_title')]) ?>
        <?php if ($canMove): ?><a class="btn" href="<?= e(url('/movements/create')) ?>"><i data-lucide="arrow-left-right"></i><?= e(t('movements.new')) ?></a><?php endif; ?>
        <?php if ($canManage): ?><a class="btn btn--primary" href="<?= e(url('/products/create')) ?>"><i data-lucide="plus"></i><?= e(t('products.new')) ?></a><?php endif; ?>
    </div>
</div>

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
        <div class="kpi__value"><?= e(format_money($counts['value'])) ?></div>
        <div class="kpi__hint"><?= e(t('dashboard.stock_value_hint')) ?></div>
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
        <table class="display" data-table="products" data-source="<?= e(url('/products/data')) ?>" data-row-link="<?= e(url('/products/{id}')) ?>"></table>
    </div>
</section>
