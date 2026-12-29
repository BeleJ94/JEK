<?php
/**
 * Choix de la monnaie des valeurs du stock, pour qui voit les montants et dès qu'un taux est saisi. Le taux utilisé est
 * rappelé à côté. Se place dans l'en-tête d'une page qui affiche ces valeurs. @var string $currentPath
 */
$stockCurrency = \App\Services\StockCurrency::current();
if ($stockCurrency === null || $stockCurrency->rates() === [] || !$currentUser->can('amounts.view')) {
    return;
}
?>
<form method="post" action="<?= e(url('/currency')) ?>" class="cur-switch" data-no-confirm>
    <?= csrf_field() ?>
    <input type="hidden" name="back" value="<?= e($currentPath) ?>">
    <?php if ($stockCurrency->note() !== ''): ?><small class="muted"><?= e($stockCurrency->note()) ?></small><?php endif; ?>
    <span class="cur-switch__group" role="group" aria-label="<?= e(t('rates.switch')) ?>">
        <?php foreach ([\App\Domain\Currency::REFERENCE, ...array_keys($stockCurrency->rates())] as $code): ?>
            <button type="submit" name="currency" value="<?= e($code) ?>" aria-pressed="<?= $stockCurrency->code() === $code ? 'true' : 'false' ?>" title="<?= e(t('rates.switch')) ?>"><?= e($code) ?></button>
        <?php endforeach; ?>
    </span>
</form>
