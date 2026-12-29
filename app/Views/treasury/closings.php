<?php
/**
 * Caisse du jour (TreasuryController::closings) : un parcours en trois temps sur une seule page.
 *   1. En-tête : caisse, journée (‹ date › Aujourd'hui), statut et soldes du jour ; une consigne dit quoi faire.
 *   2. Écritures : Encaissement, Décaissement, Verser (vers un autre compte) en fenêtre, sans quitter la page.
 *   3. Clôture (à droite) : montant compté saisi directement ou compté par billets ; écart en direct ; notes si écart.
 * L'historique des clôtures est replié en bas de page.
 *
 * @var list<array> $accounts caisses actives  @var list<array> $targets autres comptes actifs  @var array|null $account  @var bool $canManage
 * @var string $day  @var ?string $lastClosing  @var array $book {opening, in, out, expected, movements}  @var ?array $closing  @var ?array $status
 */
use App\Domain\Treasury;

$view->share('pageScripts', ['js/currency.js', 'js/treasury.js']);
$today = date('Y-m-d');
if ($account === null): ?>
<div class="page-header"><div class="page-title"><span class="page-title__icon"><i data-lucide="banknote"></i></span><div><h1><?= e(t('treasury.closings')) ?></h1></div></div></div>
<div class="alert alert--info"><i data-lucide="info"></i><div><?= e(t('treasury.no_cash_account')) ?></div></div>
<?php return; endif;

$id = (int) $account['id'];
$closed = $closing !== null;
$locked = !$closed && $lastClosing !== null && $day <= $lastClosing;
$canClose = $canManage && !$closed && !$locked && $day >= (string) $account['opened_on'];
$canWrite = $canManage && !$closed && !$locked;
$prev = date('Y-m-d', strtotime("$day -1 day"));
$next = date('Y-m-d', strtotime("$day +1 day"));
$here = '/treasury/closings?' . http_build_query(['account_id' => $id, 'day' => $day]);
$dialog = old('_dialog');
$expected = (float) $book['expected'];
$counts = $closed ? $closing['denominations'] : (array) old('denominations', []);
$hasCount = array_filter($counts, static fn ($n): bool => (int) $n > 0) !== [];
if ($closed) {
    $hint = ['good', 'check-circle-2', t('treasury.hint_closed')];
} elseif ($locked) {
    $hint = ['neutral', 'lock', t('treasury.locked_help', ['day' => format_date((string) $lastClosing)])];
} elseif (!$canManage) {
    $hint = ['neutral', 'eye', t('treasury.count_readonly')];
} elseif ($day < $today) {
    $hint = ['warn', 'alarm-clock', t('treasury.hint_late', ['day' => format_date($day)])];
} else {
    $hint = ['info', 'info', t('treasury.hint_open')];
}
// Tout se lit et se compte dans la monnaie de la caisse.
$currency = (string) $account['currency'];
$money = static fn (float $v): string => format_currency($v, $currency);
$noteCurrency = $currency === \App\Domain\Currency::REFERENCE ? currency_code() : $currency;
$step = \App\Domain\Currency::decimals($currency) === 0 ? '1' : '0.01';
?>
<div class="fx-head cash-head" data-cashbook data-book="<?= e(json_encode(['account' => account_label($account), 'currency' => $currency, 'day' => $day] + $book)) ?>" data-expected="<?= e($expected) ?>">
    <div class="fx-head__top">
        <span class="page-title__icon"><i data-lucide="banknote"></i></span>
        <div>
            <h1 class="fx-head__title"><?= e(account_label($account)) ?></h1>
            <div class="fx-head__meta">
                <span><?= e(ucfirst(format_date($day))) ?></span>
                <?php if ($closed): ?>
                    <span class="fx-pill fx-pill--good"><i data-lucide="lock"></i><?= e(t('treasury.day_closed', ['ref' => $closing['reference']])) ?></span>
                <?php elseif ($locked): ?>
                    <span class="fx-pill fx-pill--neutral"><i data-lucide="lock"></i><?= e(t('treasury.day_locked')) ?></span>
                <?php else: ?>
                    <span class="fx-pill fx-pill--warn"><?= e(t('treasury.day_open')) ?></span>
                <?php endif; ?>
            </div>
        </div>
        <form class="fx-head__actions" method="get" action="<?= e(url('/treasury/closings')) ?>">
            <?php if (count($accounts) > 1): ?>
                <select name="account_id" class="input input--sm" data-autosubmit aria-label="<?= e(t('treasury.account')) ?>">
                    <?php foreach ($accounts as $a): ?><option value="<?= e($a['id']) ?>"<?= (int) $a['id'] === $id ? ' selected' : '' ?>><?= e(account_label($a)) ?></option><?php endforeach; ?>
                </select>
            <?php else: ?><input type="hidden" name="account_id" value="<?= e($id) ?>"><?php endif; ?>
            <span class="fx-nav">
                <a class="btn btn--sm" href="<?= e(url('/treasury/closings', ['account_id' => $id, 'day' => $prev])) ?>" aria-label="<?= e(t('treasury.prev_day')) ?>"><i data-lucide="chevron-left"></i></a>
                <input type="date" name="day" class="input input--sm" value="<?= e($day) ?>" max="<?= e($today) ?>" data-autosubmit aria-label="<?= e(t('treasury.closed_day')) ?>">
                <?php if ($day < $today): ?><a class="btn btn--sm" href="<?= e(url('/treasury/closings', ['account_id' => $id, 'day' => $next])) ?>" aria-label="<?= e(t('treasury.next_day')) ?>"><i data-lucide="chevron-right"></i></a>
                <a class="btn btn--sm" href="<?= e(url('/treasury/closings', ['account_id' => $id, 'day' => $today])) ?>"><?= e(t('treasury.go_today')) ?></a><?php endif; ?>
            </span>
        </form>
    </div>
    <div class="cash-flow">
        <div><span><?= e(t('treasury.opening')) ?></span><strong><?= e($money((float) $book['opening'])) ?></strong></div>
        <i data-lucide="plus" aria-hidden="true"></i>
        <div><span><?= e(t('treasury.kpi_in')) ?></span><strong class="text-success"><?= e($money((float) $book['in'])) ?></strong></div>
        <i data-lucide="minus" aria-hidden="true"></i>
        <div><span><?= e(t('treasury.kpi_out')) ?></span><strong class="text-danger"><?= e($money((float) $book['out'])) ?></strong></div>
        <i data-lucide="equal" aria-hidden="true"></i>
        <div class="cash-flow__key"><span><?= e(t('treasury.expected')) ?></span><strong><?= e($money($expected)) ?></strong></div>
    </div>
</div>

<div class="cash-hint cash-hint--<?= e($hint[0]) ?>"><i data-lucide="<?= e($hint[1]) ?>"></i><span><?= e($hint[2]) ?></span></div>

<div class="fx-split">
    <section class="card">
        <div class="card__head">
            <h2><?= e(t('treasury.tab_entries', ['n' => count($book['movements'])])) ?></h2>
            <div class="page-header__actions">
                <?php if ($canWrite): ?>
                    <button type="button" class="btn btn--sm cash-btn cash-btn--in" data-dialog-open="dlg-in"><i data-lucide="arrow-down-to-line"></i><?= e(t('treasury.add_in')) ?></button>
                    <button type="button" class="btn btn--sm cash-btn cash-btn--out" data-dialog-open="dlg-out"><i data-lucide="arrow-up-from-line"></i><?= e(t('treasury.add_out')) ?></button>
                    <?php if ($targets !== []): ?><button type="button" class="btn btn--sm" data-dialog-open="dlg-transfer"><i data-lucide="arrow-left-right"></i><?= e(t('treasury.add_transfer')) ?></button><?php endif; ?>
                <?php endif; ?>
                <button type="button" class="btn btn--sm" data-daybook-print aria-label="<?= e(t('treasury.daybook_print')) ?>" title="<?= e(t('treasury.daybook_print')) ?>"><i data-lucide="printer"></i></button>
            </div>
        </div>
        <?php if ($book['movements'] === []): ?>
            <div class="cash-empty"><i data-lucide="inbox"></i><p><?= e(t('treasury.no_movement_day')) ?></p></div>
        <?php else: ?>
        <div class="table-wrap">
            <table class="table cash-table">
                <tbody>
                <?php foreach ($book['movements'] as $m): $amount = (float) $m['amount']; $who = $m['counterpart'] ?: ($m['supplier_name'] ?: ($m['linked_account'] ?: '')); ?>
                    <tr>
                        <td><strong><?= e($m['label'] ?: t('treasury_category.' . $m['category'])) ?></strong>
                            <span class="cell-id__sub"><?= e(t('treasury_category.' . $m['category'])) ?><?= $who !== '' ? ' · ' . e($who) : '' ?> · <?= e($m['reference']) ?></span></td>
                        <td class="nowrap">
                            <?php if (!$closed && $m['type'] === 'out' && !(int) $m['has_proof']): ?><span class="fx-pill fx-pill--warn" title="<?= e(t('treasury.st_no_proof')) ?>"><i data-lucide="paperclip"></i><?= e(t('treasury.st_no_proof')) ?></span><?php endif; ?>
                        </td>
                        <td class="dt-right nowrap"><strong class="<?= $amount >= 0 ? 'text-success' : 'text-danger' ?>"><?= $amount >= 0 ? '+' : '−' ?><?= e($money(abs($amount))) ?></strong></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="hint"><a href="<?= e(url('/treasury/journal', ['from' => $day, 'to' => $day, 'account_id' => $id])) ?>"><?= e(t('treasury.see_in_movements')) ?></a></p>
        <?php endif; ?>
    </section>

    <aside class="fx-side">
        <section class="card cash-close">
            <div class="card__head"><h2><i data-lucide="lock-keyhole" class="icon-inline"></i> <?= e(t('treasury.close_title')) ?></h2></div>
            <?php if ($closed): $diff = (float) $closing['difference']; ?>
                <div class="tr-sum"><span><?= e(t('treasury.expected')) ?></span><strong><?= e($money((float) $closing['expected'])) ?></strong></div>
                <div class="tr-sum"><span><?= e(t('treasury.counted')) ?></span><strong><?= e($money((float) $closing['counted'])) ?></strong></div>
                <div class="tr-sum tr-sum--<?= $diff === 0.0 ? 'good' : 'bad' ?>"><span><?= e(t('treasury.difference')) ?></span><strong><?= e($diff === 0.0 ? t('treasury.no_gap') : ($diff > 0 ? '+' : '−') . $money(abs($diff))) ?></strong></div>
                <?php if ($hasCount): ?>
                <details class="cash-notes-box">
                    <summary><?= e(t('treasury.count_detail')) ?></summary>
                    <div class="tr-notes">
                        <?php foreach ($counts as $value => $n): if (!(int) $n) { continue; } ?>
                            <label><?= e(format_number((float) $value, (float) $value < 1 ? 2 : 0)) ?></label><span>× <?= e(format_number((int) $n)) ?></span><output><?= e($money((float) $value * (int) $n)) ?></output>
                        <?php endforeach; ?>
                    </div>
                </details>
                <?php endif; ?>
                <p class="hint"><?= e(t('treasury.closed_by', ['user' => $closing['user_name'] ?: '—', 'date' => format_date((string) $closing['created_at'], true)])) ?><?= $closing['notes'] ? ' · ' . e($closing['notes']) : '' ?></p>
            <?php elseif ($canClose): ?>
                <form method="post" action="<?= e(url('/treasury/closings')) ?>" autocomplete="off" data-count-form>
                    <?= csrf_field() ?>
                    <input type="hidden" name="account_id" value="<?= e($id) ?>">
                    <input type="hidden" name="closed_on" value="<?= e($day) ?>">
                    <div class="cash-close__body">
                        <div class="tr-sum"><span><?= e(t('treasury.expected')) ?></span><strong><?= e($money($expected)) ?></strong></div>
                        <label for="cl-counted" class="cash-close__label"><?= e(t('treasury.counted_question')) ?></label>
                        <input id="cl-counted" type="number" name="counted" min="0" step="<?= e($step) ?>" inputmode="decimal" class="input cash-close__amount" value="<?= e(old('counted')) ?>" placeholder="0" data-count-amount<?= $hasCount ? ' readonly' : '' ?>>
                        <details class="cash-notes-box" data-count-notes-box<?= $hasCount ? ' open' : '' ?>>
                            <summary><?= e(t('treasury.count_by_notes')) ?> <small class="muted">(<?= e($noteCurrency) ?>)</small></summary>
                            <div class="tr-notes">
                                <?php foreach (Treasury::denominations($noteCurrency) as $value): $key = Treasury::denominationKey($value); $domId = str_replace('.', '-', $key); ?>
                                    <label for="dn-<?= e($domId) ?>"><?= e(format_number($value, $value < 1 ? 2 : 0)) ?></label>
                                    <input id="dn-<?= e($domId) ?>" type="number" min="0" step="1" inputmode="numeric" class="input" name="denominations[<?= e($key) ?>]" value="<?= e($counts[$key] ?? '') ?>" data-denomination="<?= e($key) ?>" placeholder="0">
                                    <output data-line-total>—</output>
                                <?php endforeach; ?>
                            </div>
                        </details>
                        <div class="tr-sum tr-sum--key" data-count-gap-row><span><?= e(t('treasury.difference')) ?></span><strong data-count-gap>—</strong></div>
                        <?php foreach (['counted', 'closed_on'] as $field): if ($err = field_error($field)): ?><p class="error"><?= e($err) ?></p><?php endif; endforeach; ?>
                        <div class="field" data-count-notes<?= old('notes') ? '' : ' hidden' ?>>
                            <label for="cl-notes"><?= e(t('treasury.gap_reason')) ?></label>
                            <input id="cl-notes" type="text" name="notes" class="input" maxlength="255" value="<?= e(old('notes')) ?>" placeholder="<?= e(t('treasury.notes_placeholder')) ?>">
                        </div>
                        <button type="submit" class="btn btn--primary btn--block" data-count-submit disabled><i data-lucide="lock-keyhole"></i><?= e(t('treasury.close_day')) ?></button>
                    </div>
                </form>
            <?php else: ?>
                <p class="muted cash-close__body"><?= e($locked ? t('treasury.locked_help', ['day' => format_date((string) $lastClosing)]) : t('treasury.count_readonly')) ?></p>
            <?php endif; ?>
        </section>
    </aside>
</div>

<details class="card cash-history" data-cash-history>
    <summary class="card__head"><h2><i data-lucide="history" class="icon-inline"></i> <?= e(t('treasury.closings_history')) ?></h2><span class="muted"><?= e(t('treasury.last_closing')) ?> : <?= e($lastClosing ? format_date($lastClosing) : t('treasury.never_closed')) ?></span></summary>
    <div class="page-header__actions" style="justify-content:flex-end"><?= $view->partial('partials/export_buttons', ['table' => 'cash_closings', 'exportTitle' => t('treasury.closings')]) ?></div>
    <form class="filters" data-filters-for="cash_closings">
        <input type="hidden" name="account_id" value="<?= e($id) ?>">
        <div class="field">
            <label for="clf-gap"><?= e(t('treasury.difference')) ?></label>
            <select id="clf-gap" name="gap" class="input" data-filter>
                <option value=""><?= e(t('common.all')) ?></option>
                <option value="yes"><?= e(t('treasury.with_gap')) ?></option>
            </select>
        </div>
        <div class="field"><label for="clf-from"><?= e(t('common.from')) ?></label><input id="clf-from" type="date" name="from" class="input" max="<?= e($today) ?>" data-filter></div>
        <div class="field"><label for="clf-to"><?= e(t('common.to')) ?></label><input id="clf-to" type="date" name="to" class="input" max="<?= e($today) ?>" data-filter></div>
    </form>
    <div class="table-wrap"><table class="display" data-table="cash_closings" data-source="<?= e(url('/treasury/closings/data')) ?>"></table></div>
</details>

<?php if ($canWrite): ?>
    <?php foreach (['in' => 'dlg-in', 'out' => 'dlg-out'] as $type => $dlg): ?>
    <dialog class="fx-dialog" id="<?= e($dlg) ?>"<?= $dialog === $type ? ' data-open-on-load' : '' ?>>
        <div class="fx-dialog__head"><h2><?= e($type === 'in' ? t('treasury.add_in') : t('treasury.add_out')) ?> — <?= e(format_date($day)) ?></h2>
            <button type="button" class="btn btn--sm" data-dialog-close aria-label="<?= e(t('common.cancel')) ?>"><i data-lucide="x"></i></button></div>
        <form method="post" action="<?= e(url('/treasury')) ?>" autocomplete="off">
            <?= csrf_field() ?>
            <input type="hidden" name="type" value="<?= e($type) ?>">
            <input type="hidden" name="account_id" value="<?= e($id) ?>">
            <input type="hidden" name="moved_on" value="<?= e($day) ?>">
            <input type="hidden" name="back" value="<?= e($here) ?>">
            <input type="hidden" name="_dialog" value="<?= e($type) ?>">
            <?php
            $categories = ['' => t('treasury.choose_category')];
            foreach (Treasury::CATEGORIES[$type] as $c) {
                $categories[$c] = t('treasury_category.' . $c);
            }
            $mine = $dialog === $type;
            ?>
            <div class="form-grid">
                <?= $view->partial('partials/field', ['name' => 'amount', 'labelKey' => 'treasury.amount', 'type' => 'number', 'required' => true, 'value' => $mine ? old('amount') : '', 'attrs' => ['min' => '0.01', 'step' => '0.01', 'inputmode' => 'decimal']]) ?>
                <?= $view->partial('partials/field', ['name' => 'category', 'labelKey' => 'treasury.category', 'type' => 'select', 'required' => true, 'options' => $categories, 'value' => $mine ? old('category') : '']) ?>
                <?= $view->partial('partials/field', ['name' => 'label', 'labelKey' => 'treasury.label', 'required' => true, 'class' => 'span-2', 'value' => $mine ? old('label') : '', 'attrs' => ['maxlength' => 160]]) ?>
                <?= $view->partial('partials/field', ['name' => 'counterpart', 'labelKey' => $type === 'in' ? 'treasury.payer' : 'treasury.payee', 'value' => $mine ? old('counterpart') : '', 'attrs' => ['maxlength' => 120]]) ?>
                <?= $view->partial('partials/field', ['name' => 'document', 'labelKey' => 'treasury.document', 'value' => $mine ? old('document') : '', 'attrs' => ['maxlength' => 60]]) ?>
            </div>
            <?php if ($mine && ($err = field_error('moved_on'))): ?><p class="error"><?= e($err) ?></p><?php endif; ?>
            <div class="form-actions">
                <button type="button" class="btn" data-dialog-close><?= e(t('common.cancel')) ?></button>
                <button type="submit" class="btn btn--primary"><i data-lucide="save"></i><?= e(t('common.save')) ?></button>
            </div>
        </form>
    </dialog>
    <?php endforeach; ?>
<?php endif; ?>
<?php if ($canWrite && $targets !== []): $mine = $dialog === 'transfer'; $targetOptions = ['' => t('treasury.choose_account')]; foreach ($targets as $tg) { $targetOptions[$tg['id']] = account_label($tg); } ?>
<dialog class="fx-dialog" id="dlg-transfer"<?= $mine ? ' data-open-on-load' : '' ?>>
    <div class="fx-dialog__head"><h2><?= e(t('treasury.add_transfer')) ?> — <?= e(format_date($day)) ?></h2>
        <button type="button" class="btn btn--sm" data-dialog-close aria-label="<?= e(t('common.cancel')) ?>"><i data-lucide="x"></i></button></div>
    <form method="post" action="<?= e(url('/treasury')) ?>" autocomplete="off" data-fx-transfer data-fx-accounts="<?= e(json_encode([$id => $currency] + array_column($targets, 'currency', 'id'))) ?>">
        <?= csrf_field() ?>
        <?= $view->partial('partials/fx_rates', ['rates' => $rates]) ?>
        <input type="hidden" name="type" value="transfer">
        <input type="hidden" name="account_id" value="<?= e($id) ?>">
        <input type="hidden" name="moved_on" value="<?= e($day) ?>">
        <input type="hidden" name="back" value="<?= e($here) ?>">
        <input type="hidden" name="_dialog" value="transfer">
        <div class="form-grid">
            <?= $view->partial('partials/field', ['name' => 'amount', 'labelKey' => 'treasury.amount', 'type' => 'number', 'required' => true, 'value' => $mine ? old('amount') : '', 'attrs' => ['min' => '0.01', 'step' => '0.01', 'inputmode' => 'decimal']]) ?>
            <?= $view->partial('partials/field', ['name' => 'to_account_id', 'labelKey' => 'treasury.to_account', 'type' => 'select', 'required' => true, 'options' => $targetOptions, 'value' => $mine ? old('to_account_id') : (count($targets) === 1 ? (string) $targets[0]['id'] : '')]) ?>
            <?= $view->partial('treasury/received_field', ['value' => $mine ? old('received') : '']) ?>
            <?= $view->partial('partials/field', ['name' => 'label', 'labelKey' => 'treasury.label', 'class' => 'span-2', 'value' => $mine ? old('label') : '', 'attrs' => ['maxlength' => 160, 'placeholder' => t('treasury.transfer_placeholder')]]) ?>
            <?= $view->partial('partials/field', ['name' => 'document', 'labelKey' => 'treasury.document', 'value' => $mine ? old('document') : '', 'attrs' => ['maxlength' => 60]]) ?>
        </div>
        <p class="hint"><?= e(t('treasury.available', ['amount' => $money($expected)])) ?></p>
        <div class="form-actions">
            <button type="button" class="btn" data-dialog-close><?= e(t('common.cancel')) ?></button>
            <button type="submit" class="btn btn--primary"><i data-lucide="arrow-left-right"></i><?= e(t('treasury.add_transfer')) ?></button>
        </div>
    </form>
</dialog>
<?php endif; ?>
