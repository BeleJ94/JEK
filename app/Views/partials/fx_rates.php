<?php
/**
 * Taux de change lus par js/currency.js (équivalents affichés pendant la saisie ; le serveur refait le calcul).
 *
 * @var \App\Domain\RateTable $rates
 */
?>
<script type="application/json" data-fx-rates><?= json_for_html((object) $rates->forPage()) ?></script>
