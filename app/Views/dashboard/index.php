<?php
/** @var array $stats  @var \App\Security\CurrentUser $currentUser */
$stock = $stats['stock'];
$users = $stats['users'];
$activity = $stats['activity'];
if ($stock !== null) {
    $view->share('pageScripts', ['vendor/chart.umd.min.js', 'js/dashboard.js', 'js/dashboard-charts.js', 'js/reports.js']);
}
$today = date('Y-m-d');
$levelChips = [
    ['label' => t('common.all'), 'params' => []],
    ['label' => t('stock_level.out'), 'params' => ['level' => 'out']],
    ['label' => t('stock_level.low'), 'params' => ['level' => 'low']],
    ['label' => t('stock_level.ok'), 'params' => ['level' => 'ok']],
];
$stateChips = [
    ['label' => t('common.all'), 'params' => []],
    ['label' => t('user_state.active'), 'params' => ['state' => 'active']],
    ['label' => t('user_state.inactive'), 'params' => ['state' => 'inactive']],
    ['label' => t('user_state.locked'), 'params' => ['state' => 'locked']],
];
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="layout-dashboard"></i></span>
        <div>
            <h1><?= e(t('nav.dashboard')) ?></h1>
            <div class="page-title__meta"><span><?= e(t('dashboard.welcome', ['name' => $currentUser->firstName])) ?></span></div>
        </div>
    </div>
    <div class="page-header__actions">
        <?= $view->partial('partials/currency_switch', ['currentUser' => $currentUser, 'currentPath' => $currentPath]) ?>
        <?php if ($currentUser->can('stock.move')): ?>
            <a class="btn" href="<?= e(url('/movements/create', ['type' => 'out'])) ?>"><i data-lucide="arrow-up-from-line"></i><?= e(t('movements.new_out')) ?></a>
            <a class="btn btn--primary" href="<?= e(url('/movements/create', ['type' => 'in'])) ?>"><i data-lucide="arrow-down-to-line"></i><?= e(t('movements.new_in')) ?></a>
        <?php endif; ?>
    </div>
</div>

<?php if ($stock !== null): ?>
<?php $products = $stock['products']; ?>
<div class="kpis kpis--compact">
    <button type="button" class="kpi kpi--button kpi--hero"<?= drill('products', '/products/data', t('dashboard.products_active'), ['state' => 'active'], '/products', '/products/{id}', $levelChips) ?>>
        <div class="kpi__label"><?= e(t('dashboard.products_active')) ?></div>
        <div class="kpi__value"><?= e(format_number($products['active'])) ?></div>
        <div class="kpi__hint"><?= e(t('dashboard.products_inactive', ['count' => $products['inactive']])) ?></div>
    </button>
    <button type="button" class="kpi kpi--button<?= $products['out'] > 0 ? ' kpi--alert' : '' ?>"<?= drill('products', '/products/data', t('dashboard.stock_out'), ['level' => 'out'], '/products', '/products/{id}') ?>>
        <div class="kpi__label"><?= e(t('dashboard.stock_out')) ?></div>
        <div class="kpi__value"><?= e(format_number($products['out'])) ?></div>
        <div class="kpi__hint"><?= e(t('dashboard.stock_out_hint')) ?></div>
    </button>
    <button type="button" class="kpi kpi--button<?= $products['low'] > 0 ? ' kpi--warn' : '' ?>"<?= drill('products', '/products/data', t('dashboard.stock_low'), ['level' => 'low'], '/products', '/products/{id}') ?>>
        <div class="kpi__label"><?= e(t('dashboard.stock_low')) ?></div>
        <div class="kpi__value"><?= e(format_number($products['low'])) ?></div>
        <div class="kpi__hint"><?= e(t('dashboard.stock_low_hint')) ?></div>
    </button>
    <?php if ($stock['value'] !== null): ?>
    <a class="kpi" href="<?= e(url('/products')) ?>">
        <div class="kpi__label"><?= e(t('dashboard.stock_value')) ?></div>
        <div class="kpi__value"><?= e(format_stock_value($stock['value'])) ?></div>
        <div class="kpi__split"><span><?= e(t('stock_state.good')) ?> <strong><?= e(format_stock_value($stock['good_value'])) ?></strong></span><span><?= e(t('stock_state.bad')) ?> <strong><?= e(format_stock_value($stock['bad_value'])) ?></strong></span></div>
        <?php if ($products['no_cost'] > 0): ?><div class="kpi__hint kpi__hint--warn"><?= e(t('dashboard.no_cost', ['n' => (string) $products['no_cost']])) ?></div>
        <?php else: ?><div class="kpi__hint"><?= e(t('dashboard.stock_value_hint')) ?></div><?php endif; ?>
    </a>
    <?php endif; ?>
    <?php if ($stock['sale_value'] !== null): ?>
    <a class="kpi" href="<?= e(url('/products')) ?>">
        <div class="kpi__label"><?= e(t('dashboard.sale_value')) ?></div>
        <div class="kpi__value"><?= e(format_stock_value($stock['sale_value'])) ?></div>
        <?php if ($products['no_price'] > 0): ?><div class="kpi__hint kpi__hint--warn"><?= e(t('dashboard.no_price', ['n' => (string) $products['no_price']])) ?></div>
        <?php else: ?><div class="kpi__hint"><?= e(t('dashboard.sale_value_hint')) ?></div><?php endif; ?>
    </a>
    <?php endif; ?>
    <button type="button" class="kpi kpi--button"<?= drill('movements', '/movements/data', t('dashboard.movements_today'), ['from' => $today, 'to' => $today], '/movements', '/products/{product_id}') ?>>
        <div class="kpi__label"><?= e(t('dashboard.movements_today')) ?></div>
        <div class="kpi__value"><?= e(format_number($stock['today']['total'])) ?></div>
        <div class="kpi__hint"><?= e(t('dashboard.movements_today_hint', ['in' => $stock['today']['in'], 'out' => $stock['today']['out']])) ?></div>
    </button>
</div>

<?= $view->partial('dashboard/tables', ['currentUser' => $currentUser, 'categories' => $categories, 'warehouses' => $warehouses]) ?>

<div class="grid grid--main-side">
    <section class="card">
        <div class="trend-chart" data-trend-chart>
            <header class="trend-chart__head">
                <div>
                    <h2><i data-lucide="activity"></i><?= e(t('dashboard.trend_title')) ?></h2>
                    <p class="muted small" data-trend-range></p>
                </div>
                <div class="trend-chart__tools">
                    <label class="trend-chart__toggle"><input type="checkbox" data-trend-average> <?= e(t('dashboard.trend_average')) ?></label>
                    <div class="seg-toggle" role="group" aria-label="<?= e(t('demand.period')) ?>">
                        <?php foreach ([7, 30, 90] as $days): ?>
                            <button type="button" data-trend-days="<?= e($days) ?>" aria-pressed="<?= $days === 30 ? 'true' : 'false' ?>"><?= e(t('demand.days_short', ['days' => $days])) ?></button>
                        <?php endforeach; ?>
                    </div>
                </div>
            </header>
            <div class="trend-chart__series" data-trend-series role="group" aria-label="<?= e(t('dashboard.trend_series')) ?>"></div>
            <div class="chart-box chart-box--trend">
                <canvas id="chart-movements" role="img" aria-label="<?= e(t('dashboard.trend_title')) ?>"></canvas>
                <div class="trend-tip" data-trend-tip hidden></div>
            </div>
            <p class="muted small trend-chart__hint"><i data-lucide="mouse-pointer-click"></i> <?= e(t('dashboard.trend_hint')) ?></p>
        </div>
        <details class="chart-table">
            <summary class="muted"><?= e(t('dashboard.table_view')) ?></summary>
            <div class="table-wrap">
                <table class="table" data-no-dt>
                    <thead><tr><th><?= e(t('dashboard.day')) ?></th><th class="num"><?= e(t('js.series_in')) ?></th><th class="num"><?= e(t('js.series_out')) ?></th><th class="num"><?= e(t('js.series_other')) ?></th></tr></thead>
                    <tbody data-trend-table></tbody>
                </table>
            </div>
        </details>
    </section>

    <section class="card">
        <div class="card__title">
            <h2><i data-lucide="shopping-cart"></i><?= e(t('dashboard.restock_title')) ?></h2>
            <?php if ($stock['restock'] !== []): ?><a class="small" href="<?= e(url('/products', ['level' => 'low'])) ?>"><?= e(t('common.see_all')) ?></a><?php endif; ?>
        </div>
        <?php if ($stock['restock'] === []): ?>
            <p class="empty"><i data-lucide="circle-check-big"></i> <?= e(t('dashboard.restock_none')) ?></p>
        <?php else: ?>
            <ul class="restock">
                <?php foreach ($stock['restock'] as $p): ?>
                    <?php $out = (float) $p['quantity'] <= 0; $rate = (float) $p['alert_threshold'] > 0 ? (int) min(100, round((float) $p['quantity'] * 100 / (float) $p['alert_threshold'])) : 0; ?>
                    <li>
                        <a href="<?= e(url('/products/' . $p['id'])) ?>">
                            <span class="restock__name"><strong><?= e($p['name']) ?></strong><small><?= e($p['sku']) ?></small></span>
                            <span class="restock__level">
                                <?= badge($out ? 'danger' : 'warning', $out ? t('stock_level.out') : format_qty($p['quantity']) . ' ' . $p['unit']) ?>
                                <small><?= e(t('dashboard.restock_threshold', ['threshold' => format_qty($p['alert_threshold']), 'unit' => $p['unit']])) ?></small>
                            </span>
                            <span class="restock__bar" aria-hidden="true"><span class="<?= $out ? 'is-out' : '' ?>" style="width: <?= e(max(4, $rate)) ?>%"></span></span>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
</div>

<?php $charts = $stats['charts']; $seg = static function (array $values, int $default): string {
    $out = '<div class="seg-toggle" role="group" aria-label="' . e(t('demand.period')) . '">';
    foreach ($values as $days) {
        $out .= '<button type="button" data-days="' . $days . '" aria-pressed="' . ($days === $default ? 'true' : 'false') . '">' . e(t('demand.days_short', ['days' => $days])) . '</button>';
    }
    return $out . '</div>';
}; ?>
<div class="chart-grid">
    <section class="card chart-card" data-chart="health">
        <header class="chart-card__head">
            <div><h2><i data-lucide="heart-pulse"></i><?= e(t('dashboard.health_title')) ?></h2><p class="muted small"><?= e(t('dashboard.health_hint')) ?></p></div>
        </header>
        <div class="health">
            <div class="health__ring"><canvas aria-label="<?= e(t('dashboard.health_title')) ?>" role="img"></canvas><div class="health__center" data-health-center></div></div>
            <ul class="health__legend" data-health-legend></ul>
        </div>
    </section>

    <section class="card chart-card" data-chart="warehouses">
        <header class="chart-card__head">
            <div><h2><i data-lucide="warehouse"></i><?= e(t('dashboard.warehouses_chart')) ?></h2><p class="muted small"><?= e(t('dashboard.warehouses_hint')) ?></p></div>
            <?php if ($currentUser->can('costs.view')): ?>
            <div class="seg-toggle" role="group" aria-label="<?= e(t('dashboard.measure')) ?>">
                <button type="button" data-measure="qty" aria-pressed="true"><?= e(t('dashboard.measure_qty')) ?></button>
                <button type="button" data-measure="value" aria-pressed="false"><?= e(t('dashboard.measure_value')) ?></button>
            </div>
            <?php endif; ?>
        </header>
        <div class="chart-box chart-box--card"><canvas aria-label="<?= e(t('dashboard.warehouses_chart')) ?>" role="img"></canvas><div class="trend-tip" data-tip hidden></div></div>
    </section>

    <?php if (isset($charts['value'])): ?>
    <section class="card chart-card" data-chart="value">
        <header class="chart-card__head">
            <div><h2><i data-lucide="landmark"></i><?= e(t('dashboard.value_title')) ?></h2><p class="muted small" data-range></p></div>
            <?= $seg([30, 90, 180], 90) ?>
        </header>
        <div class="chart-card__kpis" data-kpis></div>
        <div class="chart-box chart-box--card"><canvas aria-label="<?= e(t('dashboard.value_title')) ?>" role="img"></canvas><div class="trend-tip" data-tip hidden></div></div>
        <p class="muted small chart-card__note"><?= e(t('dashboard.value_note')) ?></p>
    </section>
    <?php endif; ?>

    <?php if (isset($charts['sales'])): ?>
    <section class="card chart-card" data-chart="sales">
        <header class="chart-card__head">
            <div><h2><i data-lucide="hand-coins"></i><?= e(t('dashboard.sales_title')) ?></h2><p class="muted small" data-range></p></div>
            <?= $seg([30, 90, 180], 90) ?>
        </header>
        <div class="chart-card__kpis" data-kpis></div>
        <div class="chart-box chart-box--card"><canvas aria-label="<?= e(t('dashboard.sales_title')) ?>" role="img"></canvas><div class="trend-tip" data-tip hidden></div></div>
        <p class="muted small chart-card__note"><?= e(t('dashboard.sales_note')) ?></p>
    </section>
    <?php endif; ?>
</div>

<section class="card">
    <div class="card__title">
        <h2><i data-lucide="arrow-left-right"></i><?= e(t('dashboard.recent_title')) ?></h2>
        <a class="small" href="<?= e(url('/movements')) ?>"><?= e(t('common.see_all')) ?></a>
    </div>
    <?php if ($stock['recent'] === []): ?>
        <p class="empty"><?= e(t('movements.empty')) ?></p>
    <?php else: ?>
        <div class="table-wrap"><table class="table" data-no-dt>
            <thead><tr><th><?= e(t('js.date')) ?></th><th><?= e(t('fields.type')) ?></th><th><?= e(t('fields.product_id')) ?></th><th><?= e(t('fields.warehouse_id')) ?></th>
                <th class="num"><?= e(t('fields.quantity')) ?></th><th class="num"><?= e(t('js.balance_after')) ?></th><th><?= e(t('js.document')) ?></th><th><?= e(t('js.user')) ?></th></tr></thead>
            <tbody><?= $view->partial('partials/movement_rows', ['movements' => $stock['recent']]) ?></tbody>
        </table></div>
    <?php endif; ?>
</section>

<?php
// Adresses des fenêtres de détail des graphiques : seulement celles que le rôle peut ouvrir.
$chartUrls = ['movements' => url('/movements/data'), 'movements_page' => url('/movements'), 'product' => url('/products/{product_id}'),
    'products' => url('/products'), 'products_data' => url('/products/data'), 'product_row' => url('/products/{id}')];
if ($currentUser->can('reservations.view')) {
    $chartUrls += ['reservations' => url('/reservations/data'), 'reservations_page' => url('/reservations'), 'reservation_row' => url('/reservations/{id}')];
}
if ($currentUser->can('invoices.view')) {
    $chartUrls += ['invoices' => url('/invoices/data'), 'invoices_page' => url('/invoices'), 'invoice_row' => url('/invoices/{id}')];
}
?>
<script type="application/json" id="dashboard-data"><?= json_for_html(['daily' => $stock['daily'], 'charts' => $stats['charts'], 'urls' => $chartUrls]) ?></script>
<?php endif; ?>

<?php if ($users !== null || $activity !== null): ?>
<div class="kpis kpis--compact">
    <?php if ($users !== null): ?>
    <button type="button" class="kpi kpi--button"<?= drill('users', '/users/data', t('dashboard.users_active'), ['state' => 'active'], '/users', '/users/{id}/edit', $stateChips) ?>>
        <div class="kpi__label"><?= e(t('dashboard.users_active')) ?></div>
        <div class="kpi__value"><?= e($users['active']) ?></div>
        <div class="kpi__hint"><?= e(t('dashboard.users_inactive', ['count' => $users['inactive']])) ?></div>
    </button>
    <button type="button" class="kpi kpi--button<?= $users['locked'] > 0 ? ' kpi--alert' : '' ?>"<?= drill('users', '/users/data', t('dashboard.users_locked'), ['state' => 'locked'], '/users', '/users/{id}/edit') ?>>
        <div class="kpi__label"><?= e(t('dashboard.users_locked')) ?></div>
        <div class="kpi__value"><?= e($users['locked']) ?></div>
        <div class="kpi__hint"><?= e(t('dashboard.users_locked_hint')) ?></div>
    </button>
    <?php endif; ?>
    <?php if ($activity !== null): ?>
    <button type="button" class="kpi kpi--button"<?= drill('activity', '/activity/data', t('dashboard.actions_today'), ['from' => $today], '/activity') ?>>
        <div class="kpi__label"><?= e(t('dashboard.actions_today')) ?></div>
        <div class="kpi__value"><?= e($activity['today']) ?></div>
        <div class="kpi__hint"><?= e(t('dashboard.logins_today', ['count' => $activity['logins_today']])) ?></div>
    </button>
    <button type="button" class="kpi kpi--button<?= $activity['failed_today'] > 0 ? ' kpi--warn' : '' ?>"<?= drill('activity', '/activity/data', t('dashboard.failed_today'), ['from' => $today, 'action' => 'login_failed'], '/activity') ?>>
        <div class="kpi__label"><?= e(t('dashboard.failed_today')) ?></div>
        <div class="kpi__value"><?= e($activity['failed_today']) ?></div>
        <div class="kpi__hint"><?= e(t('dashboard.failed_today_hint')) ?></div>
    </button>
    <?php endif; ?>
</div>
<?php endif; ?>
