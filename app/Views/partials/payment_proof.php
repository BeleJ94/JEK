<?php
/**
 * Preuve de paiement vue du dépôt : reçus de caisse et accord de crédit, sans aucun montant.
 * @var array $r réservation  @var list<array> $payments
 */
$credit = $r['credit_at'] !== null && $r['payment_state'] !== 'paid';
if ($r['status'] === 'cancelled') {
    return;
}
?>
<section class="card sd-side" id="sd-proof">
    <h2><i data-lucide="receipt"></i><?= e(t('receipts.proof')) ?> <?= badge(\App\Domain\Reservation::deliverable($r) ? 'success' : 'warning', t($credit ? 'credit.title' : 'payment_state.' . $r['payment_state'])) ?></h2>
    <?php if ($payments === [] && !$credit): ?><p class="muted sd-side__hint"><?= e(t('receipts.none')) ?></p><?php endif; ?>
    <ul class="sd-pay">
        <?php foreach ($payments as $p): ?>
            <li><span><strong><?= e($p['receipt']) ?></strong><small class="muted"><?= e(implode(' · ', array_filter([format_date($p['paid_on']), $p['account_name']]))) ?></small></span></li>
        <?php endforeach; ?>
        <?php if ($credit): ?><li><span><strong><?= e($r['credit_reference']) ?></strong><small class="muted"><?= e(t('credit.allowed_by', ['user' => $r['credit_user'] ?? '—', 'date' => format_date($r['credit_at'], true)])) ?></small></span></li><?php endif; ?>
    </ul>
</section>
