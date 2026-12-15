<?php
/**
 * Fiche d'un bon de stock : les articles mouvementés, le PDF à imprimer et faire signer, puis le dépôt du
 * justificatif (bon signé ou pièce du fournisseur).
 *
 * @var array $v bon  @var list<array> $lines mouvements du bon  @var bool $costs afficher coût et montant (bon d'entrée)
 * @var array $pdf contenu du PDF  @var bool $canManage  @var int|float $maxMb
 */
$view->share('pageScripts', ['js/invoice.js']);
$id = (int) $v['id'];
$type = (string) $v['type'];
$signed = $v['signed_at'] !== null;
$pdf['company'] = $company;
$icons = ['in' => 'arrow-down-to-line', 'out' => 'arrow-up-from-line', 'transfer' => 'arrow-left-right', 'adjust' => 'clipboard-check', 'downgrade' => 'trending-down', 'restore' => 'wrench'];
$tones = ['in' => 'success', 'out' => 'warning', 'transfer' => 'info', 'adjust' => 'neutral', 'downgrade' => 'danger', 'restore' => 'info'];
// Signe vu du stock touché : une sortie ou un écart négatif le diminue.
$signedQty = static function (array $l) use ($type): string {
    $q = (float) $l['quantity'];
    $sign = $type === 'transfer' ? '⇄ ' : ($type === 'out' || $type === 'downgrade' || ($type === 'adjust' && $q < 0) ? '−' : '+');

    return $sign . format_qty(abs($q));
};
$total = array_sum(array_map(static fn (array $l): float => abs((float) $l['quantity']), $lines));
$value = array_sum(array_map(static fn (array $l): float => round(abs((float) $l['quantity']) * (float) $l['unit_cost'], 2), $lines));
$reason = in_array($type, ['in', 'out', 'downgrade', 'restore'], true) ? t('movement_reason.' . $v['reason']) : null;
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="<?= e($icons[$type] ?? 'file-stack') ?>"></i></span>
        <div>
            <h1><?= e($v['reference']) ?> <?= badge($tones[$type] ?? 'neutral', t('voucher_type.' . $type)) ?> <?= badge($signed ? 'success' : 'warning', t('voucher_state.' . ($signed ? 'signed' : 'unsigned'))) ?></h1>
            <div class="page-title__meta">
                <span><i data-lucide="warehouse"></i><?= e($v['warehouse_name']) ?><?= $v['to_warehouse_name'] ? ' → ' . e($v['to_warehouse_name']) : '' ?></span>
                <span><i data-lucide="calendar"></i><?= e(format_date($v['moved_on'])) ?></span>
                <?php if ($v['supplier_name']): ?><span><i data-lucide="truck"></i><?= e($v['supplier_name']) ?></span><?php endif; ?>
            </div>
        </div>
    </div>
    <div class="page-header__actions">
        <a class="btn" href="<?= e(url('/vouchers')) ?>"><i data-lucide="arrow-left"></i><?= e(t('nav.vouchers')) ?></a>
        <button type="button" class="btn btn--primary" data-doc-pdf="voucher"><i data-lucide="file-text"></i><?= e(t('vouchers.print')) ?></button>
    </div>
</div>

<div class="grid grid--main-side sd-show">
    <section class="card sd-paper">
        <header class="sd-paper__head">
            <div><img class="sd-paper__logo" src="<?= e(asset('img/logo.png')) ?>" alt="<?= e($company) ?>"><p class="muted"><?= e($v['warehouse_name']) ?></p></div>
            <div class="sd-paper__ref">
                <p class="sd-paper__word"><?= e(t('voucher_type.' . $type)) ?></p>
                <p class="sd-paper__number"><?= e($v['reference']) ?></p>
            </div>
        </header>
        <div class="sd-paper__parties">
            <div>
                <?php if ($type === 'transfer'): ?>
                    <h3><?= e(t('vouchers.route')) ?></h3>
                    <p><strong><?= e($v['warehouse_name']) ?> → <?= e($v['to_warehouse_name']) ?></strong></p>
                <?php elseif ($v['supplier_name']): ?>
                    <h3><?= e(t('fields.supplier_id')) ?></h3>
                    <p><strong><?= e($v['supplier_name']) ?></strong></p>
                <?php else: ?>
                    <h3><?= e(t('fields.warehouse_id')) ?></h3>
                    <p><strong><?= e($v['warehouse_name']) ?></strong></p>
                <?php endif; ?>
                <?php if ($v['notes']): ?><p class="muted"><?= e($v['notes']) ?></p><?php endif; ?>
            </div>
            <dl class="dl">
                <dt><?= e(t('fields.moved_on')) ?></dt><dd><?= e(format_date($v['moved_on'])) ?></dd>
                <?php if ($reason !== null): ?><dt><?= e(t('fields.reason')) ?></dt><dd><?= e($reason) ?></dd><?php endif; ?>
                <dt><?= e(t('vouchers.goods_state')) ?></dt><dd><?= e(t('stock_state.' . $v['state'])) ?></dd>
                <?php if ($v['document']): ?><dt><?= e(t('fields.document')) ?></dt><dd><?= e($v['document']) ?></dd><?php endif; ?>
            </dl>
        </div>
        <div class="table-wrap">
            <table class="table sd-table">
                <thead><tr>
                    <th class="sd-table__no">#</th>
                    <th><?= e(t('fields.product_id')) ?></th>
                    <th class="num"><?= e(t($type === 'adjust' ? 'vouchers.gap' : 'fields.quantity')) ?></th>
                    <?php if ($costs): ?><th class="num"><?= e(t('fields.unit_cost')) ?></th><th class="num"><?= e(t('vouchers.amount')) ?></th><?php endif; ?>
                    <th class="num"><?= e(t('js.balance_after')) ?></th>
                    <th><?= e(t('vouchers.movement')) ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($lines as $i => $l): ?>
                    <tr>
                        <td class="sd-table__no"><?= e($i + 1) ?></td>
                        <td><a href="<?= e(url('/products/' . $l['product_id'])) ?>"><strong><?= e($l['product_name']) ?></strong></a><span class="cell-id__sub"><?= e($l['sku']) ?></span></td>
                        <td class="num nowrap"><strong><?= e($signedQty($l)) ?></strong> <span class="muted"><?= e($l['unit']) ?></span></td>
                        <?php if ($costs): ?>
                            <td class="num nowrap"><?= e(format_money($l['unit_cost'])) ?></td>
                            <td class="num nowrap"><?= e(format_money(abs((float) $l['quantity']) * (float) $l['unit_cost'])) ?></td>
                        <?php endif; ?>
                        <td class="num nowrap"><?= e(format_qty($l['balance_after'])) ?></td>
                        <td class="nowrap muted small"><?= e($l['reference']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="sd-sum">
            <div class="sd-sum__notes"><p class="muted"><?= e(t('vouchers.sign_note')) ?></p></div>
            <dl class="sd-totals sd-totals--plain">
                <div><dt><?= e(t('vouchers.items')) ?></dt><dd><?= e(count($lines)) ?></dd></div>
                <?php if ($costs): ?><div><dt><?= e(t('vouchers.value')) ?></dt><dd><?= e(format_money($value)) ?></dd></div><?php endif; ?>
                <div class="sd-totals__due"><dt><?= e(t('deliveries.total_qty')) ?></dt><dd><?= e(format_qty($total)) ?></dd></div>
            </dl>
        </div>
    </section>

    <div class="sd-show__side">
        <section class="card sd-side">
            <h2><i data-lucide="file-check-2"></i><?= e(t('vouchers.proof')) ?></h2>
            <?php if ($signed): ?>
                <dl class="dl">
                    <?php if ($v['received_by']): ?><dt><?= e(t('vouchers.signed_by')) ?></dt><dd><?= e($v['received_by']) ?></dd><?php endif; ?>
                    <dt><?= e(t('deliveries.uploaded')) ?></dt><dd><?= e(format_date($v['signed_at'], true)) ?><?= $v['signed_by_name'] ? ' · ' . e($v['signed_by_name']) : '' ?></dd>
                    <dt><?= e(t('deliveries.file')) ?></dt><dd><?= e($v['signed_name']) ?></dd>
                </dl>
                <p class="sd-side__go"><a class="btn btn--primary" href="<?= e(url("/vouchers/$id/signed")) ?>" target="_blank" rel="noopener" data-file-preview data-file-name="<?= e($v['signed_name']) ?>" data-file-title="<?= e(t('vouchers.view_proof') . ' · ' . $v['reference']) ?>"><i data-lucide="eye"></i><?= e(t('vouchers.view_proof')) ?></a></p>
            <?php else: ?>
                <p class="muted sd-side__hint"><?= e(t('vouchers.unsigned_hint')) ?></p>
            <?php endif; ?>

            <?php if ($canManage): ?>
            <form method="post" action="<?= e(url("/vouchers/$id/sign")) ?>" enctype="multipart/form-data" class="sd-upload">
                <?= csrf_field() ?>
                <div class="field">
                    <label for="signed-file" class="required"><?= e(t($signed ? 'vouchers.replace_file' : 'vouchers.choose_file')) ?></label>
                    <input id="signed-file" type="file" name="signed_file" class="input" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required>
                    <span class="hint"><?= e(t('deliveries.file_hint', ['max' => (string) $maxMb])) ?></span>
                    <?php if (field_error('signed_file')): ?><span class="error"><?= e(field_error('signed_file')) ?></span><?php endif; ?>
                </div>
                <div class="field">
                    <label for="received-by"><?= e(t('vouchers.signed_by')) ?></label>
                    <input id="received-by" name="received_by" class="input" maxlength="120" value="<?= e(old('received_by', $v['received_by'])) ?>" placeholder="<?= e(t('deliveries.received_by_placeholder')) ?>">
                    <?php if (field_error('received_by')): ?><span class="error"><?= e(field_error('received_by')) ?></span><?php endif; ?>
                </div>
                <button type="submit" class="btn<?= $signed ? '' : ' btn--primary' ?> sd-payform__go"><i data-lucide="upload"></i><?= e(t($signed ? 'deliveries.replace' : 'vouchers.upload')) ?></button>
            </form>
            <?php endif; ?>
        </section>

        <section class="card sd-side">
            <h2><i data-lucide="info"></i><?= e(t('products.details')) ?></h2>
            <dl class="dl">
                <dt><?= e(t('fields.type')) ?></dt><dd><?= e(t('movement_type.' . $type)) ?><?= $reason !== null ? ' · ' . e($reason) : '' ?></dd>
                <dt><?= e(t('fields.warehouse_id')) ?></dt><dd><?= e($v['warehouse_name']) ?><?= $v['to_warehouse_name'] ? ' → ' . e($v['to_warehouse_name']) : '' ?></dd>
                <dt><?= e(t('js.user')) ?></dt><dd><?= e($v['user_name'] ?? '—') ?> · <?= e(format_date($v['created_at'], true)) ?></dd>
            </dl>
            <p class="pf-note"><?= e(t('vouchers.fix_hint')) ?></p>
        </section>
    </div>
</div>
<script type="application/json" id="documents-pdf"><?= json_for_html(['voucher' => $pdf]) ?></script>
