<?php
/**
 * Prix ou coût avec le choix de sa monnaie, et l'équivalent en dollars au taux du jour (js/currency.js).
 *
 * @var string $name  @var ?string $value  @var string $currency  @var list<string> $currencies  @var string $hint
 */
use App\Domain\Currency;

$error = field_error($name) ?? field_error($name . '_currency');
?>
<div class="field" data-fx-equiv>
    <label for="f-<?= e($name) ?>"><?= e(t('fields.' . $name)) ?></label>
    <div class="input-group">
        <input id="f-<?= e($name) ?>" type="text" name="<?= e($name) ?>" class="input" inputmode="decimal" value="<?= e($value) ?>"<?= $error ? ' aria-invalid="true"' : '' ?>>
        <select name="<?= e($name) ?>_currency" class="input input--currency" aria-label="<?= e(t('fields.' . $name . '_currency')) ?>">
            <?php foreach ($currencies as $code): ?><option value="<?= e($code) ?>"<?= $currency === $code ? ' selected' : '' ?>><?= e(Currency::symbol($code)) ?></option><?php endforeach; ?>
        </select>
    </div>
    <span class="hint" data-fx-equiv-hint hidden></span>
    <span class="hint"><?= e($hint) ?></span>
    <?php if ($error): ?><span class="error"><?= e($error) ?></span><?php endif; ?>
</div>
