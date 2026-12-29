<?php
/**
 * Monnaie d'un montant saisi : une liste si le client a le choix, sinon le symbole (js/currency.js fait l'équivalent).
 *
 * @var string $name  @var list<string> $currencies  @var ?string $selected
 */
use App\Domain\Currency;

$selected ??= null;
?>
<?php if (count($currencies) > 1): ?>
<select name="<?= e($name) ?>" class="input input--currency" data-fx-currency aria-label="<?= e(t('fields.currency')) ?>">
    <?php foreach ($currencies as $code): ?><option value="<?= e($code) ?>"<?= $selected === $code ? ' selected' : '' ?>><?= e(Currency::symbol($code)) ?></option><?php endforeach; ?>
</select>
<?php else: ?>
<span class="input-unit" data-fx-unit><?= e(Currency::symbol($currencies[0] ?? Currency::REFERENCE)) ?></span>
<?php endif; ?>
