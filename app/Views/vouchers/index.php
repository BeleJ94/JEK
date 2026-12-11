<?php
/**
 * Bons de stock : répertoire des bons d'entrée, de sortie, de transfert, d'inventaire et de changement d'état,
 * avec ceux qui n'ont pas encore de justificatif déposé. Un clic sur une ligne ouvre sa fenêtre de détail exportable (vouchers.js).
 * @var array $filters  @var list<array> $warehouses  @var list<array> $suppliers  @var bool $canMove
 */
$view->share('pageScripts', ['js/reports.js', 'js/vouchers.js']);
$sel = static fn (mixed $current, mixed $value): string => $current !== null && (string) $current === (string) $value ? ' selected' : '';
$today = date('Y-m-d');
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="file-stack"></i></span>
        <div><h1><?= e(t('nav.vouchers')) ?></h1><div class="page-title__meta"><span><?= e(t('vouchers.intro')) ?></span></div></div>
    </div>
    <div class="page-header__actions">
        <?= $view->partial('partials/export_buttons', ['table' => 'vouchers', 'exportTitle' => t('nav.vouchers')]) ?>
        <?php if ($canMove): ?><a class="btn btn--primary" href="<?= e(url('/movements/create')) ?>"><i data-lucide="plus"></i><?= e(t('movements.new')) ?></a><?php endif; ?>
    </div>
</div>

<div class="kpis kpis--compact" data-report-totals="vouchers">
    <div class="kpi kpi--hero">
        <div class="kpi__label"><?= e(t('nav.vouchers')) ?></div>
        <div class="kpi__value" data-report-total="count">—</div>
    </div>
    <div class="kpi" data-report-tone="warn">
        <div class="kpi__label"><?= e(t('vouchers.kpi_unsigned')) ?></div>
        <div class="kpi__value" data-report-total="unsigned">—</div>
        <div class="kpi__hint"><?= e(t('vouchers.kpi_unsigned_hint')) ?></div>
    </div>
    <div class="kpi">
        <div class="kpi__label"><?= e(t('vouchers.kpi_signed')) ?></div>
        <div class="kpi__value" data-report-total="signed">—</div>
    </div>
</div>

<section class="card">
    <form class="filters" data-filters-for="vouchers">
        <div class="field">
            <label for="filter-type"><?= e(t('fields.type')) ?></label>
            <select id="filter-type" name="type" class="input" data-filter>
                <option value=""><?= e(t('common.all')) ?></option>
                <?php foreach (\App\Domain\Movement::TYPES as $type): ?>
                    <option value="<?= e($type) ?>"<?= $sel($filters['type'], $type) ?>><?= e(t('voucher_type.' . $type)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="filter-warehouse"><?= e(t('fields.warehouse_id')) ?></label>
            <select id="filter-warehouse" name="warehouse_id" class="input" data-filter>
                <option value=""><?= e(t('common.all')) ?></option>
                <?php foreach ($warehouses as $w): ?>
                    <option value="<?= e($w['id']) ?>"<?= $sel($filters['warehouse_id'], $w['id']) ?>><?= e($w['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="filter-supplier"><?= e(t('fields.supplier_id')) ?></label>
            <select id="filter-supplier" name="supplier_id" class="input" data-filter>
                <option value=""><?= e(t('common.all')) ?></option>
                <?php foreach ($suppliers as $s): ?>
                    <option value="<?= e($s['id']) ?>"<?= $sel($filters['supplier_id'], $s['id']) ?>><?= e($s['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="filter-signed"><?= e(t('vouchers.proof')) ?></label>
            <select id="filter-signed" name="signed" class="input" data-filter>
                <option value=""><?= e(t('common.all')) ?></option>
                <option value="no"<?= $sel($filters['signed'], 'no') ?>><?= e(t('voucher_state.unsigned')) ?></option>
                <option value="yes"<?= $sel($filters['signed'], 'yes') ?>><?= e(t('voucher_state.signed')) ?></option>
            </select>
        </div>
        <div class="field">
            <label for="filter-from"><?= e(t('common.from')) ?></label>
            <input id="filter-from" type="date" name="from" class="input" value="<?= e($filters['from']) ?>" max="<?= e($today) ?>" data-filter>
        </div>
        <div class="field">
            <label for="filter-to"><?= e(t('common.to')) ?></label>
            <input id="filter-to" type="date" name="to" class="input" value="<?= e($filters['to']) ?>" max="<?= e($today) ?>" data-filter>
        </div>
    </form>
    <div class="table-wrap">
        <table class="display" data-table="vouchers" data-row-modal data-lines-url="<?= e(url('/vouchers/{id}/lines')) ?>" data-source="<?= e(url('/vouchers/data')) ?>" data-row-link="<?= e(url('/vouchers/{id}')) ?>"></table>
    </div>
</section>
