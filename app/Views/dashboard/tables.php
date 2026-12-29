<?php
/*
 * Trois tableaux du tableau de bord : produits en bon état, en mauvais état, réservations des clients.
 * Chacun a son en-tête (titre, « Filtres » qui déplie les critères, Excel, PDF, lien vers la page complète), ses totaux
 * (réponse de la liste, js/reports.js) et sa liste courte. L'en-tête est le formulaire de filtres de la liste.
 */
$sel = static fn (string $id, string $name, string $label, string $all, array $options): string =>
    '<div class="field"><label for="' . e($id) . '">' . e($label) . '</label><select id="' . e($id) . '" name="' . e($name) . '" class="input" data-filter>'
    . '<option value="">' . e($all) . '</option>'
    . implode('', array_map(static fn ($value, $text): string => '<option value="' . e($value) . '">' . e($text) . '</option>', array_keys($options), $options))
    . '</select></div>';
$categoryOptions = array_column($categories, 'name', 'id');
$warehouseOptions = count($warehouses) > 1 ? array_column($warehouses, 'name', 'id') : [];
$common = static fn (string $key): string =>
    $sel("f-$key-category", 'category_id', t('fields.category_id'), t('common.all_f'), $categoryOptions)
    . ($warehouseOptions !== [] ? $sel("f-$key-warehouse", 'warehouse_id', t('fields.warehouse_id'), t('filters.all_warehouses'), $warehouseOptions) : '');
$levels = [];
foreach (\App\Controllers\ProductController::LEVELS as $level) {
    $levels[$level] = t('stock_level.' . $level);
}
$today = date('Y-m-d');
$panels = [];
if ($currentUser->can('stock_reports.view')) {
    $panels['good'] = [
        'icon' => 'package-check', 'title' => t('report_title.good'), 'hint' => t('dashboard_report_hint.good'), 'source' => '/reports/good/data', 'row' => '/products/{id}',
        'page' => ['/reports/good', t('dashboard.full_report')], 'totals' => ['good_items' => t('report_total.good_items'), 'reserved_items' => t('report_total.reserved_items'), 'good_value' => t('report_total.good_value'), 'good_sale_value' => t('report_total.good_sale_value')],
        'filters' => $common('good') . $sel('f-good-level', 'level', t('filters.level'), t('common.all'), $levels), 'hidden' => [],
    ];
    $panels['bad'] = [
        'icon' => 'package-x', 'title' => t('report_title.bad'), 'hint' => t('dashboard_report_hint.bad'), 'source' => '/reports/bad/data', 'row' => '/products/{id}',
        'page' => ['/reports/bad', t('dashboard.full_report')], 'totals' => ['bad_items' => t('report_total.bad_items'), 'bad_value' => t('report_total.bad_value'), 'bad_sale_value' => t('report_total.bad_sale_value')],
        'filters' => $common('bad'), 'hidden' => [],
    ];
}
if ($currentUser->can('reservations.view')) {
    $panels['reservations'] = [
        'icon' => 'bookmark-check', 'title' => t('dashboard.reservations_title'), 'hint' => t('dashboard.reservations_hint'), 'source' => '/reservations/data', 'row' => '/reservations/{id}',
        'page' => ['/reservations?status=open', t('common.see_all')],
        'totals' => ['count' => t('reservations.kpi_open'), 'amount' => t('dashboard.reservations_amount'), 'unpaid' => t('report_total.unpaid'), 'unpaid_amount' => t('report_total.unpaid_amount'),
            'paid' => t('report_total.paid'), 'paid_amount' => t('report_total.paid_amount')],
        'tones' => ['unpaid' => 'is-warn', 'unpaid_amount' => 'is-warn', 'paid' => 'is-ok', 'paid_amount' => 'is-ok'],
        'filters' => ($currentUser->can('amounts.view') ? $sel('f-res-payment', 'payment', t('fields.payment'), t('common.all'), ['unpaid' => t('reservation_payment.unpaid'), 'paid' => t('reservation_payment.paid')]) : '')
            . $common('res')
            . '<div class="field"><label for="f-res-from">' . e(t('common.from')) . '</label><input id="f-res-from" type="date" name="from" class="input" max="' . e($today) . '" data-filter></div>'
            . '<div class="field"><label for="f-res-to">' . e(t('common.to')) . '</label><input id="f-res-to" type="date" name="to" class="input" max="' . e($today) . '" data-filter></div>',
        'hidden' => ['status' => 'open'],
    ];
    if (!$currentUser->can('amounts.view')) {
        // Magasinier : le nombre de réservations en cours seulement, ni montant ni état de paiement.
        $panels['reservations']['totals'] = ['count' => t('reservations.kpi_open')];
    }
}
$panelHtml = static function (string $key, array $p) use ($currentUser): string {
    $table = 'dash_' . $key;
    ob_start(); ?>
    <section class="card dash-report dash-report--<?= e($key) ?>">
        <form class="filters dash-report__head" data-filters-for="<?= e($table) ?>">
            <?php foreach ($p['hidden'] as $name => $value): ?><input type="hidden" name="<?= e($name) ?>" value="<?= e($value) ?>"><?php endforeach; ?>
            <span class="dash-report__icon"><i data-lucide="<?= e($p['icon']) ?>"></i></span>
            <div class="dash-report__title"><h2 title="<?= e($p['hint']) ?>"><?= e($p['title']) ?></h2></div>
            <button type="button" class="btn filters__toggle" data-filters-toggle aria-expanded="false" title="<?= e(t('common.more_filters')) ?>">
                <i data-lucide="sliders-horizontal"></i><?= e(t('dashboard.filters')) ?><span class="filters__toggle-count" data-filters-more-count hidden></span>
            </button>
            <button type="button" class="btn" data-export="excel" data-export-table="<?= e($table) ?>" data-export-title="<?= e($p['title']) ?>" title="<?= e(t('dashboard.export_excel_hint')) ?>"><i data-lucide="file-spreadsheet"></i><?= e(t('common.export_excel')) ?></button>
            <button type="button" class="btn" data-export="pdf" data-export-table="<?= e($table) ?>" data-export-title="<?= e($p['title']) ?>" title="<?= e(t('dashboard.export_pdf_hint')) ?>"><i data-lucide="file-text"></i><?= e(t('common.export_pdf')) ?></button>
            <?php if ($key === 'reservations' && $currentUser->can('reservations.manage')): ?>
                <a class="btn btn--primary" href="<?= e(url('/reservations/create')) ?>"><i data-lucide="plus"></i><?= e(t('reservations.new')) ?></a>
            <?php endif; ?>
            <a class="btn" href="<?= e(url($p['page'][0])) ?>"><?= e($p['page'][1]) ?><i data-lucide="arrow-right"></i></a>
            <div class="filters__more" data-filters-more hidden><?= $p['filters'] ?></div>
        </form>
        <dl class="dash-report__stats" data-report-totals="<?= e($table) ?>">
            <?php foreach ($p['totals'] as $total => $label): ?>
                <div<?= isset($p['tones'][$total]) ? ' class="' . e($p['tones'][$total]) . '"' : '' ?>><dt><?= e($label) ?></dt><dd data-report-total="<?= e($total) ?>">—</dd></div>
            <?php endforeach; ?>
        </dl>
        <div class="table-wrap">
            <table class="display" data-table="<?= e($table) ?>" data-source="<?= e(url($p['source'])) ?>" data-row-link="<?= e(url($p['row'])) ?>" data-page-length="5"></table>
        </div>
    </section>
    <?php return (string) ob_get_clean();
};
?>
<?php if (isset($panels['good'])): ?>
<div class="grid dash-reports"><?= $panelHtml('good', $panels['good']) ?><?= $panelHtml('bad', $panels['bad']) ?></div>
<?php endif; ?>
<?php if (isset($panels['reservations'])): ?>
<?= $panelHtml('reservations', $panels['reservations']) ?>
<?php endif; ?>
