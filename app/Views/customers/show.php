<?php
/**
 * Compte d'un client : ce qu'il a commandé, ce qui est facturé, payé et encore dû — tout est calculé à partir des
 * réservations, factures et versements, rien ne se saisit ici.
 *
 * @var array $customer  @var array $account totaux (CustomerRepository::account)  @var list<array> $payments derniers versements
 * @var bool $canReserve
 */
$id = (int) $customer['id'];
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="contact"></i></span>
        <div>
            <h1><?= e($customer['name']) ?> <?= (int) $customer['is_active'] === 1 ? '' : badge('muted', t('user_state.inactive')) ?></h1>
            <div class="page-title__meta">
                <?php if ($customer['contact']): ?><span><i data-lucide="user"></i><?= e($customer['contact']) ?></span><?php endif; ?>
                <?php if ($customer['phone']): ?><span><i data-lucide="phone"></i><?= e($customer['phone']) ?></span><?php endif; ?>
                <?php if ($customer['email']): ?><span><i data-lucide="mail"></i><?= e($customer['email']) ?></span><?php endif; ?>
            </div>
        </div>
    </div>
    <div class="page-header__actions">
        <a class="btn" href="<?= e(url("/customers/$id/edit")) ?>"><i data-lucide="pencil"></i><?= e(t('customers.edit')) ?></a>
        <?php if ($canReserve && (int) $customer['is_active'] === 1): ?>
            <a class="btn btn--primary" href="<?= e(url('/reservations/create', ['customer_id' => $id])) ?>"><i data-lucide="plus"></i><?= e(t('reservations.new')) ?></a>
        <?php endif; ?>
    </div>
</div>

<div class="kpis kpis--compact">
    <div class="kpi kpi--hero">
        <div class="kpi__label"><?= e(t('customers.kpi_ordered')) ?></div>
        <div class="kpi__value"><?= e(format_money($account['ordered'])) ?></div>
        <div class="kpi__hint"><?= e(t('customers.kpi_ordered_hint', ['count' => $account['count'], 'open' => $account['open']])) ?></div>
    </div>
    <div class="kpi">
        <div class="kpi__label"><?= e(t('customers.kpi_invoiced')) ?></div>
        <div class="kpi__value"><?= e(format_money($account['invoiced'])) ?></div>
        <div class="kpi__hint"><?= e(t('customers.kpi_invoiced_hint', ['count' => $account['invoices']])) ?></div>
    </div>
    <div class="kpi">
        <div class="kpi__label"><?= e(t('invoices.total_paid')) ?></div>
        <div class="kpi__value"><?= e(format_money($account['paid'])) ?></div>
    </div>
    <div class="kpi<?= $account['balance'] > 0 ? ' kpi--warn' : '' ?>">
        <div class="kpi__label"><?= e(t('customers.kpi_balance')) ?></div>
        <div class="kpi__value"><?= e(format_money($account['balance'])) ?></div>
        <div class="kpi__hint"><?= e($account['late'] > 0 ? t('customers.kpi_late', ['count' => $account['late'], 'amount' => format_money($account['late_amount'])]) : t('customers.kpi_not_late')) ?></div>
    </div>
</div>

<div class="grid grid--main-side sd-show">
    <div class="sd-show__main">
        <section class="card">
            <div class="card__title"><h2><i data-lucide="receipt-text"></i><?= e(t('nav.invoices')) ?></h2></div>
            <div class="table-wrap">
                <table class="display" data-table="invoices" data-hide-columns="customer_name" data-source="<?= e(url('/invoices/data', ['customer_id' => $id])) ?>" data-row-link="<?= e(url('/invoices/{id}')) ?>" data-page-length="5"></table>
            </div>
        </section>
        <section class="card">
            <div class="card__title"><h2><i data-lucide="bookmark-check"></i><?= e(t('customers.reservations')) ?></h2></div>
            <div class="table-wrap">
                <table class="display" data-table="reservations" data-hide-columns="customer_name" data-source="<?= e(url('/reservations/data', ['customer_id' => $id])) ?>" data-row-link="<?= e(url('/reservations/{id}')) ?>" data-page-length="5"></table>
            </div>
        </section>
    </div>
    <div class="sd-show__side">
        <section class="card sd-side">
            <h2><i data-lucide="hand-coins"></i><?= e(t('customers.last_payments')) ?></h2>
            <?php if ($payments === []): ?>
                <p class="muted sd-side__hint"><?= e(t('invoices.no_payment')) ?></p>
            <?php else: ?>
                <ul class="sd-pay">
                    <?php foreach ($payments as $p): ?>
                        <li>
                            <span><strong><?= e(format_date($p['paid_on'])) ?></strong>
                                <small class="muted"><a href="<?= e(url('/reservations/' . $p['reservation_id'])) ?>"><?= e($p['invoice_reference'] ?? $p['reservation_reference']) ?></a> · <?= e(t('payment_method.' . $p['method'])) ?><?= $p['reference'] ? ' · ' . e($p['reference']) : '' ?></small><?php if (($note = payment_currency_note($p)) !== ''): ?>
                                <small class="muted"><?= e($note) ?></small><?php endif; ?></span>
                            <strong class="nowrap"><?= e(format_money($p['amount'])) ?></strong>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
        <?php if ($customer['address'] || $customer['notes']): ?>
        <section class="card sd-side">
            <h2><i data-lucide="info"></i><?= e(t('products.details')) ?></h2>
            <dl class="dl">
                <?php if ($customer['address']): ?><dt><?= e(t('fields.address')) ?></dt><dd><?= e($customer['address']) ?></dd><?php endif; ?>
                <?php if ($customer['notes']): ?><dt><?= e(t('fields.notes')) ?></dt><dd><?= e($customer['notes']) ?></dd><?php endif; ?>
            </dl>
        </section>
        <?php endif; ?>
    </div>
</div>
