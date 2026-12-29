<?php
/** Somme reçue lors d'un change (virement entre deux monnaies) : affichée et calculée par js/currency.js. @var mixed $value */
?>
<div class="field" data-fx-received<?= field_error('received') ? '' : ' hidden' ?>>
    <label for="f-received"><?= e(t('fields.received')) ?></label>
    <input type="number" id="f-received" name="received" class="input" min="0.01" step="0.01" inputmode="decimal" value="<?= e($value) ?>"<?= (string) $value !== '' ? ' data-touched="1"' : '' ?>>
    <span class="hint"></span>
    <?php if ($err = field_error('received')): ?><span class="error"><?= e($err) ?></span><?php endif; ?>
</div>
