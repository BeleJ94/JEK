<?php
/**
 * Livraisons : répertoire des bons de livraison, avec ceux qui attendent encore le bon signé du client.
 * @var array $filters  @var list<array> $customers  @var array{ready: int, waiting: int} $pending réservations en cours, livrables ou en attente
 */
$view->share('pageScripts', ['js/reports.js', 'js/deliveries.js']);
// Rapport des livraisons (js/deliveries.js) : complet, ou seulement ce qui reste à livrer.
$exportLabels = ['excel' => t('js.export_excel'), 'pdf' => t('js.export_pdf')];
$reportLabels = ['excel' => t('deliveries.report_excel'), 'pdf' => t('deliveries.report_pdf')];
$reportButtons = static fn (string $scope, string $class): string => implode('', array_map(static fn (string $kind): string => '<button type="button" class="' . $class . '" data-delivery-report="' . $kind . '" data-scope="' . $scope . '"><i data-lucide="'
    . ($kind === 'excel' ? 'file-spreadsheet' : 'file-text') . '"></i>' . e(($scope === 'all' ? $reportLabels : $exportLabels)[$kind]) . '</button>', ['excel', 'pdf']));
$sel = static fn (mixed $current, mixed $value): string => $current !== null && (string) $current === (string) $value ? ' selected' : '';
$today = date('Y-m-d');
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="truck"></i></span>
        <div><h1><?= e(t('nav.deliveries')) ?></h1><div class="page-title__meta"><span><?= e(t('deliveries.intro')) ?></span></div></div>
    </div>
    <div class="page-header__actions">
        <?= $reportButtons('all', 'btn') ?>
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
    <div class="sd-lines__bar"><h2><i data-lucide="package-check"></i> <?= e(t('deliveries.to_deliver')) ?></h2><span class="btn-row"><?= $reportButtons('to_deliver', 'btn btn--sm') ?></span></div>
    <p class="muted"><?= e(t('deliveries.to_deliver_hint')) ?></p>
    <div class="table-wrap">
        <table class="display" data-table="to_deliver" data-source="<?= e(url('/deliveries/pending')) ?>" data-row-link="<?= e(url('/reservations/{id}')) ?>"></table>
    </div>
</section>
<?php endif; ?>

<section class="card">
    <div class="sd-lines__bar"><h2><i data-lucide="file-check-2"></i> <?= e(t('deliveries.title')) ?></h2><span class="btn-row">
        <?php foreach (['excel' => 'file-spreadsheet', 'pdf' => 'file-text'] as $kind => $icon): ?><button type="button" class="btn btn--sm" data-export="<?= e($kind) ?>" data-export-table="deliveries" data-export-title="<?= e(t('deliveries.title')) ?>"><i data-lucide="<?= e($icon) ?>"></i><?= e($exportLabels[$kind]) ?></button><?php endforeach; ?>
    </span></div>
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
