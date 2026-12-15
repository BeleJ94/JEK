<?php
/**
 * Bon de transfert entre sites : trajet, articles envoyés et reçus, puis la réception (site d'arrivée) ou l'annulation
 * (site d'origine) tant que le bon est en transit. Le PDF accompagne la marchandise.
 *
 * @var array $t bon  @var list<array> $lines  @var list<array> $movements  @var bool $costs  @var array $pdf
 * @var bool $canReceive  @var bool $canCancel
 */
$view->share('pageScripts', ['js/invoice.js']);
$id = (int) $t['id'];
$status = (string) $t['status'];
$pdf['company'] = $company;
$gap = static fn (array $l): float => $l['received_quantity'] !== null ? round((float) $l['quantity'] - (float) $l['received_quantity'], 3) : 0.0;
$hasGap = array_filter($lines, static fn (array $l): bool => $gap($l) > 0) !== [];
$tone = ['transit' => 'warning', 'received' => $hasGap ? 'danger' : 'success', 'cancelled' => 'muted'][$status];
$value = array_sum(array_map(static fn (array $l): float => (float) $l['quantity'] * (float) $l['unit_cost'], $lines));
$oldLines = (array) old('lines', []);
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="truck"></i></span>
        <div>
            <h1><?= e($t['reference']) ?> <?= badge($tone, t('transfer_state.' . ($status === 'received' && $hasGap ? 'gap' : $status))) ?></h1>
            <div class="page-title__meta">
                <span><i data-lucide="map-pin"></i><?= e($t['from_site']) ?> → <?= e($t['to_site']) ?></span>
                <span><i data-lucide="calendar"></i><?= e(format_date($t['shipped_on'])) ?></span>
                <?php if ($t['carrier']): ?><span><i data-lucide="user-round"></i><?= e($t['carrier']) ?></span><?php endif; ?>
            </div>
        </div>
    </div>
    <div class="page-header__actions">
        <a class="btn" href="<?= e(url('/transfers')) ?>"><i data-lucide="arrow-left"></i><?= e(t('nav.transfers')) ?></a>
        <button type="button" class="btn btn--primary" data-doc-pdf="transfer"><i data-lucide="file-text"></i><?= e(t('transfers.print')) ?></button>
    </div>
</div>

<div class="grid grid--main-side sd-show">
    <section class="card sd-paper">
        <header class="sd-paper__head">
            <div><img class="sd-paper__logo" src="<?= e(asset('img/logo.png')) ?>" alt="<?= e($company) ?>"><p class="muted"><?= e($t['from_site'] . ' · ' . $t['from_name']) ?></p></div>
            <div class="sd-paper__ref">
                <p class="sd-paper__word"><?= e(t('transfers.document')) ?></p>
                <p class="sd-paper__number"><?= e($t['reference']) ?></p>
            </div>
        </header>
        <div class="sd-paper__parties tr-route">
            <div>
                <h3><?= e(t('js.transfer_from')) ?></h3>
                <p><strong><?= e($t['from_site']) ?></strong><br><?= e($t['from_name']) ?></p>
            </div>
            <div class="tr-route__arrow" aria-hidden="true"><i data-lucide="arrow-right"></i></div>
            <div>
                <h3><?= e(t('js.transfer_to')) ?></h3>
                <p><strong><?= e($t['to_site']) ?></strong><br><?= e($t['to_name']) ?></p>
            </div>
            <dl class="dl">
                <dt><?= e(t('transfers.shipped_on')) ?></dt><dd><?= e(format_date($t['shipped_on'])) ?></dd>
                <?php if ($t['received_on']): ?><dt><?= e(t('transfers.received_on')) ?></dt><dd><?= e(format_date($t['received_on'])) ?></dd><?php endif; ?>
                <dt><?= e(t('vouchers.goods_state')) ?></dt><dd><?= e(t('stock_state.' . $t['state'])) ?></dd>
            </dl>
        </div>

        <?php if ($canReceive): ?><form method="post" action="<?= e(url("/transfers/$id/receive")) ?>" id="tr-receive" data-confirm-title="<?= e(t('transfers.receive') . ' · ' . $t['reference']) ?>"><?= csrf_field() ?><?php endif; ?>
        <div class="table-wrap">
            <table class="table sd-table">
                <thead><tr>
                    <th class="sd-table__no">#</th>
                    <th><?= e(t('fields.product_id')) ?></th>
                    <th class="num"><?= e(t('transfers.sent')) ?></th>
                    <th class="num"><?= e(t('transfers.received')) ?></th>
                    <th class="num"><?= e(t('transfers.gap')) ?></th>
                    <?php if ($costs): ?><th class="num"><?= e(t('vouchers.amount')) ?></th><?php endif; ?>
                </tr></thead>
                <tbody>
                <?php foreach ($lines as $i => $l): ?>
                    <tr>
                        <td class="sd-table__no"><?= e($i + 1) ?></td>
                        <td><a href="<?= e(url('/products/' . $l['product_id'])) ?>"><strong><?= e($l['product_name']) ?></strong></a><span class="cell-id__sub"><?= e($l['sku']) ?></span></td>
                        <td class="num nowrap"><strong><?= e(format_qty($l['quantity'])) ?></strong> <span class="muted"><?= e($l['unit']) ?></span></td>
                        <td class="num nowrap">
                            <?php if ($canReceive): ?>
                                <input type="number" class="input tr-qty" name="lines[<?= e($l['id']) ?>]" min="0" max="<?= e((float) $l['quantity']) ?>" step="any"
                                       value="<?= e($oldLines[$l['id']] ?? (float) $l['quantity']) ?>" aria-label="<?= e(t('transfers.received') . ' · ' . $l['product_name']) ?>">
                            <?php elseif ($l['received_quantity'] !== null): ?>
                                <?= e(format_qty($l['received_quantity'])) ?> <span class="muted"><?= e($l['unit']) ?></span>
                            <?php else: ?><span class="muted">—</span><?php endif; ?>
                        </td>
                        <td class="num nowrap"><?= $gap($l) > 0 ? '<strong class="qty qty--out">−' . e(format_qty($gap($l))) . '</strong>' : '<span class="muted">—</span>' ?></td>
                        <?php if ($costs): ?><td class="num nowrap"><?= e(format_money((float) $l['quantity'] * (float) $l['unit_cost'])) ?></td><?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if (field_error('lines')): ?><p class="error"><?= e(field_error('lines')) ?></p><?php endif; ?>
        <div class="sd-sum">
            <div class="sd-sum__notes">
                <?php foreach (array_filter([$t['notes'], $t['receipt_notes'] ? t('transfers.receipt_notes') . ' : ' . $t['receipt_notes'] : null, $t['cancel_reason'] ? t('transfers.cancel_reason') . ' : ' . $t['cancel_reason'] : null]) as $note): ?>
                    <p><?= e($note) ?></p>
                <?php endforeach; ?>
                <p class="muted"><?= e(t('transfers.sign_note')) ?></p>
            </div>
            <dl class="sd-totals sd-totals--plain">
                <div><dt><?= e(t('vouchers.items')) ?></dt><dd><?= e(count($lines)) ?></dd></div>
                <?php if ($costs): ?><div><dt><?= e(t('vouchers.value')) ?></dt><dd><?= e(format_money($value)) ?></dd></div><?php endif; ?>
                <div class="sd-totals__due"><dt><?= e(t('deliveries.total_qty')) ?></dt><dd><?= e(format_qty($t['quantity'])) ?></dd></div>
            </dl>
        </div>
        <?php if ($canReceive): ?></form><?php endif; ?>
    </section>

    <div class="sd-show__side">
        <?php if ($canReceive): ?>
        <section class="card sd-side">
            <h2><i data-lucide="package-check"></i><?= e(t('transfers.receive')) ?></h2>
            <p class="muted sd-side__hint"><?= e(t('transfers.receive_hint')) ?></p>
            <div class="field">
                <label for="tr-received-on" class="required"><?= e(t('transfers.received_on')) ?></label>
                <input id="tr-received-on" form="tr-receive" type="date" name="received_on" class="input" required value="<?= e(old('received_on', date('Y-m-d'))) ?>" min="<?= e($t['shipped_on']) ?>" max="<?= e(date('Y-m-d')) ?>">
                <?php if (field_error('received_on')): ?><span class="error"><?= e(field_error('received_on')) ?></span><?php endif; ?>
            </div>
            <div class="field">
                <label for="tr-notes"><?= e(t('transfers.receipt_notes')) ?></label>
                <textarea id="tr-notes" form="tr-receive" name="notes" class="input" maxlength="255" rows="2" placeholder="<?= e(t('transfers.receipt_notes_hint')) ?>"><?= e(old('notes')) ?></textarea>
                <?php if (field_error('notes')): ?><span class="error"><?= e(field_error('notes')) ?></span><?php endif; ?>
            </div>
            <button type="submit" form="tr-receive" class="btn btn--primary sd-payform__go"><i data-lucide="package-check"></i><?= e(t('transfers.receive_go')) ?></button>
        </section>
        <?php elseif ($status === 'transit'): ?>
        <section class="card sd-side">
            <h2><i data-lucide="hourglass"></i><?= e(t('transfer_state.transit')) ?></h2>
            <p class="muted sd-side__hint"><?= e(t('transfers.waiting', ['site' => $t['to_site']])) ?></p>
        </section>
        <?php endif; ?>

        <?php if ($canCancel): ?>
        <section class="card sd-side">
            <h2><i data-lucide="undo-2"></i><?= e(t('transfers.cancel')) ?></h2>
            <p class="muted sd-side__hint"><?= e(t('transfers.cancel_hint', ['warehouse' => $t['from_name']])) ?></p>
            <form method="post" action="<?= e(url("/transfers/$id/cancel")) ?>" data-confirm-title="<?= e(t('transfers.cancel') . ' · ' . $t['reference']) ?>">
                <?= csrf_field() ?>
                <div class="field">
                    <label for="tr-reason" class="required"><?= e(t('transfers.cancel_reason')) ?></label>
                    <input id="tr-reason" name="reason" class="input" maxlength="255" required value="<?= e(old('reason')) ?>">
                    <?php if (field_error('reason')): ?><span class="error"><?= e(field_error('reason')) ?></span><?php endif; ?>
                </div>
                <button type="submit" class="btn sd-payform__go"><i data-lucide="undo-2"></i><?= e(t('transfers.cancel_go')) ?></button>
            </form>
        </section>
        <?php endif; ?>

        <section class="card sd-side">
            <h2><i data-lucide="history"></i><?= e(t('transfers.history')) ?></h2>
            <dl class="dl">
                <dt><?= e(t('transfers.shipped_by')) ?></dt><dd><?= e($t['user_name'] ?? '—') ?> · <?= e(format_date($t['created_at'], true)) ?></dd>
                <?php if ($t['received_at']): ?><dt><?= e(t('transfers.received_by')) ?></dt><dd><?= e($t['receiver_name'] ?? '—') ?> · <?= e(format_date($t['received_at'], true)) ?></dd><?php endif; ?>
                <?php if ($t['cancelled_at']): ?><dt><?= e(t('transfers.cancelled_by')) ?></dt><dd><?= e($t['canceller_name'] ?? '—') ?> · <?= e(format_date($t['cancelled_at'], true)) ?></dd><?php endif; ?>
            </dl>
            <ul class="pf-list tr-moves">
                <?php foreach ($movements as $m): ?>
                    <li><span><strong><?= e($m['product_name']) ?></strong><small class="muted"><?= e($m['reference'] . ' · ' . $m['warehouse_name'] . ' · ' . format_date($m['moved_on'])) ?></small></span>
                        <span class="nowrap qty qty--<?= $m['type'] === 'in' ? 'in' : 'out' ?>"><?= $m['type'] === 'in' ? '+' : '−' ?><?= e(format_qty($m['quantity'])) ?></span></li>
                <?php endforeach; ?>
            </ul>
        </section>
    </div>
</div>
<script type="application/json" id="documents-pdf"><?= json_for_html(['transfer' => $pdf]) ?></script>
