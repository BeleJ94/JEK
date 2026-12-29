<?php
/**
 * Livraisons : répertoire des bons de livraison, avec ceux qui attendent encore le bon signé du client.
 * @var array $filters  @var list<array> $customers  @var array{ready: int, waiting: int} $pending réservations en cours, livrables ou en attente
 */
$view->share('pageScripts', ['js/reports.js']);
$sel = static fn (mixed $current, mixed $value): string => $current !== null && (string) $current === (string) $value ? ' selected' : '';
$today = date('Y-m-d');
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="truck"></i></span>
        <div><h1><?= e(t('nav.deliveries')) ?></h1><div class="page-title__meta"><span><?= e(t('deliveries.intro')) ?></span></div></div>
    </div>
    <div class="page-header__actions">
        <?= $view->partial('partials/export_buttons', ['table' => 'deliveries', 'exportTitle' => t('nav.deliveries')]) ?>
    </div>
</div>

<div class="kpis kpis--compact" data-report-totals="deliveries">
    <div class="kpi kpi--hero">
        <div class="kpi__label"><?= e(t('deliveries.title')) ?></div>
        <div class="kpi__value" data-report-total="count">—</div>
    </div>
    <div class="kpi" data-report-tone="warn">
        <div class="kpi__label"><?= e(t('deliveries.kpi_unsigned')) ?></div>
        <div class="kpi__value" data-report-total="unsigned">—</div>
        <div class="kpi__hint"><?= e(t('deliveries.kpi_unsigned_hint')) ?></div>
    </div>
    <div class="kpi">
        <div class="kpi__label"><?= e(t('deliveries.kpi_signed')) ?></div>
        <div class="kpi__value" data-report-total="signed">—</div>
    </div>
    <div class="kpi">
        <div class="kpi__label"><?= e(t('deliveries.to_deliver')) ?></div>
        <div class="kpi__value"><?= e(format_number($pending['ready'])) ?></div>
        <div class="kpi__hint"><?= e(t('deliveries.waiting_count', ['count' => $pending['waiting']])) ?></div>
    </div>
</div>

<?php if ($pending['ready'] + $pending['waiting'] > 0): ?>
<section class="card" id="to-deliver">
    <h2><i data-lucide="package-check"></i> <?= e(t('deliveries.to_deliver')) ?></h2>
    <p class="muted"><?= e(t('deliveries.to_deliver_hint')) ?></p>
    <div class="table-wrap">
        <table class="display" data-table="to_deliver" data-source="<?= e(url('/deliveries/pending')) ?>" data-row-link="<?= e(url('/reservations/{id}')) ?>"></table>
    </div>
</section>
<?php endif; ?>

<section class="card">
    <h2><i data-lucide="file-check-2"></i> <?= e(t('deliveries.title')) ?></h2>
    <form class="filters" data-filters-for="deliveries">
        <?php if ($filters['reservation_id'] !== null): ?><input type="hidden" name="reservation_id" value="<?= e($filters['reservation_id']) ?>"><?php endif; ?>
        <div class="field">
            <label for="filter-signed"><?= e(t('deliveries.signed_note')) ?></label>
            <select id="filter-signed" name="signed" class="input" data-filter>
                <option value=""><?= e(t('common.all')) ?></option>
                <option value="no"<?= $sel($filters['signed'], 'no') ?>><?= e(t('delivery_state.unsigned')) ?></option>
                <option value="yes"<?= $sel($filters['signed'], 'yes') ?>><?= e(t('delivery_state.signed')) ?></option>
            </select>
        </div>
        <div class="field">
            <label for="filter-customer"><?= e(t('fields.customer_id')) ?></label>
            <select id="filter-customer" name="customer_id" class="input" data-filter>
                <option value=""><?= e(t('common.all')) ?></option>
                <?php foreach ($customers as $customer): ?>
                    <option value="<?= e($customer['id']) ?>"<?= $sel($filters['customer_id'], $customer['id']) ?>><?= e($customer['name']) ?></option>
                <?php endforeach; ?>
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
        <table class="display" data-table="deliveries" data-source="<?= e(url('/deliveries/data')) ?>" data-row-link="<?= e(url('/deliveries/{id}')) ?>"></table>
    </div>
</section>
