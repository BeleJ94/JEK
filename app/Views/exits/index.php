<?php
/**
 * Demandes du dépôt (entrées hors achat, sorties hors vente) : celles qui attendent la Direction, puis les décisions.
 * @var list<array> $pending  @var list<array> $decided  @var bool $canDecide  @var bool $canMove  @var int $userId
 */
$errorId = (int) old('request_id', 0);
$tones = ['approved' => 'success', 'refused' => 'danger', 'cancelled' => 'muted'];
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="clipboard-check"></i></span>
        <div><h1><?= e(t('nav.exits')) ?></h1><div class="page-title__meta"><span><?= e(t('exits.intro')) ?></span></div></div>
    </div>
    <?php if ($canMove): ?><div class="page-header__actions"><a class="btn" href="<?= e(url('/movements/create', ['type' => 'in'])) ?>"><i data-lucide="plus"></i><?= e(t('exits.new_in')) ?></a><a class="btn btn--primary" href="<?= e(url('/movements/create', ['type' => 'out'])) ?>"><i data-lucide="plus"></i><?= e(t('exits.new')) ?></a></div><?php endif; ?>
</div>

<section class="card">
    <div class="sd-lines__bar"><h2><i data-lucide="hourglass"></i><?= e(t('exits.pending')) ?> <span class="chip"><?= e(count($pending)) ?></span></h2></div>
    <?php if ($pending === []): ?><p class="empty"><?= e(t('exits.none')) ?></p><?php endif; ?>
    <?php foreach ($pending as $q): $id = (int) $q['id']; $in = $q['type'] === 'in'; ?>
    <article class="mv-sale__item ex-item">
        <header class="ex-item__head">
            <span class="mv-sale__who"><strong><?= e($q['reference']) ?></strong><span class="muted"><?= e(($q['creator'] ?? '—') . ' · ' . format_date($q['created_at'], true)) ?></span></span>
            <span><?= badge($in ? 'success' : 'info', t('movement_type.' . $q['type'])) ?> <?= badge('warning', t('movement_reason.' . $q['reason'])) ?> <span class="muted"><?= e($q['warehouse_name'] . ' · ' . t('stock_state.' . $q['state'])) ?></span></span>
        </header>
        <?php if ($q['notes'] || $q['document']): ?><p class="ex-item__note"><?= e(implode(' · ', array_filter([$q['notes'], $q['document']]))) ?></p><?php endif; ?>
        <?php if ($errorId === $id && ($error = field_error('lines') ?? field_error('decision_note')) !== null): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
        <div class="table-wrap"><table class="table sd-table" data-no-dt>
            <thead><tr><th><?= e(t('fields.product_id')) ?></th><th class="num"><?= e(t('exits.asked')) ?></th><th class="num"><?= e(t($in ? 'exits.stock_in' : 'exits.stock')) ?></th></tr></thead>
            <tbody>
            <?php foreach ($q['lines'] as $l): $short = !$in && (float) $l['stock'] < (float) $l['quantity']; ?>
                <tr><td><strong><?= e($l['product_name']) ?></strong><span class="cell-id__sub"><?= e($l['sku']) ?></span></td>
                    <td class="num nowrap"><strong><?= e(format_qty($l['quantity'])) ?></strong> <span class="muted"><?= e($l['unit']) ?></span></td>
                    <td class="num nowrap<?= $short ? ' text-danger' : '' ?>"><?= e(format_qty($l['stock'])) ?> <span class="muted"><?= e($l['unit']) ?></span></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php if ($canDecide): ?>
        <div class="ex-item__actions">
            <form method="post" action="<?= e(url("/exits/$id/refuse")) ?>" class="ex-item__refuse" data-confirm-kind="danger" data-confirm-title="<?= e(t('exits.refuse')) ?>" data-confirm="<?= e(t('exits.refuse_confirm', ['reference' => $q['reference']])) ?>">
                <?= csrf_field() ?><input type="hidden" name="request_id" value="<?= e($id) ?>">
                <input class="input" name="decision_note" maxlength="255" required placeholder="<?= e(t('fields.decision_note')) ?>" aria-label="<?= e(t('fields.decision_note')) ?>">
                <button type="submit" class="btn"><i data-lucide="x"></i><?= e(t('exits.refuse')) ?></button>
            </form>
            <form method="post" action="<?= e(url("/exits/$id/approve")) ?>" data-confirm-title="<?= e(t($in ? 'exits.approve_in' : 'exits.approve')) ?>" data-confirm="<?= e(t($in ? 'exits.approve_confirm_in' : 'exits.approve_confirm', ['reference' => $q['reference']])) ?>">
                <?= csrf_field() ?><input type="hidden" name="request_id" value="<?= e($id) ?>">
                <button type="submit" class="btn btn--primary"><i data-lucide="check"></i><?= e(t($in ? 'exits.approve_in' : 'exits.approve')) ?></button>
            </form>
        </div>
        <?php elseif ((int) $q['created_by'] === $userId): ?>
        <form method="post" action="<?= e(url("/exits/$id/cancel")) ?>" class="ex-item__actions" data-confirm-title="<?= e(t('exits.cancel')) ?>" data-confirm="<?= e(t('exits.cancel_confirm', ['reference' => $q['reference']])) ?>">
            <?= csrf_field() ?><input type="hidden" name="request_id" value="<?= e($id) ?>">
            <button type="submit" class="btn btn--sm"><i data-lucide="undo-2"></i><?= e(t('exits.cancel')) ?></button>
        </form>
        <?php endif; ?>
    </article>
    <?php endforeach; ?>
</section>

<?php if ($decided !== []): ?>
<section class="card">
    <div class="sd-lines__bar"><h2><i data-lucide="history"></i><?= e(t('exits.decided')) ?></h2></div>
    <div class="table-wrap"><table class="table">
        <thead><tr><th><?= e(t('fields.reference')) ?></th><th><?= e(t('fields.lines')) ?></th><th><?= e(t('fields.reason')) ?></th><th><?= e(t('exits.requester')) ?></th><th><?= e(t('exits.decision')) ?></th><th><?= e(t('entity.voucher')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($decided as $q): ?>
            <tr>
                <td class="nowrap"><strong><?= e($q['reference']) ?></strong><span class="cell-id__sub"><?= e($q['warehouse_name']) ?></span></td>
                <td><?= e(implode(', ', array_map(static fn (array $l): string => $l['product_name'] . ' × ' . format_qty($l['quantity']), $q['lines']))) ?></td>
                <td><?= e(t('movement_type.' . $q['type']) . ' · ' . t('movement_reason.' . $q['reason'])) ?><?php if ($q['notes']): ?><span class="cell-id__sub"><?= e($q['notes']) ?></span><?php endif; ?></td>
                <td><?= e($q['creator'] ?? '—') ?><span class="cell-id__sub"><?= e(format_date($q['created_at'], true)) ?></span></td>
                <td><?= badge($tones[$q['status']], t('exit_state.' . $q['status'])) ?><span class="cell-id__sub"><?= e(implode(' · ', array_filter([$q['decider'], format_date($q['decided_at'], true), $q['decision_note']]))) ?></span></td>
                <td class="nowrap"><?php if ($q['voucher_id'] !== null): ?><a href="<?= e(url('/vouchers/' . $q['voucher_id'])) ?>"><?= e($q['voucher_reference']) ?></a><?php else: ?><span class="muted">—</span><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</section>
<?php endif; ?>
