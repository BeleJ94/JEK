<?php
/**
 * Répertoire des comptes de trésorerie (TreasuryController::accounts), entrée du menu Trésorerie : un tableau DataTables
 * (/treasury/accounts/data) filtrable par nature et état, avec recherche, tri, totaux (solde total, par nature, flux du jour)
 * et exports Excel / PDF qui reprennent ces totaux. Une ligne ouvre la fiche du compte ; une caisse a son bouton Caisse du jour.
 * La Direction ajoute un compte (fenêtre) et le modifie depuis sa fiche.
 *
 * @var list<array> $accounts  @var \App\Domain\RateTable $rates  @var bool $canEdit  @var bool $canManage
 */
use App\Domain\Treasury;

$view->share('pageScripts', ['js/reports.js', 'js/treasury.js']);
$icons = ['cash' => 'banknote', 'mobile' => 'smartphone', 'bank' => 'landmark'];
$adding = old('_form') === 'new';
$active = array_filter($accounts, static fn (array $a): bool => (bool) $a['is_active']);
$total = array_sum(array_map(static fn (array $a): float => (float) $a['balance_usd'], $active));
// Monnaies proposées : le dollar et celles qui ont un taux.
$currencyOptions = [];
foreach (['USD', ...$rates->codes()] as $code) {
    $currencyOptions[$code] = t('currency.' . $code);
}
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="landmark"></i></span>
        <div>
            <h1><?= e(t('treasury.accounts')) ?></h1>
            <div class="page-title__meta"><span><?= e(t('treasury.directory_meta', ['n' => count($active), 'total' => format_money($total)])) ?></span></div>
        </div>
    </div>
    <div class="page-header__actions">
        <?php if ($canEdit): ?><button type="button" class="btn btn--primary" data-dialog-open="dlg-account"><i data-lucide="plus"></i><?= e(t('treasury.add_account')) ?></button><?php endif; ?>
    </div>
</div>

<section class="card treasury">
    <div class="mv-quick">
        <form class="filters dir-filters" data-filters-for="treasury_accounts">
            <div class="field">
                <label for="dir-kind"><?= e(t('treasury.kind')) ?></label>
                <select id="dir-kind" name="kind" class="input" data-filter>
                    <option value=""><?= e(t('treasury.all_kinds')) ?></option>
                    <?php foreach (Treasury::KINDS as $k): ?><option value="<?= e($k) ?>"><?= e(t('treasury_kind.' . $k)) ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="dir-status"><?= e(t('fields.status')) ?></label>
                <select id="dir-status" name="status" class="input" data-filter>
                    <option value="active"><?= e(t('treasury.status_active')) ?></option>
                    <option value="inactive"><?= e(t('treasury.status_inactive')) ?></option>
                    <option value=""><?= e(t('treasury.status_all')) ?></option>
                </select>
            </div>
        </form>
        <div class="mv-export"><?= $view->partial('partials/export_buttons', ['table' => 'treasury_accounts', 'exportTitle' => t('treasury.accounts')]) ?></div>
    </div>

    <div class="mv-totals dir-totals" data-report-totals="treasury_accounts">
        <div class="mv-totals__key"><span><?= e(t('treasury.total_balance')) ?></span><strong data-report-total="balance">—</strong></div>
        <div><span><?= e(t('treasury_kind.cash')) ?></span><strong data-report-total="cash">—</strong></div>
        <div><span><?= e(t('treasury_kind.mobile')) ?></span><strong data-report-total="mobile">—</strong></div>
        <div><span><?= e(t('treasury_kind.bank')) ?></span><strong data-report-total="bank">—</strong></div>
        <div><span><?= e(t('treasury.today_in')) ?></span><strong class="text-success" data-report-total="today_in">—</strong></div>
        <div><span><?= e(t('treasury.today_out')) ?></span><strong class="text-danger" data-report-total="today_out">—</strong></div>
        <div class="mv-totals__count"><strong data-report-total="count">—</strong> <span><?= e(t('treasury.accounts_count')) ?></span></div>
    </div>

    <div class="table-wrap"><table class="display" data-table="treasury_accounts" data-source="<?= e(url('/treasury/accounts/data')) ?>" data-row-link="<?= e(url('/treasury/accounts/{id}')) ?>"></table></div>
</section>

<?php if ($canEdit): ?>
<dialog class="fx-dialog" id="dlg-account"<?= $adding ? ' data-open-on-load' : '' ?>>
    <div class="fx-dialog__head"><h2><?= e(t('treasury.add_account')) ?></h2><button type="button" class="btn btn--sm" data-dialog-close aria-label="<?= e(t('common.cancel')) ?>"><i data-lucide="x"></i></button></div>
    <form method="post" action="<?= e(url('/treasury/accounts')) ?>" autocomplete="off">
        <?= csrf_field() ?>
        <input type="hidden" name="_form" value="new">
        <input type="hidden" name="is_active" value="1">
        <div class="form-grid">
            <?php if (count($siteChoices = $siteScope->choices()) > 1): ?>
            <?= $view->partial('partials/field', ['name' => 'site_id', 'labelKey' => 'fields.site_id', 'type' => 'select', 'required' => true, 'class' => 'span-2',
                'value' => $adding ? old('site_id') : $siteScope->defaultSiteId(), 'options' => array_column($siteChoices, 'name', 'id')]) ?>
            <?php endif; ?>
            <?= $view->partial('partials/field', ['name' => 'code', 'labelKey' => 'treasury.account_code', 'required' => true, 'value' => $adding ? old('code') : '', 'attrs' => ['maxlength' => 10, 'placeholder' => 'BANQUE2']]) ?>
            <?= $view->partial('partials/field', ['name' => 'name', 'labelKey' => 'fields.name', 'required' => true, 'value' => $adding ? old('name') : '', 'attrs' => ['maxlength' => 80]]) ?>
            <?= $view->partial('partials/field', ['name' => 'kind', 'labelKey' => 'treasury.kind', 'type' => 'select', 'required' => true, 'value' => $adding ? old('kind') : 'bank',
                'options' => array_combine(Treasury::KINDS, array_map(static fn (string $k): string => t('treasury_kind.' . $k), Treasury::KINDS))]) ?>
            <?= $view->partial('partials/field', ['name' => 'currency', 'labelKey' => 'fields.currency', 'type' => 'select', 'required' => true, 'value' => $adding ? old('currency') : 'USD',
                'options' => $currencyOptions, 'hint' => t('treasury.currency_hint')]) ?>
            <?= $view->partial('partials/currency_setup', ['rates' => $rates]) ?>
            <?= $view->partial('partials/field', ['name' => 'number', 'labelKey' => 'treasury.account_number', 'value' => $adding ? old('number') : '', 'attrs' => ['maxlength' => 60]]) ?>
            <?= $view->partial('partials/field', ['name' => 'opening_balance', 'labelKey' => 'treasury.opening_balance', 'type' => 'number', 'value' => $adding ? old('opening_balance') : '0', 'attrs' => ['min' => 0, 'step' => '0.01']]) ?>
            <?= $view->partial('partials/field', ['name' => 'opened_on', 'labelKey' => 'treasury.opened_on', 'type' => 'date', 'value' => $adding ? old('opened_on') : date('Y-m-d'), 'attrs' => ['max' => date('Y-m-d')]]) ?>
        </div>
        <div class="form-actions">
            <button type="button" class="btn" data-dialog-close><?= e(t('common.cancel')) ?></button>
            <button type="submit" class="btn btn--primary"><i data-lucide="plus"></i><?= e(t('treasury.add_account')) ?></button>
        </div>
    </form>
</dialog>
<?php endif; ?>
