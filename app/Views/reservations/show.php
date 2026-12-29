<?php
/**
 * Fiche d'une réservation, présentée comme un document commercial : articles (réservé, livré, reste), totaux,
 * paiements reçus, livraisons, facture. Actions : encaisser un versement, livrer tout ou partie, créer la facture,
 * annuler. La fiche se met à jour sur place après chaque action (js/live-page.js).
 *
 * @var array $r en-tête  @var list<array> $lines  @var list<array> $payments  @var list<array> $deliveries bons de livraison  @var list<array> $credits avoirs
 * @var array $totals  @var string $state état affiché (reservation_state.*)
 * @var bool $canManage réserver, annuler  @var bool $canDeliver livrer, retour  @var bool $canPay  @var bool $canInvoice  @var bool $canCredit autoriser la livraison à crédit
 * @var list<array> $returnRequests retours constatés par le dépôt  @var bool $canReturn accorder un retour (sinon le dépôt le constate, et il attend)  @var int $userId
 * @var bool $amounts sans ce droit (magasinier), la fiche ne montre que les quantités : ni prix, ni totaux, ni paiements, ni avoirs
 */
$view->share('pageScripts', ['js/live-page.js', 'js/invoice.js', 'js/currency.js']);
$returned = array_sum(array_map(static fn (array $l): float => (float) $l['returned_quantity'], $lines));
$returnable = array_sum(array_map(static fn (array $l): float => max(0.0, (float) $l['returnable']), $lines));
$waiting = array_values(array_filter($returnRequests, static fn (array $q): bool => $q['status'] === 'pending'));
// Le dépôt ne peut pas redéclarer ce qui attend déjà un accord.
if (!$canReturn) {
    foreach ($waiting as $q) {
        foreach ($q['lines'] as $x) {
            foreach ($lines as $i => $l) {
                if ((int) $l['id'] === (int) $x['line_id']) {
                    $lines[$i]['returnable'] = round((float) $l['returnable'] - (float) $x['quantity'], 3);
                }
            }
        }
    }
    $returnable = array_sum(array_map(static fn (array $l): float => max(0.0, (float) $l['returnable']), $lines));
}
// Refus : gardés sous les yeux du dépôt ; un retour accordé se lit dans ses avoirs (ou ici, pour qui ne voit pas les montants).
$answered = array_values(array_filter($returnRequests, static fn (array $q): bool => $q['status'] === 'refused' || ($q['status'] === 'approved' && !$amounts)));
$docs = [];
foreach ($amounts ? $payments : [] as $p) {
    $docs['receipt-' . $p['id']] = \App\Controllers\SalesDocuments::receipt($r, $p) + ['company' => $company, 'print' => $prints->forPayment($p, (int) $r['warehouse_id'])];
    if ($p['partial'] !== null) {
        $docs['partial-' . $p['id']] = \App\Controllers\SalesDocuments::partial($p) + ['company' => $company, 'print' => $prints->forPayment($p, (int) $r['warehouse_id'])];
    }
}
foreach ($deliveries as $d) {
    $docs['delivery-' . $d['id']] = \App\Controllers\SalesDocuments::delivery($r, $d) + ['company' => $company, 'print' => $prints->forWarehouse((int) $r['warehouse_id'])];
}
foreach ($amounts ? $credits : [] as $c) {
    $docs['credit-' . $c['id']] = \App\Controllers\SalesDocuments::credit($r, $c) + ['company' => $company, 'print' => $prints->forSale((int) $r['warehouse_id'])];
}
$id = (int) $r['id'];
$tone = ['unpaid' => 'warning', 'paid' => 'success', 'delivered' => 'info', 'delivered_unpaid' => 'warning', 'cancelled' => 'muted'][$state];
$open = $r['status'] === 'open';
$cancelled = $r['status'] === 'cancelled';
$ready = \App\Domain\Reservation::deliverable($r); // soldée, ou livraison à crédit autorisée
$today = date('Y-m-d');
$balance = max(0.0, $totals['balance']);
$reserved = array_sum(array_map(static fn (array $l): float => (float) $l['quantity'], $lines));
$delivered = array_sum(array_map(static fn (array $l): float => (float) $l['delivered_quantity'], $lines));
$progress = $reserved > 0 ? (int) round($delivered / $reserved * 100) : 0;
$input = static fn (float $n): string => rtrim(rtrim(number_format($n, 3, '.', ''), '0'), '.');
?>
<div data-live-page data-t-error="<?= e(t('js.error_generic')) ?>">
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="bookmark-check"></i></span>
        <div>
            <h1><?= e($r['reference']) ?> <?= $amounts ? badge($tone, t('reservation_state.' . $state)) : badge(['open' => 'warning', 'delivered' => 'info', 'cancelled' => 'muted'][$r['status']], t('reservation_status.' . $r['status'])) . ($cancelled ? '' : ' ' . badge(['paid' => 'success', 'partial' => 'warning', 'unpaid' => 'warning'][$r['payment_state']], t('payment_state.' . $r['payment_state']))) ?></h1>
            <div class="page-title__meta">
                <span><i data-lucide="contact"></i><?= e($r['customer_name']) ?></span>
                <span><i data-lucide="calendar"></i><?= e(format_date($r['reserved_on'])) ?></span>
                <span><i data-lucide="warehouse"></i><?= e($r['warehouse_name']) ?></span>
            </div>
        </div>
    </div>
    <div class="page-header__actions">
        <?php if (!$amounts): ?>
        <?php elseif ($r['invoice_id'] !== null): ?>
            <a class="btn btn--primary" href="<?= e(url('/invoices/' . $r['invoice_id'])) ?>"><i data-lucide="receipt-text"></i><?= e(t('invoices.open', ['reference' => $r['invoice_reference']])) ?></a>
        <?php elseif ($canInvoice && !$cancelled): ?>
            <form method="post" action="<?= e(url("/reservations/$id/invoice")) ?>" data-live data-confirm-kind="create" data-confirm-title="<?= e(t('invoices.create')) ?>"
                  data-confirm="<?= e(t('invoices.create_confirm', ['reference' => $r['reference'], 'amount' => format_money($totals['total'])])) ?>">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn--primary"><i data-lucide="receipt-text"></i><?= e(t('invoices.create')) ?></button>
            </form>
        <?php endif; ?>
    </div>
</div>

<?= $view->partial('partials/sale_journey', ['r' => $r, 'lines' => $lines, 'deliveries' => $deliveries, 'payments' => $payments, 'totals' => $totals, 'amounts' => $amounts,
    'canDeliver' => $canDeliver, 'canPay' => $canPay, 'invoiceRef' => $r['invoice_reference'] ?? null, 'deliverHref' => '#sd-deliver']) ?>

<div class="grid grid--main-side sd-show">
    <div class="sd-show__main">
        <section class="card sd-lines">
            <div class="sd-lines__bar"><h2><i data-lucide="list"></i><?= e(t('reservations.lines')) ?> <span class="badge badge--muted"><?= e(count($lines)) ?></span></h2></div>
            <div class="table-wrap">
                <table class="table sd-table">
                    <thead><tr>
                        <th class="sd-table__no">#</th>
                        <th><?= e(t('fields.product_id')) ?></th>
                        <th class="num"><?= e(t('fields.quantity')) ?></th>
                        <th class="num"><?= e(t('reservations.delivered')) ?></th>
                        <th class="num"><?= e(t('reservations.remaining')) ?></th>
                        <?php if ($returned > 0): ?><th class="num"><?= e(t('credits.returned')) ?></th><?php endif; ?>
                        <?php if ($amounts): ?>
                        <th class="num"><?= e(t('fields.unit_price')) ?></th>
                        <th class="num"><?= e(t('fields.discount')) ?></th>
                        <th class="num"><?= e(t('fields.vat')) ?></th>
                        <th class="num"><?= e(t('reservations.line_total')) ?></th>
                        <?php endif; ?>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($lines as $i => $l): ?>
                        <tr>
                            <td class="sd-table__no"><?= e($i + 1) ?></td>
                            <td><a href="<?= e(url('/products/' . $l['product_id'])) ?>"><strong><?= e($l['product_name']) ?></strong></a><span class="cell-id__sub"><?= e($l['sku']) ?></span></td>
                            <td class="num nowrap"><?= e(format_qty($l['quantity'])) ?> <span class="muted"><?= e($l['unit']) ?></span></td>
                            <td class="num nowrap"><?= (float) $l['delivered_quantity'] > 0 ? e(format_qty($l['delivered_quantity'])) : '<span class="muted">—</span>' ?></td>
                            <td class="num nowrap"><?= (float) $l['remaining'] > 0 && !$cancelled ? '<strong>' . e(format_qty($l['remaining'])) . '</strong>' : '<span class="muted">—</span>' ?></td>
                            <?php if ($returned > 0): ?><td class="num nowrap"><?= (float) $l['returned_quantity'] > 0 ? e(format_qty($l['returned_quantity'])) : '<span class="muted">—</span>' ?></td><?php endif; ?>
                            <?php if ($amounts): ?>
                            <td class="num nowrap"><?= e(format_price($l)) ?><?php if (($note = price_rate_note($l)) !== ''): ?><span class="cell-id__sub"><?= e($note) ?></span><?php endif; ?></td>
                            <td class="num nowrap"><?= (float) $l['discount'] > 0 ? e(format_qty($l['discount'])) . ' %' : '<span class="muted">—</span>' ?></td>
                            <td class="num nowrap"><?= (float) $l['tax_rate'] > 0 ? e(format_qty($l['tax_rate'])) . ' %' : '<span class="muted">—</span>' ?></td>
                            <td class="num nowrap"><strong><?= e(format_money($l['line_total'])) ?></strong></td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="sd-sum">
                <div class="sd-sum__notes">
                    <?php if ($r['notes']): ?><p><span class="muted"><?= e(t('fields.notes')) ?> :</span> <?= e($r['notes']) ?></p><?php endif; ?>
                    <?php if ($r['cancel_reason']): ?><p><span class="muted"><?= e(t('fields.cancel_reason')) ?> :</span> <?= e($r['cancel_reason']) ?></p><?php endif; ?>
                </div>
                <?php if ($amounts): ?>
                <dl class="sd-totals sd-totals--plain">
                    <div><dt><?= e(t('invoices.total_gross')) ?></dt><dd><?= e(format_money($totals['gross'])) ?></dd></div>
                    <?php if ($totals['discount'] > 0): ?><div><dt><?= e(t('invoices.total_discount')) ?></dt><dd>− <?= e(format_money($totals['discount'])) ?></dd></div><?php endif; ?>
                    <div><dt><?= e(t('invoices.total_net')) ?></dt><dd><?= e(format_money($totals['net'])) ?></dd></div>
                    <?php if ($totals['tax'] > 0): ?><div><dt><?= e($totals['tax_label']) ?></dt><dd><?= e(format_money($totals['tax'])) ?></dd></div><?php endif; ?>
                    <div class="sd-totals__grand"><dt><?= e(t('invoices.total_ttc')) ?></dt><dd><?= e(format_money($totals['total'])) ?></dd></div>
                    <?php if (($native = price_total($lines, (float) $totals['total'])) !== ''): ?><div><dt><?= e(t('invoices.native_total')) ?></dt><dd><?= e($native) ?></dd></div><?php endif; ?>
                    <div><dt><?= e(t('invoices.total_paid')) ?></dt><dd><?= $totals['paid'] > 0 ? '− ' : '' ?><?= e(format_money($totals['paid'])) ?></dd></div>
                    <div class="sd-totals__due"><dt><?= e(t($totals['balance'] < 0 ? 'credits.refund' : 'invoices.balance')) ?></dt><dd><?= e(format_money(abs($totals['balance']))) ?></dd></div>
                </dl>
                <?php endif; ?>
            </div>
        </section>

        <?= $view->partial('partials/delivery_notes', ['r' => $r, 'deliveries' => $deliveries, 'canDeliver' => $canDeliver]) ?>

        <?php if ($canDeliver && $open && !$ready): ?>
        <section class="card sd-lines" id="sd-deliver">
            <div class="sd-lines__bar"><h2><i data-lucide="package-check"></i><?= e(t('reservations.deliver')) ?></h2></div>
            <div class="alert alert--warning"><i data-lucide="lock"></i><span><?= e(t('credit.error_unpaid')) ?></span></div>
        </section>
        <?php elseif ($canDeliver && $open): ?>
        <section class="card sd-lines" id="sd-deliver">
            <div class="sd-lines__bar"><h2><i data-lucide="package-check"></i><?= e(t('reservations.deliver')) ?></h2><span class="muted sd-lines__hint"><?= e(t('reservations.deliver_hint')) ?></span></div>
            <form method="post" action="<?= e(url("/reservations/$id/deliver")) ?>" data-live data-confirm-title="<?= e(t('reservations.deliver')) ?>"
                  data-confirm="<?= e(t('reservations.deliver_confirm', ['customer' => $r['customer_name']])) ?>">
                <?= csrf_field() ?>
                <div class="table-wrap">
                    <table class="table sd-table">
                        <thead><tr><th><?= e(t('fields.product_id')) ?></th><th class="num"><?= e(t('reservations.remaining')) ?></th><th class="num"><?= e(t('reservations.deliver_now')) ?></th></tr></thead>
                        <tbody>
                        <?php foreach ($lines as $l): if ((float) $l['remaining'] <= 0) { continue; } ?>
                            <tr>
                                <td><strong><?= e($l['product_name']) ?></strong><span class="cell-id__sub"><?= e($l['sku']) ?></span></td>
                                <td class="num nowrap"><?= e(format_qty($l['remaining'])) ?> <span class="muted"><?= e($l['unit']) ?></span></td>
                                <td class="num nowrap"><input class="input sd-in" inputmode="decimal" name="lines[<?= e($l['id']) ?>]" value="<?= e($input((float) $l['remaining'])) ?>" aria-label="<?= e($l['product_name']) ?>"> <span class="sd-unit muted"><?= e($l['unit']) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="sd-inline">
                    <div class="field"><label for="deliver-date"><?= e(t('fields.delivered_on')) ?></label><input id="deliver-date" type="date" name="delivered_on" class="input" value="<?= e($today) ?>" max="<?= e($today) ?>"></div>
                    <button type="submit" class="btn btn--primary"><i data-lucide="package-check"></i><?= e(t('reservations.deliver')) ?></button>
                </div>
            </form>
        </section>
        <?php endif; ?>

        <?php if ($credits !== [] && $amounts): ?>
        <section class="card sd-lines">
            <div class="sd-lines__bar"><h2><i data-lucide="undo-2"></i><?= e(t('credits.title')) ?> <span class="badge badge--muted"><?= e(count($credits)) ?></span></h2></div>
            <div class="table-wrap">
                <table class="table sd-table">
                    <thead><tr><th><?= e(t('fields.reference')) ?></th><th><?= e(t('js.date')) ?></th><th><?= e(t('fields.lines')) ?></th><th class="num"><?= e(t('js.amount')) ?></th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($credits as $c): ?>
                        <tr>
                            <td class="nowrap"><strong><?= e($c['reference']) ?></strong></td>
                            <td class="nowrap"><?= e(format_date($c['returned_on'])) ?></td>
                            <td><?= e(implode(' · ', array_map(static fn (array $x): string => $x['product_name'] . ' × ' . format_qty($x['quantity']) . ' ' . $x['unit'] . ' (' . t('stock_state.' . $x['state']) . ')', $c['lines']))) ?>
                                <span class="cell-id__sub"><?= e($c['reason']) ?></span></td>
                            <td class="num nowrap"><strong>− <?= e(format_money($c['amount'])) ?></strong></td>
                            <td class="num"><button type="button" class="btn btn--sm" data-doc-pdf="credit-<?= e($c['id']) ?>"><i data-lucide="file-text"></i><?= e(t('deliveries.pdf')) ?></button></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php endif; ?>

        <?php if ($waiting !== [] || $answered !== []): ?>
        <section class="card sd-lines" id="sd-returns">
            <div class="sd-lines__bar"><h2><i data-lucide="hourglass"></i><?= e(t('returns.on_reservation')) ?></h2></div>
            <?php foreach ($waiting as $q) { echo $view->partial('returns/_item', ['q' => $q, 'canDecide' => $canReturn, 'userId' => $userId, 'amounts' => $amounts, 'list' => false]); } ?>
            <?php foreach ($answered as $q): ?>
            <p class="ex-item__note"><?= badge($q['status'] === 'approved' ? 'success' : 'danger', t('exit_state.' . $q['status'])) ?> <strong><?= e($q['reference']) ?></strong>
                <?= e(implode(', ', array_map(static fn (array $l): string => $l['product_name'] . ' × ' . format_qty($l['quantity']), $q['lines']))) ?>
                <span class="muted"><?= e(implode(' · ', array_filter([$q['decision_note'], $q['decider'], format_date($q['decided_at'], true)]))) ?></span></p>
            <?php endforeach; ?>
        </section>
        <?php endif; ?>

        <?php if ($canDeliver && !$cancelled && $returnable > 0): ?>
        <details class="card sd-lines sd-return">
            <summary><i data-lucide="undo-2"></i><?= e(t('credits.new')) ?><span class="muted sd-lines__hint"><?= e(t($canReturn ? 'credits.new_hint' : 'returns.new_hint')) ?></span></summary>
            <form method="post" action="<?= e(url("/reservations/$id/return")) ?>" data-live data-confirm-title="<?= e(t('credits.new')) ?>"
                  data-confirm="<?= e(t($canReturn ? 'credits.confirm' : 'returns.confirm', ['customer' => $r['customer_name']])) ?>">
                <?= csrf_field() ?>
                <div class="table-wrap">
                    <table class="table sd-table">
                        <thead><tr><th><?= e(t('fields.product_id')) ?></th><th class="num"><?= e(t('credits.returnable')) ?></th><th class="num"><?= e(t('credits.returned')) ?></th></tr></thead>
                        <tbody>
                        <?php foreach ($lines as $l): if ((float) $l['returnable'] <= 0) { continue; } ?>
                            <tr>
                                <td><strong><?= e($l['product_name']) ?></strong><span class="cell-id__sub"><?= e($l['sku']) ?></span></td>
                                <td class="num nowrap"><?= e(format_qty($l['returnable'])) ?> <span class="muted"><?= e($l['unit']) ?></span></td>
                                <td class="num nowrap"><input class="input sd-in" inputmode="decimal" name="lines[<?= e($l['id']) ?>]" placeholder="0" aria-label="<?= e($l['product_name']) ?>"> <span class="sd-unit muted"><?= e($l['unit']) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="sd-inline">
                    <div class="field sd-inline__grow"><label for="return-reason" class="required"><?= e(t('fields.return_reason')) ?></label><input id="return-reason" name="reason" class="input" maxlength="255" required></div>
                    <div class="field"><label for="return-state"><?= e(t('fields.return_state')) ?></label>
                        <select id="return-state" name="state" class="input"><option value="good"><?= e(t('stock_state.good')) ?></option><option value="bad"><?= e(t('stock_state.bad')) ?></option></select></div>
                    <div class="field"><label for="return-date"><?= e(t('fields.returned_on')) ?></label><input id="return-date" type="date" name="returned_on" class="input" value="<?= e($today) ?>" max="<?= e($today) ?>"></div>
                    <button type="submit" class="btn btn--primary"><i data-lucide="undo-2"></i><?= e(t($canReturn ? 'credits.save' : 'returns.send')) ?></button>
                </div>
            </form>
        </details>
        <?php endif; ?>
    </div>

    <div class="sd-show__side">
        <?php if (!$amounts) { echo $view->partial('partials/payment_proof', ['r' => $r, 'payments' => $payments]); } ?>

        <?php if ($amounts): ?>
        <section class="card sd-side" id="sd-payments">
            <h2><i data-lucide="hand-coins"></i><?= e(t('invoices.payments')) ?><?php if ($payments !== []): ?> <span class="badge badge--muted"><?= e(count($payments)) ?></span><?php endif; ?></h2>
            <?= $view->partial('reservations/payments', ['r' => $r, 'payments' => $payments, 'balance' => $balance, 'canPay' => $canPay && !$cancelled && $balance > 0, 'invoiceId' => null, 'currencies' => $currencies, 'currencyStates' => $currencyStates, 'rates' => $rates]) ?>
        </section>
        <?php endif; ?>

        <section class="card sd-side">
            <h2><i data-lucide="info"></i><?= e(t('products.details')) ?></h2>
            <dl class="dl">
                <dt><?= e(t('fields.customer_id')) ?></dt><dd><?= e($r['customer_name']) ?><?= $r['customer_phone'] ? ' · ' . e($r['customer_phone']) : '' ?></dd>
                <?php if ($r['customer_ref']): ?><dt><?= e(t('fields.customer_ref')) ?></dt><dd><?= e($r['customer_ref']) ?></dd><?php endif; ?>
                <dt><?= e(t('fields.warehouse_id')) ?></dt><dd><?= e($r['warehouse_name']) ?></dd>
                <dt><?= e(t('fields.reserved_on')) ?></dt><dd><?= e(format_date($r['reserved_on'])) ?></dd>
                <?php if ($r['due_on']): ?><dt><?= e(t('fields.due_on')) ?></dt><dd><?= e(format_date($r['due_on'])) ?></dd><?php endif; ?>
                <?php if ($amounts): ?><dt><?= e(t('entity.invoice')) ?></dt><dd><?= $r['invoice_id'] !== null ? '<a href="' . e(url('/invoices/' . $r['invoice_id'])) . '">' . e($r['invoice_reference']) . '</a>' : '<span class="muted">' . e(t('invoices.none')) . '</span>' ?></dd><?php endif; ?>
                <dt><?= e(t('js.user')) ?></dt><dd><?= e($r['user_name'] ?? '—') ?> · <?= e(format_date($r['created_at'], true)) ?></dd>
            </dl>
        </section>

        <?= $view->partial('partials/credit_delivery', ['r' => $r, 'canCredit' => $canCredit, 'invoiceId' => null]) ?>
        <?php if ($canManage && $open && $delivered <= 0): ?>
        <details class="card sd-side sd-fold" id="sd-cancel"<?= field_error('cancel_reason') ? ' open' : '' ?>>
            <summary><i data-lucide="ban"></i><?= e(t('reservations.cancel')) ?></summary>
            <p class="muted sd-side__hint"><?= e(t($totals['paid'] > 0 ? 'reservations.cancel_hint_paid' : 'reservations.cancel_hint')) ?></p>
            <form method="post" action="<?= e(url("/reservations/$id/cancel")) ?>" class="form" data-live data-confirm-kind="delete" data-confirm-title="<?= e(t('reservations.cancel')) ?>"
                  data-confirm="<?= e(t('reservations.cancel_confirm', ['reference' => $r['reference']])) ?>">
                <?= csrf_field() ?>
                <?= $view->partial('partials/field', ['name' => 'cancel_reason', 'labelKey' => 'fields.cancel_reason', 'value' => old('cancel_reason'), 'required' => true, 'attrs' => ['maxlength' => 255]]) ?>
                <div class="form-actions"><button type="submit" class="btn btn--danger"><i data-lucide="ban"></i><?= e(t('reservations.cancel')) ?></button></div>
            </form>
        </details>
        <?php endif; ?>
    </div>
</div>
<script type="application/json" id="documents-pdf"><?= json_for_html($docs) ?></script>
</div>
