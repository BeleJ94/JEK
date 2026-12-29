<?php
/**
 * Saisie d'un mouvement de trésorerie (TreasuryController::create) : recette, dépense ou virement entre deux comptes.
 * Le solde du compte choisi s'affiche sous la liste (treasury.js) ; une sortie ne peut pas rendre un compte négatif.
 *
 * @var string $day date proposée  @var ?string $back page de retour
 * @var string $type in|out|transfer  @var ?list<array> $sales ventes à encaisser (recette)  @var bool $canReserve  @var ?string $presetCategory  @var list<array> $accounts comptes actifs des sites affichés  @var list<array> $targets comptes de tous les sites (virement)  @var list<array> $suppliers  @var int|null $accountId
 */
use App\Domain\Treasury;

$view->share('pageScripts', ['js/smart-select.js', 'js/currency.js', 'js/treasury.js']);
$f = static fn (string $name, string $labelKey, string $type = 'text', array $extra = []) => $view->partial('partials/field', [
    'name' => $name, 'labelKey' => $labelKey, 'type' => $type, 'value' => old($name, $extra['value'] ?? null),
] + $extra);
$accountOptions = ['' => t('treasury.choose_account')];
foreach ($accounts as $a) {
    $accountOptions[$a['id']] = $a['name'] . ' — ' . format_currency((float) $a['balance'], $a['currency']);
}
// Destination d'un virement : comptes de tous les sites, groupés par site s'il y en a plusieurs.
$targetOptions = ['' => t('treasury.choose_account')];
if (count(array_unique(array_column($targets, 'site_id'))) > 1) {
    foreach ($targets as $a) {
        $targetOptions[$a['site_name']][$a['id']] = account_label($a);
    }
} else {
    foreach ($targets as $a) {
        $targetOptions[$a['id']] = account_label($a);
    }
}
$currencies = array_column($accounts, 'currency', 'id') + array_column($targets, 'currency', 'id');
$balances = array_column(array_map(static fn (array $a): array => [$a['id'], (float) $a['balance']], $accounts), 1, 0);
$names = ['in' => t('treasury.new_in'), 'out' => t('treasury.new_out'), 'transfer' => t('treasury.new_transfer')];
$icons = ['in' => 'arrow-down-to-line', 'out' => 'arrow-up-from-line', 'transfer' => 'arrow-left-right'];
$intro = ['in' => 'treasury.form_in_intro', 'out' => 'treasury.form_out_intro', 'transfer' => 'treasury.form_transfer_intro'][$type];
$supplierOptions = ['' => '—'];
foreach ($suppliers as $s) {
    $supplierOptions[$s['id']] = $s['name'];
}
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon page-title__icon--<?= e($type) ?>"><i data-lucide="<?= e($icons[$type]) ?>"></i></span>
        <div>
            <h1><?= e($title) ?></h1>
            <div class="page-title__meta"><span><?= e(t($intro)) ?></span></div>
        </div>
    </div>
    <div class="page-header__actions tr-switch" role="group">
        <?php foreach ($canTransfer ? ['in', 'out', 'transfer'] : ['in', 'out'] as $other): ?>
            <a class="btn btn--sm" href="<?= e(url('/treasury/create', ['type' => $other, 'account_id' => $accountId, 'back' => $back])) ?>" aria-pressed="<?= $other === $type ? 'true' : 'false' ?>"><i data-lucide="<?= e($icons[$other]) ?>"></i><?= e($names[$other]) ?></a>
        <?php endforeach; ?>
    </div>
</div>

<?php if ($accounts === []): ?>
    <div class="alert alert--warning"><i data-lucide="triangle-alert"></i><div><?= e(t('treasury.no_account')) ?></div></div>
<?php else: ?>
<form method="post" action="<?= e(url('/treasury')) ?>" class="card form" autocomplete="off" data-treasury-form data-balances="<?= e(json_encode($balances)) ?>" data-fx-accounts="<?= e(json_encode($currencies)) ?>"<?= $type === 'transfer' ? ' data-fx-transfer' : '' ?>>
    <?= csrf_field() ?>
    <?= $view->partial('partials/fx_rates', ['rates' => $rates]) ?>
    <input type="hidden" name="type" value="<?= e($type) ?>">
    <?php if ($back): ?><input type="hidden" name="back" value="<?= e($back) ?>"><?php endif; ?>
    <div class="form-grid">
        <?= $f('moved_on', 'treasury.moved_on', 'date', ['required' => true, 'value' => $day, 'attrs' => ['max' => date('Y-m-d')]]) ?>
        <?= $f('amount', 'treasury.amount', 'number', ['required' => true, 'value' => $presetAmount ?? null, 'attrs' => ['min' => '0.01', 'step' => '0.01', 'inputmode' => 'decimal', 'autofocus' => 'autofocus', 'data-fx-amount' => '']]) ?>
        <?= $f('account_id', $type === 'transfer' ? 'treasury.from_account' : 'treasury.account', 'select', [
            'required' => true, 'options' => $accountOptions, 'value' => $accountId,
            'hint' => ' ', 'attrs' => ['data-balance-for' => $type === 'in' ? 'in' : 'out'],
        ]) ?>
        <?php if ($type === 'transfer'): ?>
            <?= $f('to_account_id', 'treasury.to_account', 'select', ['required' => true, 'options' => $targetOptions, 'value' => $toAccountId ?? null, 'hint' => count($targetOptions) > count($accountOptions) || count(array_filter($targetOptions, 'is_array')) ? t('treasury.to_other_site_hint') : null]) ?>
            <?= $view->partial('treasury/received_field', ['value' => old('received')]) ?>
            <?= $f('label', 'treasury.label', 'text', ['class' => 'span-2', 'value' => $presetLabel ?? null, 'attrs' => ['maxlength' => 160, 'placeholder' => t('treasury.transfer_placeholder')]]) ?>
        <?php else: ?>
            <?php
            $categories = ['' => t('treasury.choose_category')];
            if ($sales !== null) {
                $categories[Treasury::SALE] = t('treasury_category.sale');
            }
            foreach (Treasury::CATEGORIES[$type] as $c) {
                $categories[$c] = t('treasury_category.' . $c);
            }
            ?>
            <?= $f('category', 'treasury.category', 'select', ['required' => true, 'options' => $categories, 'value' => isset($categories[$presetCategory ?? '']) ? $presetCategory : null]) ?>
            <?php if ($sales !== null): /* Vente : on encaisse une réservation ; js/treasury.js montre ce bloc et masque libellé et payeur. */ ?>
            <div class="span-2 tr-sale" data-tr-sale hidden>
                <?php if ($sales === []): ?>
                    <p class="empty"><?= e(t('treasury.sale_none')) ?></p>
                <?php else: ?>
                <div class="field">
                    <label for="tr-sale" class="required"><?= e(t('treasury.sale_which')) ?></label>
                    <select id="tr-sale" name="reservation_id" class="input" required disabled data-smart data-smart-placeholder="<?= e(t('treasury.sale_search')) ?>" data-smart-empty="<?= e(t('treasury.sale_no_match')) ?>">
                        <option value=""></option>
                        <?php foreach ($sales as $s): ?>
                            <option value="<?= e($s['id']) ?>" data-due="<?= e(number_format((float) $s['balance'], 2, '.', '')) ?>" data-account="<?= e($s['collect_account_id'] ?? '') ?>" data-hint="<?= e(implode(' · ', array_filter([t('treasury.sale_due', ['amount' => format_money($s['balance'])]), $s['warehouse_name'], $s['customer_phone']]))) ?>"<?= (string) old('reservation_id') === (string) $s['id'] ? ' selected' : '' ?>><?= e(implode(' · ', array_filter([$s['customer_name'], $s['reference'], $s['invoice_reference']]))) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if (field_error('reservation_id')): ?><span class="error"><?= e(field_error('reservation_id')) ?></span><?php endif; ?>
                </div>
                <?= $view->partial('partials/fx_simulation', ['states' => array_combine(\App\Domain\Currency::codes(), array_map(static fn (string $c): string => $c === \App\Domain\Currency::REFERENCE || $rates->rate($c, $day) !== null ? 'ok' : 'no_rate', \App\Domain\Currency::codes())), 'rates' => $rates, 'due' => 0.0, 'day' => $day, 'selected' => 'USD', 'choice' => false]) ?>
                <span class="hint" data-fx-hint hidden></span>
                <?php endif; ?>
                <p class="hint"><?= e(t('treasury.sale_hint')) ?><?php if ($canReserve): ?> <a href="<?= e(url('/reservations/create')) ?>"><?= e(t('treasury.sale_new')) ?></a><?php endif; ?></p>
            </div>
            <?php endif; ?>
            <?= $f('label', 'treasury.label', 'text', ['required' => true, 'attrs' => ['maxlength' => 160, 'placeholder' => ($type === 'in' ? t('treasury.label_placeholder_in') : t('treasury.label_placeholder_out'))]]) ?>
            <?= $f('counterpart', $type === 'in' ? 'treasury.payer' : 'treasury.payee', 'text', ['attrs' => ['maxlength' => 120]]) ?>
            <?php if ($type === 'out' && $suppliers !== []): ?>
                <?= $f('supplier_id', 'fields.supplier_id', 'select', ['options' => $supplierOptions, 'hint' => t('treasury.supplier_hint'), 'attrs' => ['data-supplier-for' => 'supplier_purchase']]) ?>
            <?php endif; ?>
        <?php endif; ?>
        <?= $f('document', 'treasury.document', 'text', ['attrs' => ['maxlength' => 60, 'placeholder' => t('treasury.document_placeholder')]]) ?>
    </div>
    <?php if ($type === 'out'): ?>
        <p class="hint"><i data-lucide="paperclip"></i> <?= e(t('treasury.proof_later', ['days' => Treasury::PROOF_GRACE_DAYS])) ?></p>
    <?php endif; ?>
    <div class="form-actions">
        <a class="btn" href="<?= e(url($back ?? '/treasury/journal')) ?>"><?= e(t('common.cancel')) ?></a>
        <button type="submit" class="btn btn--primary"><i data-lucide="save"></i><?= e(t('common.save')) ?></button>
    </div>
</form>
<?php endif; ?>
