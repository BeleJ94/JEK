<?php
/**
 * Taux de change : pour chaque monnaie, le taux en vigueur, la saisie d'un nouveau taux et l'historique.
 * @var array<string, array{current: ?array, history: list<array>}> $rates
 */
use App\Domain\Currency;

$view->share('pageScripts', ['js/live-page.js']);
$today = date('Y-m-d');
?>
<div data-live-page data-t-error="<?= e(t('js.error_generic')) ?>">
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="arrow-left-right"></i></span>
        <div><h1><?= e($title) ?></h1><div class="page-title__meta"><span><?= e(t('rates.intro')) ?></span></div></div>
    </div>
</div>

<div class="grid rates">
<?php foreach ($rates as $code => $r): $spec = Currency::FOREIGN[$code]; ?>
    <section class="card">
        <div class="card__title"><h2><?= e(t('currency.' . $code)) ?> <span class="badge badge--muted"><?= e($code) ?></span></h2></div>
        <?php if ($r['current'] !== null): ?>
            <p class="rates__now"><strong><?= e(Currency::sentence($code, (float) $r['current']['rate'])) ?></strong> <span class="muted"><?= e(t('rates.since', ['date' => format_date($r['current']['effective_on'])])) ?></span></p>
        <?php else: ?>
            <p class="rates__now muted"><?= e(t('rates.none')) ?></p>
        <?php endif; ?>
        <form method="post" action="<?= e(url('/settings/rates')) ?>" class="rates__form" data-live data-confirm-title="<?= e(t('rates.new')) ?>" data-confirm="<?= e(t('rates.confirm')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="currency" value="<?= e($code) ?>">
            <div class="field">
                <label for="rate-<?= e($code) ?>" class="required"><?= e($spec['perUsd'] ? '1 $ =' : '1 ' . $spec['symbol'] . ' =') ?></label>
                <div class="input-group"><input id="rate-<?= e($code) ?>" name="rate" class="input" inputmode="decimal" required placeholder="<?= $spec['perUsd'] ? '2800' : '1,08' ?>"><span class="input-unit"><?= e($spec['perUsd'] ? $spec['symbol'] : '$') ?></span></div>
            </div>
            <div class="field">
                <label for="day-<?= e($code) ?>" class="required"><?= e(t('fields.effective_on')) ?></label>
                <input id="day-<?= e($code) ?>" type="date" name="effective_on" class="input" value="<?= e($today) ?>" max="<?= e($today) ?>" required>
            </div>
            <button type="submit" class="btn btn--primary"><i data-lucide="check"></i><?= e(t('common.save')) ?></button>
        </form>
        <?php if ($r['history'] !== []): ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th><?= e(t('fields.effective_on')) ?></th><th class="num"><?= e(t('fields.rate')) ?></th><th class="num"><?= e(t('rates.change')) ?></th><th><?= e(t('js.user')) ?></th></tr></thead>
                <tbody>
                <?php foreach ($r['history'] as $i => $h): $prev = $r['history'][$i + 1] ?? null; $change = $prev !== null ? ((float) $h['rate'] / (float) $prev['rate'] - 1) * 100 : null; ?>
                    <tr>
                        <td class="nowrap"><?= e(format_date($h['effective_on'])) ?></td>
                        <td class="num nowrap"><strong><?= e(Currency::sentence($code, (float) $h['rate'])) ?></strong></td>
                        <td class="num nowrap<?= $change !== null && abs($change) >= 10 ? ' text-danger' : '' ?>"><?= $change === null ? '—' : e(($change > 0 ? '+' : '') . format_number($change, 1) . ' %') ?></td>
                        <td><?= e($h['user_name'] ?? '—') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
<?php endforeach; ?>
</div>
<p class="muted"><?= e(t('rates.footnote')) ?></p>
</div>
