<?php
/**
 * Commande fournisseur : articles commandés, reçus et restants ; à côté, la réception (quantités à recevoir), le paiement
 * au fournisseur, l'annulation ou la clôture, et l'historique (réceptions avec leur bon d'entrée, paiements).
 *
 * @var array $o commande  @var list<array> $lines  @var list<array> $receipts  @var list<array> $payments  @var array $pdf
 * @var bool $amounts  @var bool $canReceive  @var bool $canClose  @var bool $canPay  @var list<array> $accounts
 */
$view->share('pageScripts', ['js/invoice.js', 'js/currency.js']);
$id = (int) $o['id'];
$status = (string) $o['status'];
$pdf['company'] = $company;
$tone = ['open' => 'info', 'partial' => 'warning', 'received' => 'success', 'closed' => 'muted', 'cancelled' => 'muted'][$status];
$oldLines = (array) old('lines', []);
$due = round((float) $o['received_value'] - (float) $o['paid_amount'], 2);
$cap = round((in_array($status, ['received', 'closed'], true) ? (float) $o['received_value'] : (float) $o['total']) - (float) $o['paid_amount'], 2);
$today = date('Y-m-d');
$input = static fn (float $v): string => rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="clipboard-list"></i></span>
        <div>
            <h1><?= e($o['reference']) ?> <?= badge($tone, t('purchase_state.' . $status)) ?><?= (int) $o['late'] === 1 ? ' ' . badge('danger', t('purchases.late')) : '' ?></h1>
            <div class="page-title__meta">
                <span><i data-lucide="building-2"></i><?= e($o['supplier_name']) ?></span>
                <span><i data-lucide="map-pin"></i><?= e($o['site_name'] . ' · ' . $o['warehouse_name']) ?></span>
                <span><i data-lucide="calendar"></i><?= e(format_date($o['ordered_on'])) ?><?= $o['expected_on'] ? ' → ' . e(format_date($o['expected_on'])) : '' ?></span>
            </div>
        </div>
    </div>
    <div class="page-header__actions">
        <a class="btn" href="<?= e(url('/purchases')) ?>"><i data-lucide="arrow-left"></i><?= e(t('nav.purchases')) ?></a>
        <button type="button" class="btn btn--primary" data-doc-pdf="purchase"><i data-lucide="file-text"></i><?= e(t('purchases.print')) ?></button>
    </div>
</div>

<div class="grid grid--main-side sd-show">
    <section class="card sd-paper">
        <?php if ($canReceive): ?><form method="post" action="<?= e(url("/purchases/$id/receive")) ?>" id="po-receive" data-confirm-title="<?= e(t('purchases.receive') . ' · ' . $o['reference']) ?>"><?= csrf_field() ?><?php endif; ?>
        <div class="table-wrap">
            <table class="table sd-table">
                <thead><tr>
                    <th class="sd-table__no">#</th>
                    <th><?= e(t('fields.product_id')) ?></th>
                    <th class="num"><?= e(t('purchases.ordered')) ?></th>
                    <th class="num"><?= e(t('purchases.received')) ?></th>
                    <th class="num"><?= e(t('purchases.remaining')) ?></th>
                    <?php if ($canReceive): ?><th class="num"><?= e(t('purchases.receive_now')) ?></th><?php endif; ?>
                    <?php if ($amounts): ?><th class="num"><?= e(t('fields.unit_cost')) ?></th><th class="num"><?= e(t('vouchers.amount')) ?></th><?php endif; ?>
                </tr></thead>
                <tbody>
                <?php foreach ($lines as $i => $l): $remaining = (float) $l['remaining']; ?>
                    <tr>
                        <td class="sd-table__no"><?= e($i + 1) ?></td>
                        <td><a href="<?= e(url('/products/' . $l['product_id'])) ?>"><strong><?= e($l['product_name']) ?></strong></a><span class="cell-id__sub"><?= e($l['sku']) ?></span></td>
                        <td class="num nowrap"><?= e(format_qty($l['quantity'])) ?> <span class="muted"><?= e($l['unit']) ?></span></td>
                        <td class="num nowrap"><?= (float) $l['received_quantity'] > 0 ? e(format_qty($l['received_quantity'])) : '<span class="muted">—</span>' ?></td>
                        <td class="num nowrap"><?= $remaining > 0 ? '<strong>' . e(format_qty($remaining)) . '</strong>' : '<span class="muted">—</span>' ?></td>
                        <?php if ($canReceive): ?>
                            <td class="num nowrap"><?php if ($remaining > 0): ?><input type="number" class="input tr-qty" name="lines[<?= e($l['id']) ?>]" min="0" max="<?= e($input($remaining)) ?>" step="any"
                                value="<?= e($oldLines[$l['id']] ?? $input($remaining)) ?>" aria-label="<?= e(t('purchases.receive_now') . ' · ' . $l['product_name']) ?>"><?php endif; ?></td>
                        <?php endif; ?>
                        <?php if ($amounts): ?>
                            <td class="num nowrap"><?= e($l['cost_amount'] !== null ? format_currency($l['cost_amount'], $o['currency']) : format_money((float) $l['unit_cost'])) ?></td>
                            <td class="num nowrap"><?= e(format_money((float) $l['amount'])) ?><?php if ($l['cost_amount'] !== null): ?><span class="cell-id__sub"><?= e(format_currency($l['amount_foreign'], $o['currency'])) ?></span><?php endif; ?></td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if (field_error('lines')): ?><p class="error"><?= e(field_error('lines')) ?></p><?php endif; ?>
        <div class="sd-sum">
            <div class="sd-sum__notes">
                <?php foreach (array_filter([$o['supplier_ref'] ? t('purchases.supplier_ref') . ' : ' . $o['supplier_ref'] : null, $o['notes'], $o['close_reason'] ? t('purchases.close_reason') . ' : ' . $o['close_reason'] : null]) as $note): ?>
                    <p><?= e($note) ?></p>
                <?php endforeach; ?>
            </div>
            <?php if ($amounts): ?>
            <dl class="sd-totals sd-totals--plain">
                <div><dt><?= e(t('purchases.total')) ?></dt><dd><?= e(format_money((float) $o['total'])) ?></dd></div>
                <?php if ($o['rate'] !== null): ?><div><dt><?= e(\App\Domain\Currency::sentence($o['currency'], (float) $o['rate'])) ?></dt><dd><?= e(format_currency(array_sum(array_column($lines, 'amount_foreign')), $o['currency'])) ?></dd></div><?php endif; ?>
                <div><dt><?= e(t('purchases.received_value')) ?></dt><dd><?= e(format_money((float) $o['received_value'])) ?></dd></div>
                <div><dt><?= e(t('purchases.paid')) ?></dt><dd><?= e(format_money((float) $o['paid_amount'])) ?></dd></div>
                <div class="sd-totals__due"><dt><?= e(t($due >= 0 ? 'purchases.due' : 'purchases.advance')) ?></dt><dd><?= e(format_money(abs($due))) ?></dd></div>
            </dl>
            <?php endif; ?>
        </div>
        <?php if ($canReceive): ?></form><?php endif; ?>
    </section>

    <div class="sd-show__side">
        <?php if ($canReceive): ?>
        <section class="card sd-side">
            <h2><i data-lucide="package-check"></i><?= e(t('purchases.receive')) ?></h2>
            <p class="muted sd-side__hint"><?= e(t('purchases.receive_hint')) ?></p>
            <div class="field">
                <label for="po-received-on" class="required"><?= e(t('purchases.received_on')) ?></label>
                <input id="po-received-on" form="po-receive" type="date" name="received_on" class="input" required value="<?= e(old('received_on', $today)) ?>" min="<?= e($o['ordered_on']) ?>" max="<?= e($today) ?>">
                <?php if (field_error('received_on')): ?><span class="error"><?= e(field_error('received_on')) ?></span><?php endif; ?>
            </div>
            <div class="field">
                <label for="po-document"><?= e(t('purchases.delivery_note')) ?></label>
                <input id="po-document" form="po-receive" name="document" class="input" maxlength="60" value="<?= e(old('document')) ?>">
            </div>
            <button type="submit" form="po-receive" class="btn btn--primary sd-payform__go"><i data-lucide="package-check"></i><?= e(t('purchases.receive_go')) ?></button>
        </section>
        <?php endif; ?>

        <?php if ($amounts): ?>
        <section class="card sd-side">
            <h2><i data-lucide="hand-coins"></i><?= e(t('purchases.payments')) ?> <span class="badge badge--muted"><?= e(count($payments)) ?></span></h2>
            <?php if ($payments === []): ?><p class="muted sd-side__hint"><?= e(t('purchases.no_payment')) ?></p><?php else: ?>
            <ul class="sd-pay">
                <?php foreach ($payments as $p): ?>
                    <li><span><?php if ($p['account_name'] !== null): ?><a href="<?= e(url('/treasury/movements/' . $p['id'])) ?>"><strong><?= e(format_date($p['moved_on'])) ?></strong></a><?php else: ?><strong><?= e(format_date($p['moved_on'])) ?></strong><?php endif; ?><small class="muted"><?= e(($p['account_name'] ?? t('treasury.other_account')) . ' · ' . $p['reference']) ?><?= $p['document'] ? ' · ' . e($p['document']) : '' ?></small><?php if (($note = payment_currency_note($p)) !== ''): ?><small class="muted"><?= e($note) ?></small><?php endif; ?></span>
                        <strong class="nowrap"><?= e(format_money((float) $p['amount'])) ?></strong></li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
            <?php if ($canPay && $cap > 0 && $accounts !== []): ?>
            <form method="post" action="<?= e(url("/purchases/$id/pay")) ?>" class="sd-payform" data-fx-pay data-fx-due="<?= e(number_format($cap, 2, '.', '')) ?>" data-fx-accounts="<?= e(json_encode(array_column($accounts, 'currency', 'id'))) ?>"<?= old('account_id') === null ? ' data-fx-from="USD"' : '' ?> data-confirm-title="<?= e(t('purchases.pay')) ?>" data-confirm="<?= e(t('purchases.pay_confirm', ['supplier' => $o['supplier_name']])) ?>">
                <?= csrf_field() ?>
                <div class="field">
                    <label for="po-amount"><?= e(t('fields.amount')) ?></label>
                    <div class="input-group"><input id="po-amount" name="amount" data-fx-amount class="input" inputmode="decimal" required value="<?= e(old('amount', number_format(max($due, 0) > 0 ? min($due, $cap) : $cap, 2, '.', ''))) ?>"><span class="input-unit" data-fx-unit><?= e(currency_symbol()) ?></span></div>
                    <span class="hint" data-fx-hint hidden></span>
                    <?= $view->partial('partials/fx_rates', ['rates' => $rates]) ?>
                    <?php if (field_error('amount')): ?><span class="error"><?= e(field_error('amount')) ?></span><?php endif; ?>
                </div>
                <div class="field">
                    <label for="po-account"><?= e(t('treasury.account')) ?></label>
                    <select id="po-account" name="account_id" class="input" required>
                        <?php foreach ($accounts as $a): ?><option value="<?= e($a['id']) ?>"<?= (int) old('account_id') === (int) $a['id'] ? ' selected' : '' ?>><?= e($a['name'] . ' — ' . format_currency((float) $a['balance'], $a['currency'])) ?></option><?php endforeach; ?>
                    </select>
                    <?php if (field_error('account_id')): ?><span class="error"><?= e(field_error('account_id')) ?></span><?php endif; ?>
                </div>
                <div class="field">
                    <label for="po-paid-on"><?= e(t('treasury.moved_on')) ?></label>
                    <input id="po-paid-on" type="date" name="moved_on" class="input" value="<?= e(old('moved_on', $today)) ?>" max="<?= e($today) ?>">
                </div>
                <div class="field">
                    <label for="po-pay-doc"><?= e(t('purchases.payment_document')) ?></label>
                    <input id="po-pay-doc" name="document" class="input" maxlength="60" value="<?= e(old('document')) ?>">
                </div>
                <button type="submit" class="btn btn--primary sd-payform__go"><i data-lucide="hand-coins"></i><?= e(t('purchases.pay')) ?></button>
            </form>
            <?php endif; ?>
        </section>
        <?php endif; ?>

        <?php if ($canClose): ?>
        <section class="card sd-side">
            <h2><i data-lucide="<?= $status === 'open' ? 'x' : 'lock' ?>"></i><?= e(t($status === 'open' ? 'purchases.cancel' : 'purchases.close')) ?></h2>
            <p class="muted sd-side__hint"><?= e(t($status === 'open' ? 'purchases.cancel_hint' : 'purchases.close_hint')) ?></p>
            <form method="post" action="<?= e(url("/purchases/$id/close")) ?>" data-confirm-title="<?= e(t($status === 'open' ? 'purchases.cancel' : 'purchases.close') . ' · ' . $o['reference']) ?>">
                <?= csrf_field() ?>
                <div class="field">
                    <label for="po-reason" class="required"><?= e(t('purchases.close_reason')) ?></label>
                    <input id="po-reason" name="reason" class="input" maxlength="255" required value="<?= e(old('reason')) ?>">
                    <?php if (field_error('reason')): ?><span class="error"><?= e(field_error('reason')) ?></span><?php endif; ?>
                </div>
                <button type="submit" class="btn sd-payform__go"><i data-lucide="<?= $status === 'open' ? 'x' : 'lock' ?>"></i><?= e(t($status === 'open' ? 'purchases.cancel_go' : 'purchases.close_go')) ?></button>
            </form>
        </section>
        <?php endif; ?>

        <section class="card sd-side">
            <h2><i data-lucide="history"></i><?= e(t('purchases.receipts')) ?> <span class="badge badge--muted"><?= e(count($receipts)) ?></span></h2>
            <dl class="dl">
                <dt><?= e(t('purchases.ordered_by')) ?></dt><dd><?= e($o['user_name'] ?? '—') ?> · <?= e(format_date($o['created_at'], true)) ?></dd>
                <?php if ($o['closed_at']): ?><dt><?= e(t('purchase_state.' . $status)) ?></dt><dd><?= e($o['closer_name'] ?? '—') ?> · <?= e(format_date($o['closed_at'], true)) ?></dd><?php endif; ?>
            </dl>
            <?php if ($receipts === []): ?><p class="muted sd-side__hint"><?= e(t('purchases.no_receipt')) ?></p><?php else: ?>
            <ul class="sd-pay">
                <?php foreach ($receipts as $r): ?>
                    <li><span><a href="<?= e(url('/vouchers/' . $r['voucher_id'])) ?>"><strong><?= e($r['voucher_reference']) ?></strong></a><small class="muted"><?= e(format_date($r['received_on']) . ' · ' . t('purchases.n_items', ['n' => $r['items']])) ?><?= $r['document'] ? ' · ' . e($r['document']) : '' ?> · <?= e($r['user_name'] ?? '—') ?></small></span>
                        <?php if ($amounts): ?><strong class="nowrap"><?= e(format_money((float) $r['value'])) ?></strong><?php endif; ?></li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </section>
    </div>
</div>
<script type="application/json" id="documents-pdf"><?= json_for_html(['purchase' => $pdf]) ?></script>
