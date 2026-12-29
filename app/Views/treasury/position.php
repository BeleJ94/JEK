<?php
/**
 * Position de trésorerie (TreasuryController::position) : comptes en lignes, jours en colonnes, à partir d'aujourd'hui.
 * Aujourd'hui = mouvements réels (+ échéances en retard) ; jours suivants = échéancier et factures à échéance.
 * Chaque compte se déplie par catégorie (treasury.js). Une cellule d'aujourd'hui ouvre les mouvements ; une cellule future le tableau de bord.
 * En tête : solde d'aujourd'hui + entrées − sorties prévues = solde final, et le point bas de la période (alerte s'il est négatif).
 * Une ligne « Solde fin de journée » suit le cumul ; les jours sans flux sont masqués par défaut (case à cocher).
 *
 * @var int $days  @var array $position {days, accounts, unassigned, totals, opening, closing, overdue_receipts}
 */
use App\Domain\Treasury;

$view->share('pageScripts', ['js/treasury.js']);
$p = $position;
$today = date('Y-m-d');
$fmt = static function (?float $v, string $currency = 'USD'): string {
    if ($v === null || abs($v) < 0.005) {
        return '<span class="muted">·</span>';
    }

    return '<span class="' . ($v > 0 ? 'pos' : 'neg') . '">' . ($v > 0 ? '+' : '−') . e(format_currency(abs($v), $currency)) . '</span>';
};
$dayLabel = static fn (string $d): string => format_date($d);
$cell = static function (string $day, ?float $v, ?int $accountId, ?string $category, string $currency = 'USD') use ($fmt, $today): string {
    $html = $fmt($v, $currency);
    if ($v === null || abs($v) < 0.005) {
        return $html;
    }
    $href = $day === $today
        ? url('/treasury/journal', array_filter(['from' => $day, 'to' => $day, 'account_id' => $accountId, 'category' => $category]))
        : url('/treasury');

    return '<a href="' . e($href) . '">' . $html . '</a>';
};
$groups = $p['accounts'];
$hasUnassigned = $p['unassigned']['cells'] !== [];
$dow = explode(',', t('treasury.dow'));
// Solde de fin de chaque jour, point bas, entrées et sorties prévues, jours sans flux.
$running = [];
$balance = (float) $p['opening'];
$low = [$balance, $today];
$in = 0.0;
$out = 0.0;
$empty = [];
foreach ($p['days'] as $d) {
    $balance = round($balance + (float) ($p['totals'][$d] ?? 0), 2);
    $running[$d] = $balance;
    if ($balance < $low[0]) {
        $low = [$balance, $d];
    }
    $cells = array_merge(array_map(static fn (array $a): float => (float) ($a['cells'][$d] ?? 0), $groups), [(float) ($p['unassigned']['cells'][$d] ?? 0)]);
    foreach ($groups as $a) {
        foreach ($a['rows'] as $rowCells) {
            $v = (float) ($rowCells[$d] ?? 0) * $a['factor'];
            if ($v > 0) {
                $in += $v;
            } else {
                $out -= $v;
            }
        }
    }
    foreach ($p['unassigned']['rows'] as $rowCells) {
        $v = (float) ($rowCells[$d] ?? 0);
        if ($v > 0) {
            $in += $v;
        } else {
            $out -= $v;
        }
    }
    $empty[$d] = $d !== $today && array_filter($cells, static fn (float $v): bool => abs($v) >= 0.005) === [];
}
$cls = static fn (string $d): string => trim(($d === $today ? 'is-today' : '') . (($empty[$d] ?? false) ? ' is-empty' : ''));
$hidden = count(array_filter($empty));
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="table-2"></i></span>
        <div>
            <h1><?= e(t('treasury.position')) ?></h1>
            <div class="page-title__meta"><span><?= e(t('treasury.position_intro')) ?></span></div>
        </div>
    </div>
    <div class="page-header__actions">
        <div class="mv-seg" role="group" aria-label="<?= e(t('treasury.horizon')) ?>">
            <?php foreach (Treasury::POSITION_DAYS as $d): ?>
                <a href="<?= e(url('/treasury/position', ['days' => $d])) ?>" class="mv-seg__link" aria-pressed="<?= $d === $days ? 'true' : 'false' ?>"><?= e(t('demand.days_short', ['days' => $d])) ?></a>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<section class="card treasury">
    <div class="cash-flow pos-flow">
        <div><span><?= e(t('treasury.opening_today')) ?></span><strong><?= e(format_money($p['opening'])) ?></strong></div>
        <i data-lucide="plus" aria-hidden="true"></i>
        <div><span><?= e(t('treasury.kpi_in')) ?></span><strong class="text-success"><?= e(format_money($in)) ?></strong></div>
        <i data-lucide="minus" aria-hidden="true"></i>
        <div><span><?= e(t('treasury.kpi_out')) ?></span><strong class="text-danger"><?= e(format_money($out)) ?></strong></div>
        <i data-lucide="equal" aria-hidden="true"></i>
        <div class="cash-flow__key"><span><?= e(t('treasury.closing_on', ['day' => $dayLabel(end($p['days']))])) ?></span><strong class="<?= $p['closing'] < 0 ? 'text-danger' : '' ?>"><?= e(format_money($p['closing'])) ?></strong></div>
    </div>
    <?php if ($low[0] < 0): ?>
        <div class="cash-hint cash-hint--warn pos-note"><i data-lucide="triangle-alert"></i><span><?= e(t('treasury.low_negative', ['amount' => format_money($low[0]), 'day' => $dayLabel($low[1])])) ?></span></div>
    <?php else: ?>
        <div class="cash-hint cash-hint--good pos-note"><i data-lucide="trending-up"></i><span><?= e(t('treasury.low_ok', ['amount' => format_money($low[0]), 'day' => $dayLabel($low[1])])) ?></span></div>
    <?php endif; ?>
    <?php if ($p['overdue_receipts'] > 0): ?>
        <p class="hint pos-note"><i data-lucide="receipt-text" class="icon-inline"></i> <?= e(t('treasury.overdue_note', ['amount' => format_money($p['overdue_receipts'])])) ?></p>
    <?php endif; ?>
</section>

<section class="card treasury">
    <div class="card__head"><h2><?= e(t('treasury.by_account_day')) ?></h2>
        <label class="pos-toggle"><input type="checkbox" data-pos-empty checked> <?= e(t('treasury.hide_empty_days', ['n' => $hidden])) ?></label>
        <button type="button" class="btn btn--sm" data-tree-toggle-all><i data-lucide="chevrons-up-down"></i><?= e(t('treasury.expand_all')) ?></button>
    </div>
    <div class="fx-scroll">
        <table class="fx-tree hide-empty" data-tree data-pos-table>
            <thead><tr>
                <th><?= e(t('treasury.account_flow')) ?></th>
                <th><?= e(t('treasury.opening')) ?></th>
                <?php foreach ($p['days'] as $d): ?><th class="<?= e($cls($d)) ?>"><small><?= e($dow[(int) date('N', strtotime($d)) - 1] ?? '') ?></small><?= e($d === $today ? t('treasury.today_cap') : date('d/m', strtotime($d))) ?></th><?php endforeach; ?>
                <th><?= e(t('treasury.closing_balance')) ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($groups as $i => $a): ?>
                <tr class="fx-tree__group" data-tree-group="a<?= e($i) ?>" aria-expanded="false" tabindex="0">
                    <td><?= e($a['code'] . ' — ' . account_label($a)) ?></td>
                    <td><?= e(format_currency($a['opening'], $a['currency'])) ?></td>
                    <?php foreach ($p['days'] as $d): ?><td class="<?= e($cls($d)) ?>"><?= $cell($d, $a['cells'][$d] ?? null, $a['id'], null, $a['currency']) ?></td><?php endforeach; ?>
                    <td><strong><?= e(format_currency($a['closing'], $a['currency'])) ?></strong></td>
                </tr>
                <?php foreach ($a['rows'] as $cat => $cells): ?>
                    <tr class="fx-tree__child" data-tree-child="a<?= e($i) ?>" hidden>
                        <td><?= e(t('treasury_category.' . $cat)) ?></td><td></td>
                        <?php foreach ($p['days'] as $d): ?><td class="<?= e($cls($d)) ?>"><?= $cell($d, $cells[$d] ?? null, $a['id'], $cat, $a['currency']) ?></td><?php endforeach; ?>
                        <td></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($a['rows'] === []): ?>
                    <tr class="fx-tree__child" data-tree-child="a<?= e($i) ?>" hidden><td colspan="<?= count($p['days']) + 3 ?>"><?= e(t('treasury.no_flow')) ?></td></tr>
                <?php endif; ?>
            <?php endforeach; ?>
            <?php if ($hasUnassigned): ?>
                <tr class="fx-tree__group" data-tree-group="u" aria-expanded="false" tabindex="0">
                    <td><?= e(t('treasury.unassigned')) ?></td><td></td>
                    <?php foreach ($p['days'] as $d): ?><td class="<?= e($cls($d)) ?>"><?= $cell($d, $p['unassigned']['cells'][$d] ?? null, null, null) ?></td><?php endforeach; ?>
                    <td></td>
                </tr>
                <?php foreach ($p['unassigned']['rows'] as $cat => $cells): ?>
                    <tr class="fx-tree__child" data-tree-child="u" hidden>
                        <td><?= e(t('treasury_category.' . $cat)) ?></td><td></td>
                        <?php foreach ($p['days'] as $d): ?><td class="<?= e($cls($d)) ?>"><?= $cell($d, $cells[$d] ?? null, null, null) ?></td><?php endforeach; ?>
                        <td></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            <tr class="fx-tree__total">
                <td><?= e(t('common.total')) ?></td>
                <td><?= e(format_money($p['opening'])) ?></td>
                <?php foreach ($p['days'] as $d): ?><td class="<?= e($cls($d)) ?>"><?= $fmt($p['totals'][$d] ?? null) ?></td><?php endforeach; ?>
                <td><?= e(format_money($p['closing'])) ?></td>
            </tr>
            <tr class="fx-tree__running">
                <td><?= e(t('treasury.end_of_day')) ?></td>
                <td></td>
                <?php foreach ($p['days'] as $d): ?><td class="<?= e($cls($d)) ?><?= $running[$d] < 0 ? ' neg' : '' ?><?= $d === $low[1] ? ' is-low' : '' ?>"><?= e(format_money($running[$d])) ?></td><?php endforeach; ?>
                <td></td>
            </tr>
            </tbody>
        </table>
    </div>
    <p class="hint"><?= e(t('treasury.position_hint')) ?></p>
</section>
