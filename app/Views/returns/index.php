<?php
/**
 * Retours clients constatés par les dépôts : ceux qui attendent l'accord, puis les décisions.
 * @var list<array> $pending  @var list<array> $decided  @var int $userId
 */
$tones = ['approved' => 'success', 'refused' => 'danger', 'cancelled' => 'muted'];
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="undo-2"></i></span>
        <div><h1><?= e(t('nav.returns')) ?></h1><div class="page-title__meta"><span><?= e(t('returns.intro')) ?></span></div></div>
    </div>
</div>

<section class="card">
    <div class="sd-lines__bar"><h2><i data-lucide="hourglass"></i><?= e(t('returns.pending')) ?> <span class="chip"><?= e(count($pending)) ?></span></h2></div>
    <?php if ($pending === []): ?><p class="empty"><?= e(t('returns.none')) ?></p><?php endif; ?>
    <?php foreach ($pending as $q) { echo $view->partial('returns/_item', ['q' => $q, 'canDecide' => true, 'userId' => $userId, 'amounts' => true, 'list' => true]); } ?>
</section>

<?php if ($decided !== []): ?>
<section class="card">
    <div class="sd-lines__bar"><h2><i data-lucide="history"></i><?= e(t('returns.decided')) ?></h2></div>
    <div class="table-wrap"><table class="table">
        <thead><tr><th><?= e(t('fields.reference')) ?></th><th><?= e(t('entity.reservation')) ?></th><th><?= e(t('fields.lines')) ?></th><th><?= e(t('exits.requester')) ?></th><th><?= e(t('exits.decision')) ?></th><th><?= e(t('credits.word')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($decided as $q): ?>
            <tr>
                <td class="nowrap"><strong><?= e($q['reference']) ?></strong><span class="cell-id__sub"><?= e($q['warehouse_name']) ?></span></td>
                <td><a href="<?= e(url('/reservations/' . $q['reservation_id'])) ?>"><?= e($q['reservation_reference']) ?></a><span class="cell-id__sub"><?= e($q['customer_name']) ?></span></td>
                <td><?= e(implode(', ', array_map(static fn (array $l): string => $l['product_name'] . ' × ' . format_qty($l['quantity']), $q['lines']))) ?><span class="cell-id__sub"><?= e($q['reason']) ?></span></td>
                <td><?= e($q['creator'] ?? '—') ?><span class="cell-id__sub"><?= e(format_date($q['created_at'], true)) ?></span></td>
                <td><?= badge($tones[$q['status']], t('exit_state.' . $q['status'])) ?><span class="cell-id__sub"><?= e(implode(' · ', array_filter([$q['decider'], format_date($q['decided_at'], true), $q['decision_note']]))) ?></span></td>
                <td class="nowrap"><?php if ($q['credit_reference'] !== null): ?><strong><?= e($q['credit_reference']) ?></strong><span class="cell-id__sub">− <?= e(format_money($q['amount'])) ?></span><?php else: ?><span class="muted">—</span><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</section>
<?php endif; ?>
