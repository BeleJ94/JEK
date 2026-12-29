<?php
/**
 * Un retour client en attente : ce qui revient, l'avoir proposé, et la décision (ou le retrait par son auteur).
 * @var array $q  @var bool $canDecide  @var int $userId  @var bool $amounts  @var bool $list depuis la liste des retours (sinon : fiche réservation, mise à jour sur place)
 */
$id = (int) $q['id'];
$live = $list ? '' : ' data-live';
$hidden = csrf_field() . '<input type="hidden" name="request_id" value="' . e($id) . '">' . ($list ? '<input type="hidden" name="from" value="returns">' : '');
$error = (int) old('request_id', 0) === $id ? field_error('lines') ?? field_error('reason') ?? field_error('decision_note') : null;
?>
<article class="mv-sale__item ex-item">
    <header class="ex-item__head">
        <span class="mv-sale__who"><strong><?= e($q['reference']) ?></strong><span class="muted"><?= e(($q['creator'] ?? '—') . ' · ' . format_date($q['created_at'], true)) ?></span></span>
        <?php if ($list): ?><span><a href="<?= e(url('/reservations/' . $q['reservation_id'])) ?>"><?= e($q['reservation_reference']) ?></a> <span class="muted"><?= e($q['customer_name'] . ' · ' . $q['warehouse_name']) ?></span></span><?php endif; ?>
    </header>
    <p class="ex-item__note"><?= e(implode(' · ', [$q['reason'], t('stock_state.' . $q['state']), t('returns.seen_on', ['date' => format_date($q['returned_on'])])])) ?></p>
    <?php if ($error !== null): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <div class="table-wrap"><table class="table sd-table" data-no-dt>
        <thead><tr><th><?= e(t('fields.product_id')) ?></th><th class="num"><?= e(t('credits.returned')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($q['lines'] as $l): ?>
            <tr><td><strong><?= e($l['product_name']) ?></strong><span class="cell-id__sub"><?= e($l['sku']) ?></span></td>
                <td class="num nowrap"><strong><?= e(format_qty($l['quantity'])) ?></strong> <span class="muted"><?= e($l['unit']) ?></span></td></tr>
        <?php endforeach; ?>
        </tbody>
        <?php if ($amounts): ?><tfoot><tr><td><?= e(t('credits.amount')) ?></td><td class="num nowrap"><strong>− <?= e(format_money($q['amount'])) ?></strong></td></tr></tfoot><?php endif; ?>
    </table></div>
    <?php if ($canDecide): ?>
    <div class="ex-item__actions">
        <form method="post" action="<?= e(url("/returns/$id/refuse")) ?>" class="ex-item__refuse"<?= $live ?> data-confirm-kind="danger" data-confirm-title="<?= e(t('exits.refuse')) ?>" data-confirm="<?= e(t('returns.refuse_confirm', ['reference' => $q['reference']])) ?>">
            <?= $hidden ?>
            <input class="input" name="decision_note" maxlength="255" required placeholder="<?= e(t('fields.decision_note')) ?>" aria-label="<?= e(t('fields.decision_note')) ?>">
            <button type="submit" class="btn"><i data-lucide="x"></i><?= e(t('exits.refuse')) ?></button>
        </form>
        <form method="post" action="<?= e(url("/returns/$id/approve")) ?>"<?= $live ?> data-confirm-title="<?= e(t('returns.approve')) ?>" data-confirm="<?= e(t('returns.approve_confirm', ['customer' => $q['customer_name'], 'amount' => format_money($q['amount'])])) ?>">
            <?= $hidden ?>
            <button type="submit" class="btn btn--primary"><i data-lucide="check"></i><?= e(t('returns.approve')) ?></button>
        </form>
    </div>
    <?php elseif ((int) $q['created_by'] === $userId): ?>
    <form method="post" action="<?= e(url("/returns/$id/cancel")) ?>" class="ex-item__actions"<?= $live ?> data-confirm-title="<?= e(t('returns.cancel')) ?>" data-confirm="<?= e(t('exits.cancel_confirm', ['reference' => $q['reference']])) ?>">
        <?= $hidden ?>
        <button type="submit" class="btn btn--sm"><i data-lucide="undo-2"></i><?= e(t('returns.cancel')) ?></button>
    </form>
    <?php endif; ?>
</article>
