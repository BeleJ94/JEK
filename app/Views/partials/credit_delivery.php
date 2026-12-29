<?php
/**
 * Carte « Livraison à crédit » (fiches réservation et facture) : tant que la réservation n'est pas soldée, dit si la
 * marchandise peut partir, et laisse le Financier ou la Direction l'autoriser ou retirer l'autorisation.
 *
 * @var array $r réservation  @var bool $canCredit  @var ?int $invoiceId page de retour : la facture, sinon la réservation
 */
if ($r['status'] !== 'open' || $r['payment_state'] === 'paid') {
    return;
}
$allowed = $r['credit_at'] !== null;
?>
<section class="card sd-side" id="sd-credit">
    <h2><i data-lucide="handshake"></i><?= e(t('credit.title')) ?> <?= badge($allowed ? 'success' : 'warning', t($allowed ? 'credit.allowed' : 'credit.refused')) ?></h2>
    <?php if ($allowed): ?>
        <p class="muted sd-side__hint"><?= e(t('credit.allowed_by', ['user' => $r['credit_user'] ?? '—', 'date' => format_date($r['credit_at'], true)])) ?><?= $r['credit_note'] ? ' · ' . e($r['credit_note']) : '' ?></p>
    <?php else: ?>
        <p class="muted sd-side__hint"><?= e(t('credit.refused_hint')) ?></p>
    <?php endif; ?>
    <?php if ($canCredit): ?>
    <form method="post" action="<?= e(url('/reservations/' . $r['id'] . '/credit')) ?>" class="sd-payform" data-live data-confirm-title="<?= e(t($allowed ? 'credit.withdraw' : 'credit.allow')) ?>"
          data-confirm="<?= e(t($allowed ? 'credit.withdraw_confirm' : 'credit.allow_confirm', ['customer' => $r['customer_name'], 'reference' => $r['reference']])) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="allow" value="<?= $allowed ? '0' : '1' ?>">
        <?php if ($invoiceId !== null): ?><input type="hidden" name="invoice_id" value="<?= e($invoiceId) ?>"><?php endif; ?>
        <?php if (!$allowed): ?>
            <?= $view->partial('partials/field', ['name' => 'credit_note', 'labelKey' => 'fields.credit_note', 'value' => old('credit_note'), 'attrs' => ['maxlength' => 255]]) ?>
            <button type="submit" class="btn btn--primary sd-payform__go"><i data-lucide="check"></i><?= e(t('credit.allow')) ?></button>
        <?php else: ?>
            <button type="submit" class="btn btn--sm"><i data-lucide="undo-2"></i><?= e(t('credit.withdraw')) ?></button>
        <?php endif; ?>
    </form>
    <?php endif; ?>
</section>
