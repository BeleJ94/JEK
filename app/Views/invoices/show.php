<?php
/**
 * Fiche d'une facture : le document tel qu'il sera imprimé (client, articles, totaux, paiements), et à côté
 * l'encaissement des versements. Le PDF s'ouvre d'abord dans une fenêtre d'aperçu (js/invoice.js).
 *
 * @var array $invoice  @var array $r réservation facturée  @var list<array> $lines  @var list<array> $payments  @var list<array> $deliveries
 * @var array $totals  @var string $state paid | partial | due | late  @var array $pdf contenu du PDF  @var bool $canManage modifier les prix  @var bool $canPay encaisser
 * @var bool $canDeliver livrer et déposer les bons signés (site d'origine)
 * @var ?string $payUrl  @var bool $isOrigin site de la facture  @var bool $isCollector site du compte qui l'a reçue  @var list<array> $collectTargets comptes proposés
 */
$view->share('pageScripts', ['js/live-page.js', 'js/invoice.js', 'js/currency.js']);
$tone = ['paid' => 'success', 'partial' => 'warning', 'due' => 'info', 'late' => 'danger', 'cancelled' => 'muted'][$state];
$num = static fn (mixed $n): string => rtrim(rtrim(number_format((float) $n, 2, '.', ''), '0'), '.');
$balance = max(0.0, $totals['balance']);
$pdf['company'] = $company;
$returned = array_sum(array_map(static fn (array $l): float => (float) $l['returned_quantity'], $lines));
$docs = [];
foreach ($payments as $p) {
    $docs['receipt-' . $p['id']] = \App\Controllers\SalesDocuments::receipt($r, $p) + ['company' => $company, 'print' => $prints->forPayment($p, (int) $r['warehouse_id'])];
    if ($p['partial'] !== null) {
        $docs['partial-' . $p['id']] = \App\Controllers\SalesDocuments::partial($p) + ['company' => $company, 'print' => $prints->forPayment($p, (int) $r['warehouse_id'])];
    }
}
foreach ($deliveries as $d) {
    $docs['delivery-' . $d['id']] = \App\Controllers\SalesDocuments::delivery($r, $d) + ['company' => $company, 'print' => $prints->forWarehouse((int) $r['warehouse_id'])];
}
foreach ($credits as $c) {
    $docs['credit-' . $c['id']] = \App\Controllers\SalesDocuments::credit($r, $c) + ['company' => $company, 'print' => $prints->forSale((int) $r['warehouse_id'])];
}
?>
<div data-live-page data-t-error="<?= e(t('js.error_generic')) ?>">
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="receipt-text"></i></span>
        <div>
            <h1><?= e($invoice['reference']) ?> <?= badge($tone, t('invoice_state.' . $state)) ?></h1>
            <div class="page-title__meta">
                <span><i data-lucide="contact"></i><?= e($r['customer_name']) ?></span>
                <span><i data-lucide="calendar"></i><?= e(format_date($invoice['invoiced_on'])) ?></span>
                <span><i data-lucide="bookmark-check"></i><a href="<?= e(url('/reservations/' . $r['id'])) ?>"><?= e($r['reference']) ?></a></span>
            </div>
        </div>
    </div>
    <div class="page-header__actions">
        <a class="btn" href="<?= e(url('/invoices')) ?>"><i data-lucide="arrow-left"></i><?= e(t('nav.invoices')) ?></a>
        <button type="button" class="btn btn--primary" data-invoice-pdf><i data-lucide="file-text"></i><?= e(t('invoices.pdf')) ?></button>
    </div>
</div>

<?= $view->partial('partials/sale_journey', ['r' => $r, 'lines' => $lines, 'deliveries' => $deliveries, 'payments' => $payments, 'totals' => $totals, 'amounts' => true,
    'canDeliver' => $canDeliver, 'canPay' => $canPay, 'invoiceRef' => $invoice['reference'], 'deliverHref' => url('/reservations/' . $r['id']) . '#sd-deliver']) ?>

<div class="grid grid--main-side sd-show">
    <div class="sd-show__main">
    <section class="card sd-paper">
        <header class="sd-paper__head">
            <div><img class="sd-paper__logo" src="<?= e(asset('img/logo.png')) ?>" alt="<?= e($company) ?>"><p class="muted"><?= e($r['warehouse_name']) ?></p></div>
            <div class="sd-paper__ref">
                <p class="sd-paper__word"><?= e(t('invoices.word')) ?></p>
                <p class="sd-paper__number"><?= e($invoice['reference']) ?></p>
                <?= badge($tone, t('invoice_state.' . $state)) ?>
            </div>
        </header>
        <div class="sd-paper__parties">
            <div>
                <h3><?= e(t('invoices.billed_to')) ?></h3>
                <p><strong><?= e($r['customer_name']) ?></strong></p>
                <?php foreach (array_filter([$r['customer_contact'], $r['customer_phone'], $r['customer_address']]) as $line): ?><p class="muted"><?= e($line) ?></p><?php endforeach; ?>
            </div>
            <dl class="dl">
                <dt><?= e(t('fields.invoiced_on')) ?></dt><dd><?= e(format_date($invoice['invoiced_on'])) ?></dd>
                <dt><?= e(t('fields.invoice_due_on')) ?></dt><dd><?= e($invoice['due_on'] ? format_date($invoice['due_on']) : '—') ?></dd>
                <dt><?= e(t('entity.reservation')) ?></dt><dd><?= e($r['reference']) ?></dd>
                <?php if ($r['customer_ref']): ?><dt><?= e(t('fields.customer_ref')) ?></dt><dd><?= e($r['customer_ref']) ?></dd><?php endif; ?>
            </dl>
        </div>
        <div class="table-wrap">
            <table class="table sd-table">
                <thead><tr>
                    <th class="sd-table__no">#</th>
                    <th><?= e(t('fields.product_id')) ?></th>
                    <th class="num"><?= e(t('fields.quantity')) ?></th>
                    <th class="num"><?= e(t('fields.unit_price')) ?></th>
                    <th class="num"><?= e(t('fields.discount')) ?></th>
                    <th class="num"><?= e(t('fields.vat')) ?></th>
                    <th class="num"><?= e(t('invoices.amount_net')) ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($lines as $i => $l): ?>
                    <tr>
                        <td class="sd-table__no"><?= e($i + 1) ?></td>
                        <td><strong><?= e($l['product_name']) ?></strong><span class="cell-id__sub"><?= e($l['sku']) ?></span></td>
                        <td class="num nowrap"><?= e(format_qty($l['billed'])) ?> <span class="muted"><?= e($l['unit']) ?></span><?php if ((float) $l['returned_quantity'] > 0): ?><span class="cell-id__sub"><?= e(t('credits.returned_of', ['quantity' => format_qty($l['returned_quantity']), 'unit' => $l['unit']])) ?></span><?php endif; ?></td>
                        <td class="num nowrap"><?= e(format_price($l)) ?><?php if (($note = price_rate_note($l)) !== ''): ?><span class="cell-id__sub"><?= e($note) ?></span><?php endif; ?></td>
                        <td class="num nowrap"><?= (float) $l['discount'] > 0 ? e(format_qty($l['discount'])) . ' %' : '<span class="muted">—</span>' ?></td>
                        <td class="num nowrap"><?= (float) $l['tax_rate'] > 0 ? e(format_qty($l['tax_rate'])) . ' %' : '<span class="muted">—</span>' ?></td>
                        <td class="num nowrap"><strong><?= e(format_money($l['line_total'])) ?></strong></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="sd-sum">
            <div class="sd-sum__notes">
                <?php if ($r['notes']): ?><p><span class="muted"><?= e(t('fields.notes')) ?> :</span> <?= e($r['notes']) ?></p><?php endif; ?>
                <p class="muted"><?= e(t('invoices.delivery_state', ['count' => count($deliveries)])) ?> · <?= e(t('reservation_status.' . $r['status'])) ?></p>
            </div>
            <dl class="sd-totals sd-totals--plain">
                <div><dt><?= e(t('invoices.total_gross')) ?></dt><dd><?= e(format_money($totals['gross'])) ?></dd></div>
                <?php if ($totals['discount'] > 0): ?><div><dt><?= e(t('invoices.total_discount')) ?></dt><dd>− <?= e(format_money($totals['discount'])) ?></dd></div><?php endif; ?>
                <div><dt><?= e(t('invoices.total_net')) ?></dt><dd><?= e(format_money($totals['net'])) ?></dd></div>
                <?php if ($totals['tax'] > 0): ?><div><dt><?= e($totals['tax_label']) ?></dt><dd><?= e(format_money($totals['tax'])) ?></dd></div><?php endif; ?>
                <div class="sd-totals__grand"><dt><?= e(t('invoices.total_ttc')) ?></dt><dd><?= e(format_money($totals['total'])) ?></dd></div>
                <?php if (($native = price_total($lines, (float) $totals['total'])) !== ''): ?><div><dt><?= e(t('invoices.native_total')) ?></dt><dd><?= e($native) ?></dd></div><?php endif; ?>
                <div><dt><?= e(t('invoices.total_paid')) ?></dt><dd><?= $totals['paid'] > 0 ? '− ' : '' ?><?= e(format_money($totals['paid'])) ?></dd></div>
                <div class="sd-totals__due"><dt><?= e(t($totals['balance'] < 0 ? 'credits.refund' : ($balance > 0 ? 'invoices.balance' : 'invoices.settled'))) ?></dt><dd><?= e(format_money(abs($totals['balance']))) ?></dd></div>
                <?php if ($equivalents !== []): ?><p class="sd-totals__fx"><?= e(t('fx.equivalents', ['day' => format_date(date('Y-m-d'))])) ?></p>
                <?php foreach ($equivalents as [$sentence, $sum]): ?><div><dt><?= e($sentence) ?></dt><dd><?= e($sum) ?></dd></div><?php endforeach; ?><?php endif; ?>
            </dl>
        </div>
    </section>
    <?= $view->partial('partials/delivery_notes', ['r' => $r, 'deliveries' => $deliveries, 'canDeliver' => $canDeliver]) ?>
    </div>

    <div class="sd-show__side">
        <section class="card sd-side" id="sd-payments">
            <h2><i data-lucide="hand-coins"></i><?= e(t('invoices.payments')) ?> <span class="badge badge--muted"><?= e(count($payments)) ?></span></h2>
            <?= $view->partial('reservations/payments', ['r' => $r, 'payments' => $payments, 'balance' => $balance, 'canPay' => $canPay && $r['status'] !== 'cancelled' && $balance > 0, 'invoiceId' => (int) $invoice['id'], 'payUrl' => $payUrl, 'currencies' => $currencies, 'currencyStates' => $currencyStates, 'rates' => $rates]) ?>
        </section>
        <?php if ($canManage && $state !== 'cancelled'): ?>
        <details class="card sd-side sd-return"<?= field_error('lines') ? ' open' : '' ?>>
            <summary><i data-lucide="pencil"></i><?= e(t('invoices.edit')) ?></summary>
            <p class="muted sd-side__hint"><?= e(t('invoices.edit_hint')) ?></p>
            <form method="post" action="<?= e(url('/invoices/' . $invoice['id'])) ?>" data-live data-confirm-title="<?= e(t('invoices.edit')) ?>" data-confirm="<?= e(t('invoices.edit_confirm', ['reference' => $invoice['reference']])) ?>">
                <?= csrf_field() ?>
                <div class="table-wrap">
                    <table class="table sd-table">
                        <thead><tr><th><?= e(t('fields.product_id')) ?></th><th class="num"><?= e(t('fields.unit_price')) ?></th><th class="num"><?= e(t('fields.discount')) ?></th></tr></thead>
                        <tbody>
                        <?php foreach ($lines as $l): ?>
                            <tr>
                                <td><strong><?= e($l['product_name']) ?></strong><span class="cell-id__sub"><?= e(format_qty($l['billed']) . ' ' . $l['unit']) ?></span></td>
                                <td class="num nowrap"><input class="input sd-in" inputmode="decimal" name="lines[<?= e($l['id']) ?>][unit_price]" value="<?= e($num($l['price_amount'] ?? $l['unit_price'])) ?>" aria-label="<?= e(t('fields.unit_price') . ' — ' . $l['product_name']) ?>"><?php if ($l['price_amount'] !== null): ?> <span class="muted"><?= e(\App\Domain\Currency::symbol($l['price_currency'])) ?></span><?php endif; ?></td>
                                <td class="num"><input class="input sd-in sd-in--sm" inputmode="decimal" name="lines[<?= e($l['id']) ?>][discount]" value="<?= (float) $l['discount'] > 0 ? e($num($l['discount'])) : '' ?>" placeholder="0" aria-label="<?= e(t('fields.discount') . ' — ' . $l['product_name']) ?>"></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="sd-inline"><button type="submit" class="btn btn--primary"><i data-lucide="save"></i><?= e(t('invoices.edit_save')) ?></button></div>
            </form>
        </details>
        <?php endif; ?>
        <?php if ($invoice['collect_account_id'] !== null || ($collectTargets !== [] && $r['status'] !== 'cancelled' && $balance > 0)): ?>
        <section class="card sd-side inv-collect">
            <h2><i data-lucide="send"></i><?= e(t('invoices.collect')) ?></h2>
            <?php if ($invoice['collect_account_id'] !== null): ?>
                <p class="inv-collect__to"><strong><?= e($invoice['collect_account']) ?></strong> · <?= e($invoice['collect_site']) ?></p>
                <p class="muted sd-side__hint"><?= e(t('invoices.collect_by', ['user' => $invoice['collect_user'] ?? '—', 'date' => format_date($invoice['collect_at'], true)])) ?><?= $invoice['collect_note'] ? ' · ' . e($invoice['collect_note']) : '' ?></p>
                <?php if ($isCollector && !$isOrigin): ?><p class="sd-side__hint"><?= e(t('invoices.collect_from', ['site' => $invoice['origin_site']])) ?></p><?php endif; ?>
            <?php else: ?>
                <p class="muted sd-side__hint"><?= e(t('invoices.collect_hint')) ?></p>
            <?php endif; ?>
            <?php if ($collectTargets !== [] && $r['status'] !== 'cancelled' && $balance > 0): ?>
                <?php
                $options = ['' => t('treasury.choose_account')];
                foreach ($collectTargets as $a) {
                    $options[$a['site_name']][$a['id']] = account_label($a);
                }
                ?>
                <form method="post" action="<?= e(url('/invoices/' . $invoice['id'] . '/collect')) ?>" class="sd-payform" data-confirm-title="<?= e(t('invoices.collect_send')) ?>" data-confirm="<?= e(t('invoices.collect_confirm')) ?>">
                    <?= csrf_field() ?>
                    <?= $view->partial('partials/field', ['name' => 'account_id', 'labelKey' => 'invoices.collect_account', 'type' => 'select', 'required' => true, 'options' => $options, 'value' => old('account_id', $invoice['collect_account_id'])]) ?>
                    <?= $view->partial('partials/field', ['name' => 'note', 'labelKey' => 'invoices.collect_note', 'value' => old('note'), 'attrs' => ['maxlength' => 255]]) ?>
                    <button type="submit" class="btn btn--primary sd-payform__go"><i data-lucide="send"></i><?= e(t($invoice['collect_account_id'] !== null ? 'invoices.collect_change' : 'invoices.collect_send')) ?></button>
                </form>
                <?php if ($invoice['collect_account_id'] !== null): ?>
                <form method="post" action="<?= e(url('/invoices/' . $invoice['id'] . '/collect')) ?>" data-confirm-title="<?= e(t('invoices.collect_cancel')) ?>" data-confirm="<?= e(t('invoices.collect_cancel_confirm')) ?>">
                    <?= csrf_field() ?><input type="hidden" name="account_id" value="">
                    <button type="submit" class="btn btn--sm"><i data-lucide="undo-2"></i><?= e(t('invoices.collect_cancel')) ?></button>
                </form>
                <?php endif; ?>
            <?php endif; ?>
        </section>
        <?php endif; ?>
        <?= $view->partial('partials/credit_delivery', ['r' => $r, 'canCredit' => $canCredit, 'invoiceId' => (int) $invoice['id']]) ?>
        <?php if ($credits !== []): ?>
        <section class="card sd-side">
            <h2><i data-lucide="undo-2"></i><?= e(t('credits.title')) ?> <span class="badge badge--muted"><?= e(count($credits)) ?></span></h2>
            <ul class="sd-pay">
                <?php foreach ($credits as $c): ?>
                    <li>
                        <span><strong><?= e($c['reference']) ?></strong><small class="muted"><?= e(format_date($c['returned_on'])) ?> · <?= e($c['reason']) ?></small></span>
                        <span class="sd-pay__tools"><strong class="nowrap">− <?= e(format_money($c['amount'])) ?></strong><button type="button" class="btn btn--sm" data-doc-pdf="credit-<?= e($c['id']) ?>"><i data-lucide="file-text"></i></button></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
        <?php endif; ?>
        <section class="card sd-side">
            <h2><i data-lucide="info"></i><?= e(t('products.details')) ?></h2>
            <dl class="dl">
                <dt><?= e(t('entity.reservation')) ?></dt><dd><?php if ($isOrigin): ?><a href="<?= e(url('/reservations/' . $r['id'])) ?>"><?= e($r['reference']) ?></a><?php else: ?><?= e($r['reference']) ?><?php endif; ?> · <?= e(t('reservation_status.' . $r['status'])) ?></dd>
                <dt><?= e(t('fields.warehouse_id')) ?></dt><dd><?= e($r['warehouse_name']) ?> · <?= e($invoice['origin_site']) ?></dd>
                <dt><?= e(t('js.user')) ?></dt><dd><?= e($invoice['user_name'] ?? '—') ?> · <?= e(format_date($invoice['created_at'], true)) ?></dd>
            </dl>
        </section>
    </div>
</div>
<script type="application/json" id="invoice-pdf"><?= json_for_html($pdf) ?></script>
<script type="application/json" id="documents-pdf"><?= json_for_html($docs) ?></script>
</div>
