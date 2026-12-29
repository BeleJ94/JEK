<?php
/**
 * Bandeau d'une vente (fiche réservation et fiche facture) : chiffres clés, parcours Réservée → Facturée → Livrée →
 * Bons signés → Payée, et prochaine étape conseillée avec son lien.
 *
 * @var array $r réservation  @var list<array> $lines  @var list<array> $deliveries  @var list<array> $payments  @var array $totals
 * @var bool $amounts  @var bool $canDeliver  @var bool $canPay  @var ?string $invoiceRef  @var string $deliverHref lien « livrer le reste »
 */
$cancelled = $r['status'] === 'cancelled';
$open = $r['status'] === 'open';
$balance = max(0.0, $totals['balance']);
$reserved = array_sum(array_map(static fn (array $l): float => (float) $l['quantity'], $lines));
$delivered = array_sum(array_map(static fn (array $l): float => (float) $l['delivered_quantity'], $lines));
$progress = $reserved > 0 ? (int) round($delivered / $reserved * 100) : 0;
$remainingQty = $cancelled ? 0.0 : array_sum(array_map(static fn (array $l): float => max(0.0, (float) $l['remaining']), $lines));
$signedCount = count(array_filter($deliveries, static fn (array $d): bool => $d['signed_at'] !== null));
$unsigned = count($deliveries) - $signedCount;
$maxMb = (string) (\App\Services\DeliveryService::MAX_BYTES / 1024 / 1024);
// Parcours de la vente : chaque étape est faite (done), en cours (current) ou à venir.
$steps = [['bookmark-check', t('reservations.step_reserved'), format_date($r['reserved_on']), 'done']];
if ($amounts) {
    $steps[] = ['receipt-text', t('reservations.step_invoiced'), $invoiceRef ?? t('invoices.none'), $invoiceRef !== null ? 'done' : 'todo'];
}
$steps[] = ['package-check', t('reservations.step_delivered'), $progress . ' %', $progress >= 100 ? 'done' : ($progress > 0 ? 'current' : 'todo')];
$steps[] = ['file-check-2', t('reservations.step_signed'), $deliveries === [] ? '—' : $signedCount . ' / ' . count($deliveries), $deliveries !== [] && $unsigned === 0 ? 'done' : ($signedCount > 0 ? 'current' : 'todo')];
if ($amounts) {
    $steps[] = ['hand-coins', t('reservations.step_paid'), $balance > 0 ? t('reservations.step_due', ['amount' => format_money($balance)]) : format_money($totals['paid']), $balance <= 0 && $totals['total'] > 0 ? 'done' : ($totals['paid'] > 0 ? 'current' : 'todo')];
}
// Prochaine étape conseillée.
$next = null;
if (!$cancelled) {
    if ($open && $remainingQty > 0 && $canDeliver && \App\Domain\Reservation::deliverable($r)) { $next = ['package-check', t('reservations.next_deliver', ['qty' => format_qty($remainingQty)]), $deliverHref]; }
    elseif ($unsigned > 0 && $canDeliver) { $next = ['file-signature', t('reservations.next_sign', ['n' => $unsigned]), '#sd-deliveries']; }
    elseif ($amounts && $balance > 0 && $canPay) { $next = ['hand-coins', t('reservations.next_pay', ['amount' => format_money($balance)]), '#sd-payments']; }
    elseif ($open && $remainingQty > 0 && $canDeliver) { $next = ['lock', t('reservations.next_wait'), $deliverHref]; }
    elseif ($remainingQty <= 0 && $unsigned === 0 && (!$amounts || $balance <= 0)) { $next = ['circle-check', t('reservations.next_done'), null]; }
}
?>
<section class="card rs-band">
    <div class="rs-figs">
        <?php if ($amounts): ?>
        <div class="rs-fig rs-fig--lead"><span><?= e(t('invoices.total_ttc')) ?></span><strong><?= e(format_money($totals['total'])) ?></strong><small><?= e(t('reservations.lines_count', ['count' => count($lines)])) ?></small></div>
        <div class="rs-fig"><span><?= e(t('invoices.total_paid')) ?></span><strong><?= e(format_money($totals['paid'])) ?></strong><small><?= e(t('reservations.payments_count', ['count' => count($payments)])) ?></small></div>
        <div class="rs-fig<?= $balance > 0 && !$cancelled ? ' rs-fig--warn' : '' ?>"><span><?= e(t('invoices.balance')) ?></span><strong><?= e(format_money($balance)) ?></strong><small><?= e($r['paid_on'] !== null ? t('reservations.settled_on', ['date' => format_date($r['paid_on'])]) : t('reservation_payment.unpaid')) ?></small></div>
        <?php else: ?>
        <div class="rs-fig rs-fig--lead"><span><?= e(t('fields.quantity')) ?></span><strong><?= e(format_qty($reserved)) ?></strong><small><?= e(t('reservations.lines_count', ['count' => count($lines)])) ?></small></div>
        <div class="rs-fig"><span><?= e(t('reservations.delivered')) ?></span><strong><?= e(format_qty($delivered)) ?></strong></div>
        <div class="rs-fig"><span><?= e(t('reservations.remaining')) ?></span><strong><?= e(format_qty($remainingQty)) ?></strong></div>
        <?php endif; ?>
        <div class="rs-fig rs-fig--progress"><span><?= e(t('reservations.delivery')) ?></span><strong><?= e($progress) ?> %</strong>
            <div class="rs-progress" role="progressbar" aria-valuenow="<?= e($progress) ?>" aria-valuemin="0" aria-valuemax="100"><span style="width: <?= e(min(100, $progress)) ?>%"></span></div></div>
    </div>
    <?php if (!$cancelled): ?>
    <ol class="rs-steps">
        <?php foreach ($steps as [$icon, $label, $detail, $st]): ?>
            <li class="rs-step rs-step--<?= e($st) ?>"><span class="rs-step__dot"><i data-lucide="<?= e($st === 'done' ? 'check' : $icon) ?>"></i></span><span class="rs-step__text"><strong><?= e($label) ?></strong><small><?= e($detail) ?></small></span></li>
        <?php endforeach; ?>
    </ol>
    <?php if ($next !== null): ?>
        <div class="rs-next<?= $next[2] === null ? ' rs-next--done' : '' ?>"><i data-lucide="<?= e($next[0]) ?>"></i><span><strong><?= e(t($next[2] === null ? 'reservations.next_title_done' : 'reservations.next_title')) ?></strong> <?= e($next[1]) ?></span>
            <?php if ($next[2] !== null): ?><a class="btn btn--sm btn--primary" href="<?= e($next[2]) ?>"><?= e(t('reservations.next_go')) ?><i data-lucide="arrow-down"></i></a><?php endif; ?></div>
    <?php endif; ?>
    <?php endif; ?>
</section>
