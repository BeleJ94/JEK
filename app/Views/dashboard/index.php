<?php
/** @var array $stats  @var \App\Security\CurrentUser $currentUser */
$stock = $stats['stock'];
$users = $stats['users'];
$activity = $stats['activity'];
if ($stock !== null) {
    $view->share('pageScripts', ['vendor/chart.umd.min.js', 'js/dashboard.js', 'js/reports.js']);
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
    <?php if ($currentUser->can('stock.move')): ?>
        <div class="page-header__actions">
            <a class="btn" href="<?= e(url('/movements/create', ['type' => 'out'])) ?>"><i data-lucide="arrow-up-from-line"></i><?= e(t('movements.new_out')) ?></a>
            <a class="btn btn--primary" href="<?= e(url('/movements/create', ['type' => 'in'])) ?>"><i data-lucide="arrow-down-to-line"></i><?= e(t('movements.new_in')) ?></a>
        </div>
    <?php endif; ?>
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
        <div class="kpi__value"><?= e(format_money($stock['value'])) ?></div>
        <div class="kpi__hint"><?= e(t('dashboard.stock_value_hint')) ?></div>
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
        <div class="card__title">
            <h2><?= e(t('dashboard.movements_title', ['days' => count($stock['daily']['keys'])])) ?></h2>
            <span class="muted small"><i data-lucide="mouse-pointer-click"></i> <?= e(t('dashboard.drill_hint')) ?></span>
        </div>
        <div class="chart-box"><canvas id="chart-movements" role="img" aria-label="<?= e(t('dashboard.movements_title', ['days' => count($stock['daily']['keys'])])) ?>"></canvas></div>
        <details class="chart-table">
            <summary class="muted"><?= e(t('dashboard.table_view')) ?></summary>
            <div class="table-wrap">
                <table class="table" data-no-dt>
                    <thead><tr><th><?= e(t('dashboard.day')) ?></th><th class="num"><?= e(t('js.series_in')) ?></th><th class="num"><?= e(t('js.series_out')) ?></th><th class="num"><?= e(t('js.series_other')) ?></th></tr></thead>
                    <tbody>
                    <?php foreach ($stock['daily']['labels'] as $i => $dayLabel): ?>
                        <tr><td><?= e($dayLabel) ?></td><td class="num"><?= e($stock['daily']['in'][$i]) ?></td><td class="num"><?= e($stock['daily']['out'][$i]) ?></td><td class="num"><?= e($stock['daily']['other'][$i]) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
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

<?php if (count($stock['warehouses']) > 1): ?>
<section class="card">
    <div class="card__title"><h2><i data-lucide="warehouse"></i><?= e(t('dashboard.warehouses_title')) ?></h2></div>
    <div class="facts">
        <?php foreach ($stock['warehouses'] as $w): ?>
            <a class="fact" href="<?= e(url('/products', ['warehouse_id' => $w['id']])) ?>">
                <span><strong><?= e($w['name']) ?></strong><br><small class="muted"><?= e(t('dashboard.warehouse_products', ['count' => $w['products']])) ?><?= $stock['value'] !== null ? ' · ' . e(format_money($w['value'])) : '' ?></small></span>
            </a>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>
<script type="application/json" id="dashboard-data"><?= json_for_html(['daily' => $stock['daily'], 'urls' => ['movements' => url('/movements/data'), 'movements_page' => url('/movements'), 'product' => url('/products/{product_id}')]]) ?></script>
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
