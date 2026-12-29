<?php
/**
 * Synthèse des mouvements (onglet de TreasuryController::journal), lue de haut en bas :
 *   1. Période (raccourcis Ce mois, Mois dernier, Trimestre, Année, ou dates) et compte ; exports Excel / PDF ;
 *   2. Résultat : solde de début + entrées − sorties = solde de fin, résultat net comparé à la période précédente ;
 *   3. D'où vient l'argent / Où va l'argent (catégories, part en %) ; 4. Relevé par compte ; 5. Encaissements attendus.
 * Export Excel / PDF du rapport complet par treasury.js (JEK.exportSheet), à partir des données ci-dessous.
 *
 * @var string $from  @var string $to  @var int|null $accountId  @var list<array> $accounts  @var list<array> $statement
 * @var list<array> $categories  @var array $forecast  @var array $previous {from, to, in, out}
 */
$sum = static fn (string $k): float => round(array_sum(array_column($statement, $k)), 2); // colonnes *_usd : plusieurs monnaies
// Un compte choisi se lit dans sa monnaie ; l'ensemble, en dollars.
$currency = 'USD';
foreach ($accounts as $a) {
    $currency = (int) $a['id'] === (int) $accountId ? (string) $a['currency'] : $currency;
}
$money = static fn (mixed $v): string => format_currency($v, $currency);
// Catégories : total de la période par catégorie, entrées puis sorties, de la plus grosse à la plus petite.
$byCat = [];
foreach ($categories as $c) {
    $byCat[$c['category']] ??= ['in' => 0.0, 'out' => 0.0];
    $byCat[$c['category']]['in'] += $c['in'];
    $byCat[$c['category']]['out'] += $c['out'];
}
$ins = array_filter($byCat, static fn (array $v): bool => $v['in'] > 0);
$outs = array_filter($byCat, static fn (array $v): bool => $v['out'] > 0);
uasort($ins, static fn (array $a, array $b): int => $b['in'] <=> $a['in']);
uasort($outs, static fn (array $a, array $b): int => $b['out'] <=> $a['out']);
$totalIn = array_sum(array_column($ins, 'in'));
$totalOut = array_sum(array_column($outs, 'out'));
$forecastLabels = ['overdue' => t('treasury.forecast_overdue'), 'week' => t('treasury.forecast_week'), 'month' => t('treasury.forecast_month'), 'later' => t('treasury.forecast_later')];
$accountName = null;
foreach ($accounts as $a) {
    if ((int) $a['id'] === (int) $accountId) {
        $accountName = account_label($a);
    }
}
$report = [
    'from' => $from, 'to' => $to, 'account' => $accountName, 'currency' => $currency,
    'statement' => $statement,
    'in' => array_map(static fn (string $k, array $v): array => [t('treasury_category.' . $k), $v['in']], array_keys($ins), $ins),
    'out' => array_map(static fn (string $k, array $v): array => [t('treasury_category.' . $k), $v['out']], array_keys($outs), $outs),
    'forecast' => $forecast,
    'kinds' => array_combine(\App\Domain\Treasury::KINDS, array_map(static fn (string $k): string => t('treasury_kind.' . $k), \App\Domain\Treasury::KINDS)),
];
$today = date('Y-m-d');
$q = static fn (string $f, string $t): string => url('/treasury/journal', array_filter(['tab' => 'summary', 'from' => $f, 'to' => $t, 'account_id' => $accountId]));
$quarter = (int) ceil((int) date('n') / 3);
$presets = [
    'month' => [date('Y-m-01'), $today],
    'last_month' => [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))],
    'quarter' => [date('Y') . '-' . str_pad((string) (($quarter - 1) * 3 + 1), 2, '0', STR_PAD_LEFT) . '-01', $today],
    'year' => [date('Y-01-01'), $today],
];
$presetLabels = ['month' => t('treasury.p_month'), 'last_month' => t('treasury.p_last_month'), 'quarter' => t('treasury.p_quarter'), 'year' => t('treasury.p_year')];
// Calcul affiché : pour tous les comptes, entrées et sorties hors virements internes (ils s'annulent) ;
// pour un compte choisi, son relevé (virements compris) pour que début + entrées − sorties = fin.
$scope = $accountId ? array_values(array_filter($statement, static fn (array $r): bool => (int) $r['id'] === (int) $accountId)) : $statement;
$suffix = $accountId ? '' : '_usd';
$flow = ['opening' => array_sum(array_column($scope, 'opening' . $suffix)), 'closing' => array_sum(array_column($scope, 'closing' . $suffix)),
    'in' => $accountId ? array_sum(array_column($scope, 'in')) : $totalIn, 'out' => $accountId ? array_sum(array_column($scope, 'out')) : $totalOut];
// Écart de change : l'argent gardé en francs ou en euros vaut plus ou moins de dollars quand le taux change.
$flow['exchange'] = $accountId ? 0.0 : round($sum('closing_usd') - $sum('opening_usd') - $sum('in_usd') + $sum('out_usd'), 2);
$net = round($totalIn - $totalOut, 2);
$prevNet = round($previous['in'] - $previous['out'], 2);
$delta = round($net - $prevNet, 2);
$signed = static fn (float $v): string => ($v > 0 ? '+' : ($v < 0 ? '−' : '')) . $money(abs($v));
$share = static fn (float $v, float $t): string => $t > 0 ? format_number($v / $t * 100, 0) . ' %' : '';
$report['result'] = ['flow' => $flow, 'in' => $totalIn, 'out' => $totalOut, 'net' => $net, 'previous' => $previous + ['net' => $prevNet], 'delta' => $delta];
?>
<script type="application/json" data-treasury-report-data><?= json_encode($report, JSON_HEX_TAG | JSON_HEX_AMP) ?></script>


<section class="card treasury">
    <div class="mv-quick">
        <div class="mv-chips" role="group" aria-label="<?= e(t('treasury.period_label')) ?>">
            <?php foreach ($presets as $k => [$pf, $pt]): ?>
                <a class="mv-chip" href="<?= e($q($pf, $pt)) ?>" aria-pressed="<?= $pf === $from && $pt === $to ? 'true' : 'false' ?>"><?= e($presetLabels[$k]) ?></a>
            <?php endforeach; ?>
        </div>
        <form class="sum-dates" method="get" action="<?= e(url('/treasury/journal')) ?>">
            <input type="hidden" name="tab" value="summary">
            <input type="date" name="from" class="input input--sm" value="<?= e($from) ?>" max="<?= e($today) ?>" data-autosubmit aria-label="<?= e(t('common.from')) ?>">
            <span class="muted">→</span>
            <input type="date" name="to" class="input input--sm" value="<?= e($to) ?>" max="<?= e($today) ?>" data-autosubmit aria-label="<?= e(t('common.to')) ?>">
            <select name="account_id" class="input input--sm" data-autosubmit aria-label="<?= e(t('treasury.categories_account')) ?>">
                <option value=""><?= e(t('treasury.all_accounts')) ?></option>
                <?php foreach ($accounts as $a): ?><option value="<?= e($a['id']) ?>"<?= (int) $accountId === (int) $a['id'] ? ' selected' : '' ?>><?= e(account_label($a)) ?></option><?php endforeach; ?>
            </select>
        </form>
        <div class="mv-export">
            <button type="button" class="btn btn--sm" data-treasury-report="excel"><i data-lucide="file-spreadsheet"></i><?= e(t('common.export_excel')) ?></button>
            <button type="button" class="btn btn--sm" data-treasury-report="pdf"><i data-lucide="file-text"></i><?= e(t('common.export_pdf')) ?></button>
        </div>
    </div>

    <div class="sum-result">
        <div class="cash-flow sum-flow">
            <div><span><?= e(t('treasury.opening')) ?></span><strong><?= e($money($flow['opening'])) ?></strong></div>
            <i data-lucide="plus" aria-hidden="true"></i>
            <div><span><?= e(t('treasury.kpi_in')) ?></span><strong class="text-success"><?= e($money($flow['in'])) ?></strong></div>
            <i data-lucide="minus" aria-hidden="true"></i>
            <div><span><?= e(t('treasury.kpi_out')) ?></span><strong class="text-danger"><?= e($money($flow['out'])) ?></strong></div>
            <i data-lucide="equal" aria-hidden="true"></i>
            <div class="cash-flow__key"><span><?= e(t('treasury.closing_balance')) ?></span><strong><?= e($money($flow['closing'])) ?></strong></div>
        </div>
        <div class="sum-net sum-net--<?= $net >= 0 ? 'good' : 'bad' ?>">
            <span><?= e(t('treasury.net_result')) ?></span>
            <strong><?= e($signed($net)) ?></strong>
            <small><i data-lucide="<?= $delta >= 0 ? 'trending-up' : 'trending-down' ?>" class="icon-inline"></i>
                <?= e(t('treasury.vs_previous', ['delta' => $signed($delta), 'from' => format_date($previous['from']), 'to' => format_date($previous['to'])])) ?></small>
        </div>
    </div>
    <p class="hint sum-hint"><?= e(t('treasury.period', ['from' => format_date($from), 'to' => format_date($to)])) ?><?= $accountId ? ' · ' . e(t('treasury.categories_for', ['account' => (string) $report['account']])) : '' ?> · <?= e(t('treasury.transfers_excluded')) ?><?= $flow['exchange'] != 0.0 ? ' · ' . e(t('treasury.exchange_gap', ['amount' => $signed($flow['exchange'])])) : '' ?></p>
</section>

<div class="tr-grid tr-grid--halves treasury">
    <?php foreach (['in' => [$ins, $totalIn, 'success', 'treasury.where_from'], 'out' => [$outs, $totalOut, 'danger', 'treasury.where_to']] as $dir => [$rows, $total, $tone, $title]): ?>
    <section class="card">
        <div class="card__head"><h2><?= e(t($title)) ?></h2><strong class="text-<?= e($tone) ?>"><?= e($money($total)) ?></strong></div>
        <?php if ($rows === []): ?>
            <p class="muted sum-pad"><?= e(t('treasury.nothing_period')) ?></p>
        <?php else: ?>
            <ul class="tr-bars sum-pad">
                <?php foreach ($rows as $cat => $v): $pct = $total > 0 ? $v[$dir] / $total * 100 : 0; ?>
                    <li>
                        <a class="tr-bars__label" href="<?= e(url('/treasury/journal', ['category' => $cat, 'from' => $from, 'to' => $to, 'account_id' => $accountId])) ?>"><?= e(t('treasury_category.' . $cat)) ?></a>
                        <span class="tr-bars__value"><?= e($money($v[$dir])) ?> <small class="muted"><?= e($share($v[$dir], $total)) ?></small></span>
                        <span class="tr-bars__track"><span class="tr-bars__fill tr-bars__fill--<?= e($tone) ?>" style="width: <?= e(number_format(max(1, $pct), 1, '.', '')) ?>%"></span></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
    <?php endforeach; ?>
</div>

<section class="card treasury">
    <div class="card__head"><h2><?= e(t('treasury.statement')) ?></h2><span class="muted"><?= e(t('treasury.statement_hint')) ?></span></div>
    <div class="table-wrap">
        <table class="table dir-table">
            <thead><tr>
                <th><?= e(t('treasury.account')) ?></th><th class="dt-right"><?= e(t('treasury.opening')) ?></th>
                <th class="dt-right"><?= e(t('treasury.kpi_in')) ?></th><th class="dt-right"><?= e(t('treasury.kpi_out')) ?></th>
                <th class="dt-right"><?= e(t('treasury.variation')) ?></th>
                <th class="dt-right"><?= e(t('treasury.closing_balance')) ?></th><th class="dt-right"><?= e(t('treasury.kpi_count')) ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($statement as $s): $var = round($s['closing'] - $s['opening'], 2); ?>
                <tr class="row-link" data-href="<?= e(url('/treasury/accounts/' . $s['id'])) ?>" tabindex="0">
                    <td><span class="dir-name"><span class="td-account__icon td-account__icon--<?= e($s['kind']) ?>"><i data-lucide="<?= e(['cash' => 'banknote', 'mobile' => 'smartphone', 'bank' => 'landmark'][$s['kind']] ?? 'wallet') ?>"></i></span>
                        <span><a href="<?= e(url('/treasury/accounts/' . $s['id'])) ?>"><strong><?= e(account_label($s)) ?></strong></a><span class="cell-id__sub"><?= e($s['code'] . ' · ' . t('treasury_kind.' . $s['kind'])) ?></span></span></span></td>
                    <td class="dt-right nowrap"><?= e(format_currency($s['opening'], $s['currency'])) ?></td>
                    <td class="dt-right nowrap"><?= $s['in'] ? '<span class="text-success">+' . e(format_currency($s['in'], $s['currency'])) . '</span>' : '<span class="muted">—</span>' ?></td>
                    <td class="dt-right nowrap"><?= $s['out'] ? '<span class="text-danger">−' . e(format_currency($s['out'], $s['currency'])) . '</span>' : '<span class="muted">—</span>' ?></td>
                    <td class="dt-right nowrap"><?= $var ? '<span class="fx-pill fx-pill--' . ($var > 0 ? 'good' : 'bad') . '">' . ($var > 0 ? '+' : '−') . e(format_currency(abs($var), $s['currency'])) . '</span>' : '<span class="muted">—</span>' ?></td>
                    <td class="dt-right nowrap"><strong><?= e(format_currency($s['closing'], $s['currency'])) ?></strong></td>
                    <td class="dt-right"><?= e(format_number($s['count'])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot><tr>
                <th><?= e(t('common.total')) ?></th><th class="dt-right nowrap"><?= e(format_money($sum('opening_usd'))) ?></th>
                <th class="dt-right nowrap">+<?= e(format_money($sum('in_usd'))) ?></th><th class="dt-right nowrap">−<?= e(format_money($sum('out_usd'))) ?></th>
                <th class="dt-right nowrap"><?php $change = round($sum('closing_usd') - $sum('opening_usd'), 2); ?><?= e(($change > 0 ? '+' : ($change < 0 ? '−' : '')) . format_money(abs($change))) ?></th>
                <th class="dt-right nowrap"><?= e(format_money($sum('closing_usd'))) ?></th><th class="dt-right"><?= e(format_number((int) $sum('count'))) ?></th>
            </tr></tfoot>
        </table>
    </div>
</section>

<section class="card treasury">
    <div class="card__head"><div><h2><?= e(t('treasury.forecast')) ?></h2><span class="muted"><?= e(t('treasury.forecast_intro')) ?></span></div><strong><?= e(format_money($forecast['total'])) ?></strong></div>
    <div class="sum-forecast">
        <?php foreach (['overdue' => 'bad', 'week' => 'warn', 'month' => '', 'later' => ''] as $key => $tone): $v = (float) $forecast[$key]; ?>
            <div class="sum-forecast__item<?= $tone && $v > 0 ? ' sum-forecast__item--' . $tone : '' ?>"><span><?= e($forecastLabels[$key]) ?></span><strong><?= e(format_money($v)) ?></strong>
                <span class="tr-bars__track"><span class="tr-bars__fill tr-bars__fill--<?= $tone === 'bad' ? 'danger' : 'success' ?>" style="width: <?= e(number_format($forecast['total'] > 0 ? max(1, $v / $forecast['total'] * 100) : 0, 1, '.', '')) ?>%"></span></span></div>
        <?php endforeach; ?>
    </div>
</section>
