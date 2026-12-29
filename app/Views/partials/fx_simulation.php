<?php
/**
 * Montant dû dans chaque monnaie, au taux du jour : une case par monnaie. Un clic choisit celle du paiement (js/currency.js,
 * qui suit aussi la date et le total) ; une monnaie indisponible dit en deux mots ce qu'il manque (le détail en info-bulle).
 *
 * @var array<string, string> $states TreasuryRepository::currencyStates()  @var \App\Domain\RateTable $rates
 * @var float $due en dollars  @var string $day  @var string $selected  @var bool $choice plusieurs monnaies à choisir  @var ?string $title
 */
use App\Domain\Currency;

$fixes = ['no_rate' => ['rates.manage', '/settings/rates', 'fx.fix_rate'], 'no_account' => ['treasury.accounts', '/settings/accounts', 'fx.fix_account'], 'not_mine' => ['users.manage', '/users', 'fx.fix_user']];
$title ??= t('fx.customer_pays');
?>
<div class="fx-sim" data-fx-sim role="group" aria-label="<?= e($title) ?>"<?= $due > 0 ? '' : ' hidden' ?>>
    <p class="fx-sim__title"><?= e($title) ?></p>
    <div class="fx-sim__tiles">
    <?php foreach ($states as $code => $state):
        $rate = $rates->rate($code, $day);
        $known = $code === Currency::REFERENCE || $rate !== null;
        $ok = $state === 'ok';
        $fix = $fixes[$state] ?? null;
        $pick = $ok && $choice;
        $amount = $known ? format_currency(Currency::fromUsd($code, $due, $rate, true), $code) : Currency::symbol($code);
        ?>
        <<?= $pick ? 'button type="button" data-fx-pick="' . e($code) . '" aria-pressed="' . ($code === $selected ? 'true' : 'false') . '"' : 'div' ?> class="fx-tile<?= $code === $selected ? ' is-on' : '' ?><?= $ok ? '' : ' is-off' ?>" data-fx-sim-row="<?= e($code) ?>">
            <strong data-fx-sim-amount><?= e($amount) ?></strong>
            <?php if (!$ok): ?>
                <small title="<?= e(t('fx.' . $state, ['currency' => Currency::symbol($code)])) ?>"><?php if ($fix !== null && ($currentUser ?? null)?->can($fix[0])): ?><a href="<?= e(url($fix[1])) ?>"><?= e(t($fix[2])) ?></a><?php else: ?><?= e(t('fx.' . $state . '_short')) ?><?php endif; ?></small>
            <?php elseif ($code !== Currency::REFERENCE): ?>
                <small data-fx-sim-rate title="<?= e(t('fx.since', ['day' => format_date($rates->since($code, $day))])) ?>"><?= e($rate !== null ? Currency::sentence($code, $rate) : '') ?></small>
            <?php else: ?>
                <small><?= e(t('currency.' . $code)) ?></small>
            <?php endif; ?>
        </<?= $pick ? 'button' : 'div' ?>>
    <?php endforeach; ?>
    </div>
</div>
