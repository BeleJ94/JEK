<?php
/**
 * Fiche d'un bon de livraison : ce qui a été remis, le PDF à faire signer par le client, puis le dépôt du bon signé
 * (accusé de réception). Les autres bons de la même réservation sont rappelés à côté.
 *
 * @var array $d bon  @var array $r réservation  @var list<array> $lines  @var list<array> $others autres bons de la réservation
 * @var array $pdf contenu du PDF  @var bool $canManage  @var int|float $maxMb
 */
$view->share('pageScripts', ['js/invoice.js']);
$id = (int) $d['id'];
$signed = $d['signed_at'] !== null;
$pdf['company'] = $company;
$total = array_sum(array_map(static fn (array $l): float => (float) $l['quantity'], $lines));
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="truck"></i></span>
        <div>
            <h1><?= e($d['reference']) ?> <?= badge($signed ? 'success' : 'warning', t('delivery_state.' . ($signed ? 'signed' : 'unsigned'))) ?></h1>
            <div class="page-title__meta">
                <span><i data-lucide="contact"></i><?= e($d['customer_name']) ?></span>
                <span><i data-lucide="calendar"></i><?= e(format_date($d['delivered_on'])) ?></span>
                <span><i data-lucide="bookmark-check"></i><a href="<?= e(url('/reservations/' . $r['id'])) ?>"><?= e($r['reference']) ?></a></span>
            </div>
        </div>
    </div>
    <div class="page-header__actions">
        <?php if ($currentUser->can('deliveries.view')): ?>
        <a class="btn" href="<?= e(url('/deliveries')) ?>"><i data-lucide="arrow-left"></i><?= e(t('nav.deliveries')) ?></a>
        <?php else: ?>
        <a class="btn" href="<?= e(url('/reservations/' . $r['id'])) ?>"><i data-lucide="arrow-left"></i><?= e($r['reference']) ?></a>
        <?php endif; ?>
        <button type="button" class="btn btn--primary" data-doc-pdf="delivery"><i data-lucide="file-text"></i><?= e(t('deliveries.print')) ?></button>
    </div>
</div>

<ol class="sd-steps">
    <li class="is-done"><i data-lucide="package-check"></i><span><strong><?= e(t('deliveries.step_delivered')) ?></strong><small><?= e(format_date($d['delivered_on'])) ?></small></span></li>
    <li class="<?= $signed ? 'is-done' : 'is-next' ?>"><i data-lucide="pen-line"></i><span><strong><?= e(t('deliveries.step_sign')) ?></strong><small><?= e(t('deliveries.step_sign_hint')) ?></small></span></li>
    <li class="<?= $signed ? 'is-done' : '' ?>"><i data-lucide="upload"></i><span><strong><?= e(t('deliveries.step_upload')) ?></strong><small><?= e($signed ? format_date($d['signed_at'], true) : t('delivery_state.unsigned')) ?></small></span></li>
</ol>

<div class="grid grid--main-side sd-show">
    <section class="card sd-paper">
        <header class="sd-paper__head">
            <div><img class="sd-paper__logo" src="<?= e(asset('img/logo.png')) ?>" alt="<?= e($company) ?>"><p class="muted"><?= e($d['warehouse_name']) ?></p></div>
            <div class="sd-paper__ref">
                <p class="sd-paper__word"><?= e(t('deliveries.word')) ?></p>
                <p class="sd-paper__number"><?= e($d['reference']) ?></p>
            </div>
        </header>
        <div class="sd-paper__parties">
            <div>
                <h3><?= e(t('deliveries.delivered_to')) ?></h3>
                <p><strong><?= e($r['customer_name']) ?></strong></p>
                <?php foreach (array_filter([$r['customer_contact'], $r['customer_phone'], $r['customer_address']]) as $line): ?><p class="muted"><?= e($line) ?></p><?php endforeach; ?>
            </div>
            <dl class="dl">
                <dt><?= e(t('fields.delivered_on')) ?></dt><dd><?= e(format_date($d['delivered_on'])) ?></dd>
                <dt><?= e(t('entity.reservation')) ?></dt><dd><?= e($r['reference']) ?></dd>
                <?php if ($r['invoice_reference']): ?><dt><?= e(t('entity.invoice')) ?></dt><dd><a href="<?= e(url('/invoices/' . $r['invoice_id'])) ?>"><?= e($r['invoice_reference']) ?></a></dd><?php endif; ?>
                <?php if ($d['proof']): ?><dt><?= e(t('receipts.proof')) ?></dt><dd><?= e($d['proof']) ?></dd><?php endif; ?>
                <?php if ($r['customer_ref']): ?><dt><?= e(t('fields.customer_ref')) ?></dt><dd><?= e($r['customer_ref']) ?></dd><?php endif; ?>
            </dl>
        </div>
        <div class="table-wrap">
            <table class="table sd-table">
                <thead><tr>
                    <th class="sd-table__no">#</th>
                    <th><?= e(t('fields.product_id')) ?></th>
                    <th class="num"><?= e(t('deliveries.ordered')) ?></th>
                    <th class="num"><?= e(t('deliveries.this_note')) ?></th>
                    <th class="num"><?= e(t('deliveries.delivered_total')) ?></th>
                    <th class="num"><?= e(t('reservations.remaining')) ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($lines as $i => $l): $left = (float) $l['ordered'] - (float) $l['delivered_total']; ?>
                    <tr>
                        <td class="sd-table__no"><?= e($i + 1) ?></td>
                        <td><strong><?= e($l['product_name']) ?></strong><span class="cell-id__sub"><?= e($l['sku']) ?></span></td>
                        <td class="num nowrap"><?= e(format_qty($l['ordered'])) ?> <span class="muted"><?= e($l['unit']) ?></span></td>
                        <td class="num nowrap"><strong><?= e(format_qty($l['quantity'])) ?></strong> <span class="muted"><?= e($l['unit']) ?></span></td>
                        <td class="num nowrap"><?= e(format_qty($l['delivered_total'])) ?></td>
                        <td class="num nowrap"><?= $left > 0 ? e(format_qty($left)) : '<span class="muted">—</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="sd-sum">
            <div class="sd-sum__notes"><p class="muted"><?= e(t('deliveries.sign_note')) ?></p></div>
            <dl class="sd-totals sd-totals--plain">
                <div><dt><?= e(t('deliveries.items')) ?></dt><dd><?= e(count($lines)) ?></dd></div>
                <div class="sd-totals__due"><dt><?= e(t('deliveries.total_qty')) ?></dt><dd><?= e(format_qty($total)) ?></dd></div>
            </dl>
        </div>
    </section>

    <div class="sd-show__side">
        <section class="card sd-side">
            <h2><i data-lucide="file-check-2"></i><?= e(t('deliveries.signed_note')) ?></h2>
            <?php if ($signed): ?>
                <dl class="dl">
                    <?php if ($d['received_by']): ?><dt><?= e(t('fields.received_by')) ?></dt><dd><?= e($d['received_by']) ?></dd><?php endif; ?>
                    <dt><?= e(t('deliveries.uploaded')) ?></dt><dd><?= e(format_date($d['signed_at'], true)) ?><?= $d['signed_by_name'] ? ' · ' . e($d['signed_by_name']) : '' ?></dd>
                    <dt><?= e(t('deliveries.file')) ?></dt><dd><?= e($d['signed_name']) ?></dd>
                </dl>
                <p class="sd-side__go"><a class="btn btn--primary" href="<?= e(url("/deliveries/$id/signed")) ?>" target="_blank" rel="noopener" data-file-preview data-file-name="<?= e($d['signed_name']) ?>" data-file-title="<?= e(t('deliveries.view_signed') . ' · ' . $d['reference']) ?>"><i data-lucide="eye"></i><?= e(t('deliveries.view_signed')) ?></a></p>
            <?php else: ?>
                <p class="muted sd-side__hint"><?= e(t('deliveries.unsigned_hint')) ?></p>
            <?php endif; ?>

            <?php if ($canManage): ?>
            <form method="post" action="<?= e(url("/deliveries/$id/sign")) ?>" enctype="multipart/form-data" class="sd-upload">
                <?= csrf_field() ?>
                <div class="field">
                    <label for="signed-file" class="required"><?= e(t($signed ? 'deliveries.replace_file' : 'deliveries.choose_file')) ?></label>
                    <input id="signed-file" type="file" name="signed_file" class="input" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required>
                    <span class="hint"><?= e(t('deliveries.file_hint', ['max' => (string) $maxMb])) ?></span>
                    <?php if (field_error('signed_file')): ?><span class="error"><?= e(field_error('signed_file')) ?></span><?php endif; ?>
                </div>
                <div class="field">
                    <label for="received-by"><?= e(t('fields.received_by')) ?></label>
                    <input id="received-by" name="received_by" class="input" maxlength="120" value="<?= e(old('received_by', $d['received_by'])) ?>" placeholder="<?= e(t('deliveries.received_by_placeholder')) ?>">
                    <?php if (field_error('received_by')): ?><span class="error"><?= e(field_error('received_by')) ?></span><?php endif; ?>
                </div>
                <button type="submit" class="btn<?= $signed ? '' : ' btn--primary' ?> sd-payform__go"><i data-lucide="upload"></i><?= e(t($signed ? 'deliveries.replace' : 'deliveries.upload')) ?></button>
            </form>
            <?php endif; ?>
        </section>

        <section class="card sd-side">
            <h2><i data-lucide="info"></i><?= e(t('products.details')) ?></h2>
            <dl class="dl">
                <dt><?= e(t('entity.reservation')) ?></dt><dd><a href="<?= e(url('/reservations/' . $r['id'])) ?>"><?= e($r['reference']) ?></a> · <?= e(t('reservation_status.' . $r['status'])) ?></dd>
                <dt><?= e(t('fields.warehouse_id')) ?></dt><dd><?= e($d['warehouse_name']) ?></dd>
                <dt><?= e(t('js.user')) ?></dt><dd><?= e($d['user_name'] ?? '—') ?> · <?= e(format_date($d['created_at'], true)) ?></dd>
            </dl>
        </section>

        <?php if ($others !== []): ?>
        <section class="card sd-side">
            <h2><i data-lucide="truck"></i><?= e(t('deliveries.others')) ?> <span class="badge badge--muted"><?= e(count($others)) ?></span></h2>
            <ul class="sd-pay">
                <?php foreach ($others as $o): ?>
                    <li>
                        <span><a href="<?= e(url('/deliveries/' . $o['id'])) ?>"><strong><?= e($o['reference']) ?></strong></a><small class="muted"><?= e(format_date($o['delivered_on'])) ?></small></span>
                        <?= badge($o['signed_at'] !== null ? 'success' : 'warning', t('delivery_state.' . ($o['signed_at'] !== null ? 'signed' : 'unsigned'))) ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
        <?php endif; ?>
    </div>
</div>
<script type="application/json" id="documents-pdf"><?= json_for_html(['delivery' => $pdf]) ?></script>
