<?php
/**
 * Monnaies encore sans taux de change : dit pourquoi elles ne sont pas proposées, et où saisir le taux.
 * @var \App\Domain\RateTable $rates
 */
use App\Domain\Currency;

$missing = array_diff(array_keys(Currency::FOREIGN), $rates->codes());
if ($missing === []) {
    return;
}
?>
<p class="hint fx-setup"><i data-lucide="info" class="icon-inline"></i> <?= e(t('fx.setup', ['currency' => implode(', ', array_map(Currency::symbol(...), $missing))])) ?>
    <?php if (($currentUser ?? null)?->can('rates.manage')): ?><a href="<?= e(url('/settings/rates')) ?>"><?= e(t('fx.fix_rate')) ?></a><?php endif; ?></p>
