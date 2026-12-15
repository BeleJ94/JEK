<?php
/**
 * Commandes fournisseurs : à recevoir, en retard, reçues, clôturées, annulées ; montants commandés, à recevoir et dus
 * au fournisseur (pas pour le magasinier). Un clic sur une ligne ouvre la commande.
 * @var array $filters  @var list<array> $suppliers  @var bool $canManage  @var bool $amounts
 */
$view->share('pageScripts', ['js/reports.js']);
$sel = static fn (mixed $current, mixed $value): string => $current !== null && (string) $current === (string) $value ? ' selected' : '';
$today = date('Y-m-d');
$statuses = ['to_receive' => t('purchases.filter_to_receive'), 'late' => t('purchases.filter_late')];
foreach (\App\Repositories\PurchaseRepository::STATUSES as $s) {
    $statuses[$s] = t('purchase_state.' . $s);
}
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="clipboard-list"></i></span>
        <div><h1><?= e(t('nav.purchases')) ?></h1><div class="page-title__meta"><span><?= e(t('purchases.intro')) ?></span></div></div>
    </div>
    <div class="page-header__actions">
        <?= $view->partial('partials/export_buttons', ['table' => 'purchases', 'exportTitle' => t('nav.purchases')]) ?>
        <?php if ($canManage): ?><a class="btn btn--primary" href="<?= e(url('/purchases/create')) ?>"><i data-lucide="plus"></i><?= e(t('purchases.new')) ?></a><?php endif; ?>
    </div>
</div>

<div class="kpis kpis--compact" data-report-totals="purchases">
    <div class="kpi kpi--hero">
        <div class="kpi__label"><?= e(t('purchases.kpi_to_receive')) ?></div>
        <div class="kpi__value" data-report-total="to_receive">—</div>
        <?php if ($amounts): ?><div class="kpi__hint" data-report-total="to_receive_value"></div><?php endif; ?>
    </div>
    <div class="kpi" data-report-tone="warn">
        <div class="kpi__label"><?= e(t('purchases.kpi_late')) ?></div>
        <div class="kpi__value" data-report-total="late">—</div>
        <div class="kpi__hint"><?= e(t('purchases.kpi_late_hint')) ?></div>
    </div>
    <?php if ($amounts): ?>
    <div class="kpi">
        <div class="kpi__label"><?= e(t('purchases.kpi_ordered')) ?></div>
        <div class="kpi__value" data-report-total="ordered">—</div>
    </div>
    <div class="kpi" data-report-tone="bad">
        <div class="kpi__label"><?= e(t('purchases.kpi_due')) ?></div>
        <div class="kpi__value" data-report-total="due">—</div>
        <div class="kpi__hint"><?= e(t('purchases.kpi_due_hint')) ?></div>
    </div>
    <?php endif; ?>
</div>

<section class="card">
    <form class="filters" data-filters-for="purchases">
        <div class="field">
            <label for="filter-status"><?= e(t('fields.status')) ?></label>
            <select id="filter-status" name="status" class="input" data-filter>
                <option value=""><?= e(t('common.all')) ?></option>
                <?php foreach ($statuses as $value => $label): ?><option value="<?= e($value) ?>"<?= $sel($filters['status'], $value) ?>><?= e($label) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="filter-supplier"><?= e(t('purchases.supplier')) ?></label>
            <select id="filter-supplier" name="supplier_id" class="input" data-filter>
                <option value=""><?= e(t('common.all')) ?></option>
                <?php foreach ($suppliers as $s): ?><option value="<?= e($s['id']) ?>"<?= $sel($filters['supplier_id'], $s['id']) ?>><?= e($s['name']) ?></option><?php endforeach; ?>
            </select>
        </div>
        <?php if ($amounts): ?>
        <div class="field">
            <label for="filter-due"><?= e(t('purchases.due')) ?></label>
            <select id="filter-due" name="due" class="input" data-filter>
                <option value=""><?= e(t('common.all')) ?></option>
                <option value="yes"<?= $sel($filters['due'], 'yes') ?>><?= e(t('purchases.filter_due')) ?></option>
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
        <table class="display" data-table="purchases" data-source="<?= e(url('/purchases/data')) ?>" data-row-link="<?= e(url('/purchases/{id}')) ?>"></table>
    </div>
</section>
