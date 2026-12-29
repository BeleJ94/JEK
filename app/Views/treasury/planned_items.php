<?php
/**
 * Échéances à régler (tableau de bord de la trésorerie) : liste des sorties et entrées prévues, et fenêtres
 * « Prévoir » et « Régler ». Régler écrit le mouvement réel ; une échéance mensuelle se renouvelle.
 *
 * @var list<array> $items échéances ouvertes  @var list<array> $accounts comptes actifs  @var \App\Domain\RateTable $rates  @var bool $canManage
 */
use App\Domain\Treasury;

$today = date('Y-m-d');
$adding = old('_form') === 'plan';
$accountOptions = ['' => t('treasury.account_later')];
foreach ($accounts as $a) {
    $accountOptions[$a['id']] = account_label($a);
}
$currencyOptions = ['USD' => t('currency.USD')];
foreach ($rates->codes() as $code) {
    $currencyOptions[$code] = t('currency.' . $code);
}
$currencies = json_encode(array_column($accounts, 'currency', 'id'));
$catOptions = static function (string $direction): array {
    $o = ['' => t('treasury.choose_category')];
    foreach (Treasury::CATEGORIES[$direction] as $c) {
        $o[$c] = t('treasury_category.' . $c);
    }

    return $o;
};
?>
    <?php if ($items === []): ?>
        <p class="muted"><?= e(t('treasury.planned_none')) ?></p>
    <?php else: ?>
    <div class="table-wrap">
        <table class="table">
            <thead><tr>
                <th><?= e(t('treasury.due_on')) ?></th><th><?= e(t('treasury.category')) ?></th><th><?= e(t('treasury.label')) ?></th><th><?= e(t('treasury.account')) ?></th>
                <th class="dt-right"><?= e(t('treasury.amount')) ?></th><th><?= e(t('fields.status')) ?></th><th></th>
            </tr></thead>
            <tbody>
            <?php foreach ($items as $i): $isOut = $i['direction'] === 'out'; $isLate = $i['movement_id'] === null && $i['due_on'] < $today; ?>
                <tr>
                    <td class="nowrap"><strong><?= e(format_date((string) $i['due_on'])) ?></strong><?php if ($i['recurrence'] === 'monthly'): ?><span class="cell-id__sub"><i data-lucide="repeat" class="icon-inline"></i> <?= e(t('treasury.monthly')) ?></span><?php endif; ?></td>
                    <td><?= e(t('treasury_category.' . $i['category'])) ?></td>
                    <td><?= e($i['label']) ?><?php if ($i['counterpart']): ?><span class="cell-id__sub"><?= e($i['counterpart']) ?></span><?php endif; ?></td>
                    <td><?= e($i['account_name'] ?: '—') ?></td>
                    <td class="dt-right nowrap"><strong class="<?= $isOut ? 'text-danger' : 'text-success' ?>"><?= $isOut ? '−' : '+' ?><?= e(format_currency((float) $i['amount'], $i['currency'])) ?></strong></td>
                    <td>
                        <?php if ($i['movement_id'] !== null): ?><span class="fx-pill fx-pill--good"><?= e(t('treasury.settled_on', ['day' => format_date((string) $i['settled_on']), 'ref' => $i['movement_reference']])) ?></span>
                        <?php elseif ($isLate): ?><span class="fx-pill fx-pill--bad"><?= e(t('treasury.st_late')) ?></span>
                        <?php elseif ($i['due_on'] <= date('Y-m-d', strtotime('+7 days'))): ?><span class="fx-pill fx-pill--warn"><?= e(t('treasury.st_soon')) ?></span>
                        <?php else: ?><span class="fx-pill fx-pill--neutral"><?= e(t('treasury.st_planned')) ?></span><?php endif; ?>
                    </td>
                    <td class="dt-right nowrap">
                        <?php if ($canManage && $i['movement_id'] === null): ?>
                            <button type="button" class="btn btn--sm btn--primary" data-settle='<?= e(json_encode(['url' => url('/treasury/planned/' . $i['id'] . '/settle'), 'label' => $i['label'], 'amount' => (float) $i['amount'], 'currency' => $i['currency'], 'account_id' => $i['account_id'], 'direction' => $i['direction']])) ?>'><i data-lucide="check"></i><?= e(t('treasury.settle')) ?></button>
                            <form method="post" action="<?= e(url('/treasury/planned/' . $i['id'] . '/delete')) ?>" class="inline-form" data-confirm="<?= e(t('treasury.plan_delete_confirm')) ?>">
                                <?= csrf_field() ?><button type="submit" class="btn btn--sm" aria-label="<?= e(t('treasury.plan_delete')) ?>"><i data-lucide="trash-2"></i></button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
<?php if ($canManage && ($dialogs ?? true)): ?>
<dialog class="fx-dialog" id="dlg-plan"<?= $adding ? ' data-open-on-load' : '' ?>>
    <div class="fx-dialog__head"><h2><?= e(t('treasury.plan_add')) ?></h2><button type="button" class="btn btn--sm" data-dialog-close aria-label="<?= e(t('common.cancel')) ?>"><i data-lucide="x"></i></button></div>
    <form method="post" action="<?= e(url('/treasury/planned')) ?>" autocomplete="off" data-plan-form data-fx-plan data-fx-accounts="<?= e($currencies) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="_form" value="plan">
        <div class="form-grid">
            <?= $view->partial('partials/field', ['name' => 'direction', 'labelKey' => 'treasury.direction', 'type' => 'select', 'required' => true, 'value' => $adding ? old('direction') : 'out',
                'options' => ['out' => t('treasury.direction_out'), 'in' => t('treasury.direction_in')], 'attrs' => ['data-plan-direction' => '1']]) ?>
            <div class="field" data-plan-categories>
                <label for="f-category" class="required"><?= e(t('treasury.category')) ?></label>
                <select id="f-category" name="category" class="input" required>
                    <?php foreach (['out', 'in'] as $dir): ?>
                        <optgroup label="<?= e($dir === 'out' ? t('treasury.direction_out') : t('treasury.direction_in')) ?>" data-direction="<?= e($dir) ?>">
                            <?php foreach (array_slice($catOptions($dir), 1, null, true) as $value => $label): ?>
                                <option value="<?= e($value) ?>"<?= $adding && old('category') === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?>
                </select>
                <?php if ($err = field_error('category')): ?><span class="error"><?= e($err) ?></span><?php endif; ?>
            </div>
            <?= $view->partial('partials/field', ['name' => 'label', 'labelKey' => 'treasury.label', 'required' => true, 'class' => 'span-2', 'value' => $adding ? old('label') : '', 'attrs' => ['maxlength' => 160, 'placeholder' => t('treasury.plan_placeholder')]]) ?>
            <?= $view->partial('partials/field', ['name' => 'amount', 'labelKey' => 'treasury.amount', 'type' => 'number', 'required' => true, 'value' => $adding ? old('amount') : '', 'attrs' => ['min' => '0.01', 'step' => '0.01']]) ?>
            <?php if (count($currencyOptions) > 1): ?><?= $view->partial('partials/field', ['name' => 'currency', 'labelKey' => 'fields.currency', 'type' => 'select', 'options' => $currencyOptions, 'value' => $adding ? old('currency') : 'USD']) ?><?php endif; ?>
            <?= $view->partial('partials/field', ['name' => 'due_on', 'labelKey' => 'treasury.due_on', 'type' => 'date', 'required' => true, 'value' => $adding ? old('due_on') : $today]) ?>
            <?= $view->partial('partials/field', ['name' => 'account_id', 'labelKey' => 'treasury.account', 'type' => 'select', 'options' => $accountOptions, 'value' => $adding ? old('account_id') : '']) ?>
            <?php if (count($siteChoices = $siteScope->choices()) > 1): ?>
            <?= $view->partial('partials/field', ['name' => 'site_id', 'labelKey' => 'fields.site_id', 'type' => 'select', 'hint' => t('treasury.plan_site_hint'),
                'value' => $adding ? old('site_id') : $siteScope->defaultSiteId(), 'options' => array_column($siteChoices, 'name', 'id')]) ?>
            <?php endif; ?>
            <?= $view->partial('partials/field', ['name' => 'recurrence', 'labelKey' => 'treasury.recurrence', 'type' => 'select', 'value' => $adding ? old('recurrence') : 'none',
                'options' => ['none' => t('treasury.once'), 'monthly' => t('treasury.monthly')]]) ?>
            <?= $view->partial('partials/field', ['name' => 'counterpart', 'labelKey' => 'treasury.counterpart', 'class' => 'span-2', 'value' => $adding ? old('counterpart') : '', 'attrs' => ['maxlength' => 120]]) ?>
        </div>
        <div class="form-actions">
            <button type="button" class="btn" data-dialog-close><?= e(t('common.cancel')) ?></button>
            <button type="submit" class="btn btn--primary"><i data-lucide="save"></i><?= e(t('common.save')) ?></button>
        </div>
    </form>
</dialog>

<dialog class="fx-dialog" id="dlg-settle"<?= old('_form') === 'settle' ? ' data-open-on-load' : '' ?>>
    <div class="fx-dialog__head"><h2 data-settle-title><?= e(t('treasury.settle')) ?></h2><button type="button" class="btn btn--sm" data-dialog-close aria-label="<?= e(t('common.cancel')) ?>"><i data-lucide="x"></i></button></div>
    <?php $settleAction = (string) old('_action', ''); $settleAction = str_starts_with($settleAction, url('/treasury/planned/')) ? $settleAction : ''; ?>
    <form method="post" action="<?= e($settleAction) ?>" autocomplete="off" data-settle-form data-fx-accounts="<?= e($currencies) ?>">
        <?= csrf_field() ?>
        <?= $view->partial('partials/fx_rates', ['rates' => $rates]) ?>
        <input type="hidden" name="_form" value="settle">
        <input type="hidden" name="_action" value="<?= e($settleAction) ?>" data-settle-action>
        <div class="form-grid">
            <?= $view->partial('partials/field', ['name' => 'account_id', 'labelKey' => 'treasury.account', 'type' => 'select', 'required' => true, 'options' => ['' => t('treasury.choose_account')] + array_slice($accountOptions, 1, null, true), 'value' => old('account_id')]) ?>
            <?= $view->partial('partials/field', ['name' => 'amount', 'labelKey' => 'treasury.amount', 'type' => 'number', 'required' => true, 'value' => old('amount'), 'attrs' => ['min' => '0.01', 'step' => '0.01']]) ?>
            <?= $view->partial('partials/field', ['name' => 'moved_on', 'labelKey' => 'treasury.moved_on', 'type' => 'date', 'required' => true, 'value' => old('moved_on', $today), 'attrs' => ['max' => $today]]) ?>
            <?= $view->partial('partials/field', ['name' => 'document', 'labelKey' => 'treasury.document', 'value' => old('document'), 'attrs' => ['maxlength' => 60]]) ?>
        </div>
        <p class="hint"><?= e(t('treasury.settle_hint')) ?></p>
        <div class="form-actions">
            <button type="button" class="btn" data-dialog-close><?= e(t('common.cancel')) ?></button>
            <button type="submit" class="btn btn--primary"><i data-lucide="check"></i><?= e(t('treasury.settle')) ?></button>
        </div>
    </form>
</dialog>
<?php endif; ?>
