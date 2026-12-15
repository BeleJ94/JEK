<?php
/**
 * Transferts entre sites : bons d'expédition TS en transit, à recevoir, reçus ou annulés. Un clic sur une ligne ouvre le bon.
 * @var array $filters  @var list<array> $warehouses  @var bool $canMove
 */
$view->share('pageScripts', ['js/reports.js']);
$sel = static fn (mixed $current, mixed $value): string => $current !== null && (string) $current === (string) $value ? ' selected' : '';
$today = date('Y-m-d');
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="truck"></i></span>
        <div><h1><?= e(t('nav.transfers')) ?></h1><div class="page-title__meta"><span><?= e(t('transfers.intro')) ?></span></div></div>
    </div>
    <div class="page-header__actions">
        <?= $view->partial('partials/export_buttons', ['table' => 'transfers', 'exportTitle' => t('nav.transfers')]) ?>
        <?php if ($canMove): ?><a class="btn btn--primary" href="<?= e(url('/movements/create', ['type' => 'transfer'])) ?>"><i data-lucide="plus"></i><?= e(t('transfers.new')) ?></a><?php endif; ?>
    </div>
</div>

<div class="kpis kpis--compact" data-report-totals="transfers">
    <div class="kpi kpi--hero">
        <div class="kpi__label"><?= e(t('transfers.kpi_transit')) ?></div>
        <div class="kpi__value" data-report-total="transit">—</div>
        <div class="kpi__hint" data-report-total="transit_value"></div>
    </div>
    <div class="kpi" data-report-tone="warn">
        <div class="kpi__label"><?= e(t('transfers.kpi_to_receive')) ?></div>
        <div class="kpi__value" data-report-total="to_receive">—</div>
        <div class="kpi__hint"><?= e(t('transfers.kpi_to_receive_hint')) ?></div>
    </div>
    <div class="kpi">
        <div class="kpi__label"><?= e(t('transfers.kpi_received')) ?></div>
        <div class="kpi__value" data-report-total="received">—</div>
    </div>
    <div class="kpi" data-report-tone="bad">
        <div class="kpi__label"><?= e(t('transfers.kpi_gaps')) ?></div>
        <div class="kpi__value" data-report-total="gaps">—</div>
        <div class="kpi__hint"><?= e(t('transfers.kpi_gaps_hint')) ?></div>
    </div>
</div>

<section class="card">
    <form class="filters" data-filters-for="transfers">
        <div class="field">
            <label for="filter-status"><?= e(t('fields.status')) ?></label>
            <select id="filter-status" name="status" class="input" data-filter>
                <option value=""><?= e(t('common.all')) ?></option>
                <?php foreach (\App\Repositories\TransferRepository::STATUSES as $status): ?>
                    <option value="<?= e($status) ?>"<?= $sel($filters['status'], $status) ?>><?= e(t('transfer_state.' . $status)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="filter-direction"><?= e(t('transfers.direction')) ?></label>
            <select id="filter-direction" name="direction" class="input" data-filter>
                <option value=""><?= e(t('common.all')) ?></option>
                <option value="in"<?= $sel($filters['direction'], 'in') ?>><?= e(t('transfers.direction_in')) ?></option>
                <option value="out"<?= $sel($filters['direction'], 'out') ?>><?= e(t('transfers.direction_out')) ?></option>
            </select>
        </div>
        <?php if (count($warehouses) > 1): ?>
        <div class="field">
            <label for="filter-warehouse"><?= e(t('fields.warehouse_id')) ?></label>
            <select id="filter-warehouse" name="warehouse_id" class="input" data-filter>
                <option value=""><?= e(t('common.all')) ?></option>
                <?php foreach ($warehouses as $w): ?>
                    <option value="<?= e($w['id']) ?>"<?= $sel($filters['warehouse_id'], $w['id']) ?>><?= e($w['site_name'] . ' · ' . $w['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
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
        <table class="display" data-table="transfers" data-source="<?= e(url('/transfers/data')) ?>" data-row-link="<?= e(url('/transfers/{id}')) ?>"></table>
    </div>
</section>
