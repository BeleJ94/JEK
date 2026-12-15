<?php
/**
 * Factures clients : totaux qui suivent les filtres (js/reports.js), filtres, liste triable et exportable.
 * @var array $filters  @var list<array> $customers
 */
$view->share('pageScripts', ['js/reports.js']);
$sel = static fn (mixed $current, mixed $value): string => $current !== null && (string) $current === (string) $value ? ' selected' : '';
$today = date('Y-m-d');
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="receipt-text"></i></span>
        <div><h1><?= e(t('nav.invoices')) ?></h1><div class="page-title__meta"><span><?= e(t('invoices.intro')) ?></span></div></div>
    </div>
    <div class="page-header__actions">
        <?= $view->partial('partials/export_buttons', ['table' => 'invoices', 'exportTitle' => t('nav.invoices')]) ?>
    </div>
</div>

<div class="kpis kpis--compact" data-report-totals="invoices">
    <div class="kpi kpi--hero">
        <div class="kpi__label"><?= e(t('invoices.kpi_count')) ?></div>
        <div class="kpi__value" data-report-total="count">—</div>
    </div>
    <div class="kpi">
        <div class="kpi__label"><?= e(t('invoices.kpi_amount')) ?></div>
        <div class="kpi__value" data-report-total="amount">—</div>
    </div>
    <div class="kpi">
        <div class="kpi__label"><?= e(t('invoices.total_paid')) ?></div>
        <div class="kpi__value" data-report-total="paid_amount">—</div>
    </div>
    <div class="kpi" data-report-tone="warn">
        <div class="kpi__label"><?= e(t('invoices.balance')) ?></div>
        <div class="kpi__value" data-report-total="balance">—</div>
    </div>
</div>

<section class="card">
    <form class="filters" data-filters-for="invoices">
        <div class="field">
            <label for="filter-collect"><?= e(t('invoices.collect')) ?></label>
            <select id="filter-collect" name="collect" class="input" data-filter>
                <option value=""><?= e(t('common.all')) ?></option>
                <?php foreach (['here' => t('invoices.collect_here'), 'away' => t('invoices.collect_away')] as $c => $label): ?><option value="<?= e($c) ?>"<?= $sel($filters['collect'], $c) ?>><?= e($label) ?></option><?php endforeach; ?>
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
        <table class="display" data-table="invoices" data-source="<?= e(url('/invoices/data')) ?>" data-row-link="<?= e(url('/invoices/{id}')) ?>"></table>
    </div>
</section>
