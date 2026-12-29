<?php
/**
 * Fiche d'un compte de trésorerie (TreasuryController::account), lue de haut en bas :
 *   1. En-tête : nature, statut, actions (la caisse mène d'abord à la Caisse du jour) ;
 *   2. Le mois en cours : solde au 1er + entrées − sorties = solde actuel, et ce qui a le plus pesé (sorties par catégorie) ;
 *   3. Mouvements du compte (raccourcis sens / période / sans justificatif, totaux) et, pour une caisse, ses clôtures.
 * La Direction modifie le nom, le numéro et l'état (fenêtre).
 *
 * @var array $account (avec today_in, today_out, last_closing, movements)  @var ?array $month relevé du mois  @var list<array> $categories
 * @var ?array $cash état de la caisse  @var bool $others  @var bool $canEdit  @var bool $canManage
 */
$view->share('pageScripts', ['js/reports.js', 'js/treasury.js']);
$a = $account;
$id = (int) $a['id'];
$icons = ['cash' => 'banknote', 'mobile' => 'smartphone', 'bank' => 'landmark'];
$isCash = $a['kind'] === 'cash';
$editing = old('_form') === 'edit';
$back = '/treasury/accounts/' . $id;
$m = $month ?? ['opening' => (float) $a['balance'], 'in' => 0.0, 'out' => 0.0, 'closing' => (float) $a['balance'], 'count' => 0];
// Sorties du mois par catégorie, de la plus grosse à la plus petite (5 au plus).
$outs = [];
foreach ($categories as $c) {
    if ((float) $c['out'] > 0) {
        $outs[$c['category']] = ($outs[$c['category']] ?? 0) + (float) $c['out'];
    }
}
arsort($outs);
$outs = array_slice($outs, 0, 5, true);
$outMax = $outs === [] ? 0.0 : max($outs);
$canWrite = $canManage && $a['is_active'];
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon td-account__icon--<?= e($a['kind']) ?>"><i data-lucide="<?= e($icons[$a['kind']] ?? 'wallet') ?>"></i></span>
        <div>
            <h1><?= e($a['name']) ?></h1>
            <div class="page-title__meta">
                <span><?= e($a['code'] . ' · ' . t('treasury_kind.' . $a['kind']) . ' · ' . $a['currency'] . ' · ' . $a['site_name']) ?><?= $a['number'] ? ' · ' . e($a['number']) : '' ?> · <?= e(t('treasury.opened_since', ['day' => format_date($a['opened_on']), 'amount' => format_currency((float) $a['opening_balance'], $a['currency'])])) ?></span>
                <span class="fx-pill fx-pill--<?= $a['is_active'] ? 'good' : 'neutral' ?>"><?= e($a['is_active'] ? t('treasury.status_active') : t('treasury.status_inactive')) ?></span>
                <?php if ($cash !== null && $cash['open_days'] !== null): ?>
                    <span class="fx-pill fx-pill--<?= $cash['open_days'] === 0 ? 'good' : ($cash['open_days'] > 3 ? 'bad' : 'warn') ?>"><?= e($cash['open_days'] === 0 ? t('treasury.status_closed', ['day' => format_date((string) $cash['last_closing'])]) : t('treasury.status_unclosed', ['n' => $cash['open_days']])) ?></span>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <div class="page-header__actions">
        <?php if ($canWrite): ?>
            <?php if ($others): ?><a class="btn" href="<?= e(url('/treasury/create', ['type' => 'transfer', 'account_id' => $id, 'back' => $back])) ?>"><i data-lucide="arrow-left-right"></i><?= e(t('treasury.new_transfer')) ?></a><?php endif; ?>
            <?php if (!$isCash): ?>
                <a class="btn cash-btn cash-btn--in" href="<?= e(url('/treasury/create', ['type' => 'in', 'account_id' => $id, 'back' => $back])) ?>"><i data-lucide="arrow-down-to-line"></i><?= e(t('treasury.new_in')) ?></a>
                <a class="btn cash-btn cash-btn--out" href="<?= e(url('/treasury/create', ['type' => 'out', 'account_id' => $id, 'back' => $back])) ?>"><i data-lucide="arrow-up-from-line"></i><?= e(t('treasury.new_out')) ?></a>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($isCash): ?><a class="btn btn--primary" href="<?= e(url('/treasury/closings', ['account_id' => $id])) ?>"><i data-lucide="banknote"></i><?= e(t('treasury.open_cashbook')) ?></a><?php endif; ?>
        <?php if ($canEdit): ?><button type="button" class="btn" data-dialog-open="dlg-edit" aria-label="<?= e(t('common.edit')) ?>" title="<?= e(t('common.edit')) ?>"><i data-lucide="pencil"></i></button><?php endif; ?>
    </div>
</div>

<div class="tr-grid td-grid treasury ac-top">
    <section class="card">
        <div class="card__head"><h2><?= e(t('treasury.this_month')) ?></h2><span class="muted"><?= e(t('treasury.n_movements', ['n' => (int) $m['count']])) ?></span></div>
        <div class="ac-balance">
            <span class="td-hero__label"><?= e(t('treasury.balance')) ?></span>
            <strong class="td-hero__value<?= (float) $a['balance'] <= 0 ? ' text-danger' : '' ?>"><?= e(format_currency((float) $a['balance'], $a['currency'])) ?></strong>
            <?php if ($a['currency'] !== 'USD'): ?><span class="td-account__today"><?= e(t('treasury.worth', ['amount' => format_money($a['balance_usd'])])) ?></span><?php endif; ?>
            <?php if ((float) $a['today_in'] || (float) $a['today_out']): ?>
                <span class="td-account__today"><?= e(t('treasury.today_short')) ?> <span class="text-success">+<?= e(format_currency((float) $a['today_in'], $a['currency'])) ?></span> <span class="text-danger">−<?= e(format_currency((float) $a['today_out'], $a['currency'])) ?></span></span>
            <?php endif; ?>
        </div>
        <div class="cash-flow ac-flow">
            <div><span><?= e(t('treasury.month_start')) ?></span><strong><?= e(format_currency((float) $m['opening'], $a['currency'])) ?></strong></div>
            <i data-lucide="plus" aria-hidden="true"></i>
            <div><span><?= e(t('treasury.kpi_in')) ?></span><strong class="text-success"><?= e(format_currency((float) $m['in'], $a['currency'])) ?></strong></div>
            <i data-lucide="minus" aria-hidden="true"></i>
            <div><span><?= e(t('treasury.kpi_out')) ?></span><strong class="text-danger"><?= e(format_currency((float) $m['out'], $a['currency'])) ?></strong></div>
        </div>
    </section>

    <section class="card">
        <div class="card__head"><h2><?= e(t('treasury.month_outs')) ?></h2></div>
        <?php if ($outs === []): ?>
            <p class="muted ac-pad"><?= e(t('treasury.nothing_period')) ?></p>
        <?php else: ?>
            <ul class="tr-bars ac-pad">
                <?php foreach ($outs as $cat => $v): ?>
                    <li>
                        <a class="tr-bars__label" href="<?= e(url('/treasury/journal', ['category' => $cat, 'account_id' => $id, 'from' => date('Y-m-01')])) ?>"><?= e(t('treasury_category.' . $cat)) ?></a>
                        <span class="tr-bars__value"><?= e(format_currency($v, $a['currency'])) ?></span>
                        <span class="tr-bars__track"><span class="tr-bars__fill tr-bars__fill--danger" style="width: <?= e(number_format(max(2, $v / $outMax * 100), 1, '.', '')) ?>%"></span></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
</div>

<?php if ($isCash): ?>
<div class="fx-tabs mv-tabs" role="tablist" data-tabs>
    <button type="button" role="tab" aria-selected="true" aria-controls="tab-moves"><i data-lucide="list" class="icon-inline"></i> <?= e(t('treasury.tab_movements', ['n' => (int) $a['movements']])) ?></button>
    <button type="button" role="tab" aria-selected="false" aria-controls="tab-closings"><i data-lucide="lock-keyhole" class="icon-inline"></i> <?= e(t('treasury.closings_history')) ?></button>
</div>
<?php endif; ?>

<div class="treasury" data-treasury data-movement-url="<?= e(url('/treasury/movements/{id}')) ?>" data-proof-url="<?= e(url('/treasury/movements/{id}/proof')) ?>"
     data-reservation-url="<?= e(url('/reservations/{id}')) ?>" data-can-manage="<?= $canManage ? '1' : '0' ?>" data-csrf="<?= e(csrf_token()) ?>">
    <section class="card" id="tab-moves" role="tabpanel">
        <?php if (!$isCash): ?><div class="card__head"><h2><?= e(t('treasury.tab_movements', ['n' => (int) $a['movements']])) ?></h2></div><?php endif; ?>
        <div class="mv-quick">
            <div class="mv-seg" role="group" aria-label="<?= e(t('treasury.direction')) ?>" data-quick-direction>
                <?php foreach (['' => t('common.all'), 'in' => t('treasury.direction_in'), 'out' => t('treasury.direction_out')] as $v => $label): ?>
                    <button type="button" data-value="<?= e($v) ?>" aria-pressed="<?= $v === '' ? 'true' : 'false' ?>"><?= e($label) ?></button>
                <?php endforeach; ?>
            </div>
            <div class="mv-chips" role="group" aria-label="<?= e(t('treasury.period_label')) ?>" data-quick-period>
                <?php foreach (['today' => t('treasury.p_today'), 'week' => t('treasury.p_week'), 'month' => t('treasury.p_month'), 'last_month' => t('treasury.p_last_month'), 'all' => t('treasury.p_all')] as $v => $label): ?>
                    <button type="button" class="mv-chip" data-value="<?= e($v) ?>"><?= e($label) ?></button>
                <?php endforeach; ?>
                <button type="button" class="mv-chip mv-chip--warn" data-quick-proof aria-pressed="false"><i data-lucide="paperclip"></i><?= e(t('treasury.proof_without')) ?></button>
            </div>
            <div class="mv-export"><?= $view->partial('partials/export_buttons', ['table' => 'treasury', 'exportTitle' => $a['name']]) ?></div>
        </div>
        <form class="filters" data-filters-for="treasury">
            <input type="hidden" name="account_id" value="<?= e($id) ?>">
            <input type="hidden" name="direction" value="" data-filter>
            <input type="hidden" name="proof" value="" data-filter>
            <div class="field"><label for="ac-from"><?= e(t('common.from')) ?></label><input id="ac-from" type="date" name="from" class="input" max="<?= e(date('Y-m-d')) ?>" data-filter></div>
            <div class="field"><label for="ac-to"><?= e(t('common.to')) ?></label><input id="ac-to" type="date" name="to" class="input" max="<?= e(date('Y-m-d')) ?>" data-filter></div>
        </form>
        <div class="mv-totals" data-report-totals="treasury">
            <div><span><?= e(t('treasury.kpi_in')) ?></span><strong class="text-success" data-report-total="in">—</strong></div>
            <i data-lucide="minus" aria-hidden="true"></i>
            <div><span><?= e(t('treasury.kpi_out')) ?></span><strong class="text-danger" data-report-total="out">—</strong></div>
            <i data-lucide="equal" aria-hidden="true"></i>
            <div class="mv-totals__key"><span><?= e(t('treasury.kpi_net')) ?></span><strong data-report-total="net">—</strong></div>
            <div class="mv-totals__count"><strong data-report-total="count">—</strong> <span><?= e(t('treasury.kpi_count_short')) ?></span></div>
        </div>
        <div class="table-wrap"><table class="display" data-table="treasury" data-source="<?= e(url('/treasury/data')) ?>" data-row-link="<?= e(url('/treasury/movements/{id}')) ?>" data-row-modal></table></div>
    </section>
    <?php if ($isCash): ?>
    <section class="card" id="tab-closings" role="tabpanel" hidden>
        <form class="filters" data-filters-for="cash_closings"><input type="hidden" name="account_id" value="<?= e($id) ?>">
            <div class="field"><label for="ac-gap"><?= e(t('treasury.difference')) ?></label>
                <select id="ac-gap" name="gap" class="input" data-filter><option value=""><?= e(t('common.all')) ?></option><option value="yes"><?= e(t('treasury.with_gap')) ?></option></select></div>
        </form>
        <div class="table-wrap"><table class="display" data-table="cash_closings" data-source="<?= e(url('/treasury/closings/data')) ?>"></table></div>
    </section>
    <?php endif; ?>
</div>

<?php if ($canEdit): ?>
<dialog class="fx-dialog" id="dlg-edit"<?= $editing ? ' data-open-on-load' : '' ?>>
    <div class="fx-dialog__head"><h2><?= e(t('treasury.edit_account')) ?></h2><button type="button" class="btn btn--sm" data-dialog-close aria-label="<?= e(t('common.cancel')) ?>"><i data-lucide="x"></i></button></div>
    <form method="post" action="<?= e(url('/treasury/accounts/' . $id)) ?>" autocomplete="off">
        <?= csrf_field() ?>
        <input type="hidden" name="_form" value="edit">
        <div class="form-grid">
            <?= $view->partial('partials/field', ['name' => 'code', 'labelKey' => 'treasury.account_code', 'required' => true, 'value' => $editing ? old('code') : $a['code'], 'attrs' => ['maxlength' => 10]]) ?>
            <?= $view->partial('partials/field', ['name' => 'name', 'labelKey' => 'fields.name', 'required' => true, 'value' => $editing ? old('name') : $a['name'], 'attrs' => ['maxlength' => 80]]) ?>
            <?= $view->partial('partials/field', ['name' => 'number', 'labelKey' => 'treasury.account_number', 'class' => 'span-2', 'value' => $editing ? old('number') : $a['number'], 'attrs' => ['maxlength' => 60]]) ?>
            <div class="field">
                <input type="hidden" name="is_active" value="0">
                <label class="check"><input type="checkbox" name="is_active" value="1"<?= ($editing ? old('is_active') : $a['is_active']) ? ' checked' : '' ?>> <?= e(t('fields.is_active')) ?></label>
                <?php if ($err = field_error('is_active')): ?><span class="error"><?= e($err) ?></span><?php endif; ?>
            </div>
        </div>
        <p class="hint"><?= e(t('treasury.accounts_intro')) ?></p>
        <div class="form-actions">
            <button type="button" class="btn" data-dialog-close><?= e(t('common.cancel')) ?></button>
            <button type="submit" class="btn btn--primary"><i data-lucide="save"></i><?= e(t('common.save')) ?></button>
        </div>
    </form>
</dialog>
<?php endif; ?>
