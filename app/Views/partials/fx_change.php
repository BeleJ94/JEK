<?php /** Monnaie à rendre : aide au caissier, rien n'est enregistré (js/currency.js). Espèces seulement. */ ?>
<div class="field fx-change" data-fx-change>
    <label for="fx-given"><?= e(t('fx.given')) ?></label>
    <input id="fx-given" class="input" inputmode="decimal" autocomplete="off" placeholder="<?= e(t('fx.given_hint')) ?>" data-fx-given>
    <strong class="fx-change__out" data-fx-change-out aria-live="polite"></strong>
</div>
