<?php
/**
 * Réservations des clients : indicateurs des réservations ouvertes, filtres, liste triable et exportable.
 * @var array $filters  @var list<array> $customers  @var list<array> $warehouses  @var array $open totaux des réservations ouvertes  @var bool $canManage
 */
$sel = static fn (mixed $current, mixed $value): string => $current !== null && (string) $current === (string) $value ? ' selected' : '';
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="bookmark-check"></i></span>
        <div><h1><?= e(t('nav.reservations')) ?></h1><div class="page-title__meta"><span><?= e(t('reservations.intro')) ?></span></div></div>
    </div>
    <div class="page-header__actions">
        <?= $view->partial('partials/export_buttons', ['table' => 'reservations', 'exportTitle' => t('nav.reservations')]) ?>
        <?php if ($canManage): ?><a class="btn btn--primary" href="<?= e(url('/reservations/create')) ?>"><i data-lucide="plus"></i><?= e(t('reservations.new')) ?></a><?php endif; ?>
    </div>
</div>

<div class="kpis kpis--compact">
    <div class="kpi kpi--hero">
        <div class="kpi__label"><?= e(t('reservations.kpi_open')) ?></div>
        <div class="kpi__value"><?= e(format_number($open['count'])) ?></div>
        <?php if ($currentUser->can('amounts.view')): ?><div class="kpi__hint"><?= e(format_money($open['amount'])) ?></div><?php endif; ?>
    </div>
    <?php if ($currentUser->can('amounts.view')): ?>
    <div class="kpi<?= $open['unpaid'] > 0 ? ' kpi--warn' : '' ?>">
        <div class="kpi__label"><?= e(t('reservation_state.unpaid')) ?></div>
        <div class="kpi__value"><?= e(format_number($open['unpaid'])) ?></div>
        <div class="kpi__hint"><?= e(format_money($open['unpaid_amount'])) ?></div>
    </div>
    <div class="kpi">
        <div class="kpi__label"><?= e(t('reservation_state.paid')) ?></div>
        <div class="kpi__value"><?= e(format_number($open['paid'])) ?></div>
        <div class="kpi__hint"><?= e(format_money($open['paid_amount'])) ?></div>
    </div>
    <?php endif; ?>
</div>

<section class="card">
    <form class="filters" data-filters-for="reservations">
        <?php if ($filters['product_id'] !== null): ?><input type="hidden" name="product_id" value="<?= e($filters['product_id']) ?>"><?php endif; ?>
        <div class="field">
            <label for="filter-status"><?= e(t('fields.status')) ?></label>
            <select id="filter-status" name="status" class="input" data-filter>
                <option value=""><?= e(t('common.all')) ?></option>
                <?php foreach (\App\Domain\Reservation::STATUSES as $status): ?>
                    <option value="<?= e($status) ?>"<?= $sel($filters['status'], $status) ?>><?= e(t('reservation_status.' . $status)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="filter-payment"><?= e(t('fields.payment')) ?></label>
            <select id="filter-payment" name="payment" class="input" data-filter>
                <option value=""><?= e(t('common.all')) ?></option>
                <?php foreach (\App\Domain\Reservation::PAYMENTS as $payment): ?>
                    <option value="<?= e($payment) ?>"<?= $sel($filters['payment'], $payment) ?>><?= e(t('reservation_payment.' . $payment)) ?></option>
                <?php endforeach; ?>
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
        <?php if (count($warehouses) > 1): ?>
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
        <div class="field">
            <label for="filter-from"><?= e(t('common.from')) ?></label>
            <input id="filter-from" type="date" name="from" class="input" value="<?= e($filters['from']) ?>" max="<?= e(date('Y-m-d')) ?>" data-filter>
        </div>
        <div class="field">
            <label for="filter-to"><?= e(t('common.to')) ?></label>
            <input id="filter-to" type="date" name="to" class="input" value="<?= e($filters['to']) ?>" max="<?= e(date('Y-m-d')) ?>" data-filter>
        </div>
    </form>
    <div class="table-wrap">
        <table class="display" data-table="reservations" data-source="<?= e(url('/reservations/data')) ?>" data-row-link="<?= e(url('/reservations/{id}')) ?>"></table>
    </div>
</section>
