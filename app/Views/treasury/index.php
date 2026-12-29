<?php
/**
 * Tableau de bord de la trésorerie (TreasuryController::index), lu de haut en bas :
 *   1. Bandeau : disponible aujourd'hui (par nature), solde prévu dans 30 jours, actions rapides ;
 *   2. « À traiter » (seulement ce qui demande une action, chaque ligne mène au bon écran) et liquidité réelle et prévue ;
 *   3. Comptes (cartes cliquables vers la fiche) et échéances à régler (30 prochains jours, le reste replié).
 *
 * @var list<array> $accounts comptes actifs  @var array $receivables  @var array $chart {real, forecast}  @var array $next30 {in, out}
 * @var array $proofs {count, amount, overdue}  @var list<array> $cash état des caisses  @var list<array> $planned échéances ouvertes
 * @var bool $canManage  @var bool $canEditAccounts
 */
use App\Domain\Treasury;

$view->share('pageScripts', ['vendor/chart.umd.min.js', 'js/currency.js', 'js/treasury.js']);
$icons = ['cash' => 'banknote', 'mobile' => 'smartphone', 'bank' => 'landmark'];
$kindLabels = ['cash' => t('treasury_kind.cash'), 'mobile' => t('treasury_kind.mobile'), 'bank' => t('treasury_kind.bank')];
$today = date('Y-m-d');
$total = array_sum(array_map(static fn (array $a): float => (float) $a['balance_usd'], $accounts));
$byKind = array_fill_keys(Treasury::KINDS, 0.0);
foreach ($accounts as $a) {
    $byKind[$a['kind']] += (float) $a['balance_usd'];
}
$net30 = round($next30['in'] - $next30['out'], 2);
$cashById = array_column($cash, null, 'id');
$signed = static fn (float $v): string => $v === 0.0 ? format_money(0) : ($v > 0 ? '+' : '−') . format_money(abs($v));

// Échéances : en retard et à 30 jours visibles, le reste replié.
$horizon = date('Y-m-d', strtotime('+30 days'));
$soon = array_values(array_filter($planned, static fn (array $p): bool => $p['due_on'] <= $horizon));
$later = array_values(array_filter($planned, static fn (array $p): bool => $p['due_on'] > $horizon));
$late = array_filter($planned, static fn (array $p): bool => $p['due_on'] < $today);

// À traiter : uniquement ce qui demande une action. [ton, icône, libellé, valeur, lien]
$todo = [];
foreach ($cash as $c) {
    if (($c['open_days'] ?? 0) > 0) {
        $todo[] = [$c['open_days'] > 3 ? 'bad' : 'warn', 'lock-keyhole', t('treasury.todo_cash', ['account' => $c['name']]), t('treasury.n_days', ['n' => $c['open_days']]), url('/treasury/closings', ['account_id' => $c['id']])];
    }
}
if ($late !== []) {
    $todo[] = ['bad', 'calendar-x', t('treasury.todo_planned', ['n' => count($late)]), format_money(array_sum(array_map(static fn (array $p): float => (float) $p['amount_usd'], $late))), '#upcoming'];
}
if ($proofs['count'] > 0) {
    $todo[] = [$proofs['overdue'] > 0 ? 'bad' : 'warn', 'paperclip', t('treasury.todo_proofs', ['n' => $proofs['count']]), format_money($proofs['amount']), url('/treasury/journal', ['proof' => 'without', 'direction' => 'out'])];
}
if ($receivables['overdue'] > 0) {
    $todo[] = ['warn', 'receipt-text', t('treasury.todo_receivables'), format_money($receivables['overdue']), url('/treasury/position', ['days' => 7])];
}
$monthGap = (float) array_sum(array_column($cash, 'month_gap_usd'));
if ($monthGap !== 0.0) {
    $todo[] = ['warn', 'scale', t('treasury.todo_gap'), $signed($monthGap), url('/treasury/journal', ['category' => 'cash_difference', 'from' => date('Y-m-01')])];
}
$cashUrl = $cash !== [] ? url('/treasury/closings') : null;
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="wallet"></i></span>
        <div>
            <h1><?= e(t('treasury.overview')) ?></h1>
            <div class="page-title__meta"><span><?= e(t('treasury.overview_meta', ['date' => format_date($today), 'n' => count($accounts)])) ?></span></div>
        </div>
    </div>
    <div class="page-header__actions">
        <?php if ($canManage): ?>
            <?php if ($canTransfer): ?><a class="btn" href="<?= e(url('/treasury/create', ['type' => 'transfer', 'back' => '/treasury'])) ?>"><i data-lucide="arrow-left-right"></i><?= e(t('treasury.new_transfer')) ?></a><?php endif; ?>
            <a class="btn" href="<?= e(url('/treasury/create', ['type' => 'in', 'back' => '/treasury'])) ?>"><i data-lucide="arrow-down-to-line"></i><?= e(t('treasury.new_in')) ?></a>
            <a class="btn" href="<?= e(url('/treasury/create', ['type' => 'out', 'back' => '/treasury'])) ?>"><i data-lucide="arrow-up-from-line"></i><?= e(t('treasury.new_out')) ?></a>
        <?php endif; ?>
        <?php if ($cashUrl): ?><a class="btn btn--primary" href="<?= e($cashUrl) ?>"><i data-lucide="banknote"></i><?= e(t('treasury.open_cashbook')) ?></a><?php endif; ?>
    </div>
</div>

<div class="treasury" data-treasury-overview data-journal-url="<?= e(url('/treasury/journal')) ?>" data-position-url="<?= e(url('/treasury/position', ['days' => 30])) ?>" data-day-url="<?= e(url('/treasury/day')) ?>">
    <section class="card td-hero">
        <div class="td-hero__main">
            <span class="td-hero__label"><?= e(t('treasury.available_now')) ?></span>
            <strong class="td-hero__value<?= $total <= 0 ? ' text-danger' : '' ?>"><?= e(format_money($total)) ?></strong>
            <div class="td-hero__kinds">
                <?php foreach ($byKind as $kind => $amount): if ($amount == 0.0 && !in_array($kind, array_column($accounts, 'kind'), true)) { continue; } ?>
                    <span><i data-lucide="<?= e($icons[$kind]) ?>"></i><?= e($kindLabels[$kind]) ?> <strong><?= e(format_money($amount)) ?></strong></span>
                <?php endforeach; ?>
            </div>
        </div>
        <a class="td-hero__side" href="<?= e(url('/treasury/position', ['days' => 30])) ?>">
            <span class="td-hero__label"><?= e(t('treasury.in_30_days')) ?></span>
            <strong class="td-hero__value td-hero__value--sm"><?= e(format_money($total + $net30)) ?></strong>
            <span class="td-hero__flows"><span class="text-success">+<?= e(format_money($next30['in'])) ?></span> <span class="text-danger">−<?= e(format_money($next30['out'])) ?></span>
                <span class="fx-pill fx-pill--<?= $net30 >= 0 ? 'good' : 'bad' ?>"><?= e($signed($net30)) ?></span></span>
        </a>
    </section>

    <div class="tr-grid td-grid">
        <section class="card">
            <div class="card__head"><h2><i data-lucide="list-checks" class="icon-inline"></i> <?= e(t('treasury.todo')) ?></h2><?php if ($todo !== []): ?><span class="fx-pill fx-pill--warn"><?= e(format_number(count($todo))) ?></span><?php endif; ?></div>
            <?php if ($todo === []): ?>
                <div class="td-ok"><i data-lucide="check-circle-2"></i><span><?= e(t('treasury.todo_none')) ?></span></div>
            <?php else: ?>
                <ul class="td-todo">
                    <?php foreach ($todo as [$tone, $icon, $label, $value, $href]): ?>
                        <li><a href="<?= e($href) ?>" class="td-todo__item td-todo__item--<?= e($tone) ?>">
                            <i data-lucide="<?= e($icon) ?>"></i><span><?= e($label) ?></span><strong><?= e($value) ?></strong><i data-lucide="chevron-right" class="td-todo__go"></i>
                        </a></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <section class="card">
            <div class="card__head"><div><h2><?= e(t('treasury.liquidity')) ?></h2><span class="muted"><?= e(t('treasury.liquidity_sub', ['real' => count($chart['real']), 'forecast' => count($chart['forecast'])])) ?></span></div>
                <a class="btn btn--sm" href="<?= e(url('/treasury/position', ['days' => 30])) ?>"><i data-lucide="table-2"></i><?= e(t('treasury.position_detail')) ?></a></div>
            <div class="tr-bars-chart"><canvas data-liquidity-chart aria-label="<?= e(t('treasury.liquidity')) ?>"></canvas></div>
            <script type="application/json" data-liquidity-data><?= json_encode($chart + ['total' => round($total, 2)], JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
        </section>
    </div>

    <section class="card">
        <div class="card__head"><h2><?= e(t('treasury.accounts')) ?></h2><?php if ($canEditAccounts): ?><a class="btn btn--sm" href="<?= e(url('/treasury/accounts')) ?>"><i data-lucide="settings"></i><?= e(t('treasury.manage_accounts')) ?></a><?php endif; ?></div>
        <div class="td-accounts">
            <?php foreach ($accounts as $a): $c = $cashById[(int) $a['id']] ?? null; ?>
                <a class="td-account" href="<?= e(url('/treasury/accounts/' . $a['id'])) ?>">
                    <span class="td-account__icon td-account__icon--<?= e($a['kind']) ?>"><i data-lucide="<?= e($icons[$a['kind']] ?? 'wallet') ?>"></i></span>
                    <span class="td-account__name"><strong><?= e($a['name']) ?></strong><small><?= e($kindLabels[$a['kind']]) ?><?= $a['currency'] !== 'USD' ? ' · ' . e(t('treasury.worth', ['amount' => format_money($a['balance_usd'])])) : '' ?></small></span>
                    <strong class="td-account__balance"><?= e(format_currency((float) $a['balance'], $a['currency'])) ?></strong>
                    <span class="td-account__today">
                        <?php if ((float) $a['today_in'] || (float) $a['today_out']): ?>
                            <?= e(t('treasury.today_short')) ?> <span class="text-success">+<?= e(format_currency((float) $a['today_in'], $a['currency'])) ?></span> <span class="text-danger">−<?= e(format_currency((float) $a['today_out'], $a['currency'])) ?></span>
                        <?php else: ?><span class="muted"><?= e(t('treasury.no_move_today')) ?></span><?php endif; ?>
                    </span>
                    <?php if ($c !== null): ?>
                        <?php if ($c['open_days'] === null): ?><span class="fx-pill fx-pill--neutral"><?= e(t('treasury.never_closed')) ?></span>
                        <?php elseif ($c['open_days'] === 0): ?><span class="fx-pill fx-pill--good"><?= e(t('treasury.status_closed', ['day' => format_date((string) $c['last_closing'])])) ?></span>
                        <?php else: ?><span class="fx-pill fx-pill--<?= $c['open_days'] > 3 ? 'bad' : 'warn' ?>"><?= e(t('treasury.status_unclosed', ['n' => $c['open_days']])) ?></span><?php endif; ?>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="card" id="upcoming">
        <div class="card__head"><div><h2><?= e(t('treasury.upcoming')) ?></h2><span class="muted"><?= e(t('treasury.upcoming_sub')) ?></span></div>
            <?php if ($canManage): ?><button type="button" class="btn btn--sm btn--primary" data-dialog-open="dlg-plan"><i data-lucide="plus"></i><?= e(t('treasury.plan_add')) ?></button><?php endif; ?>
        </div>
        <?= $view->partial('treasury/planned_items', ['items' => $soon, 'accounts' => $accounts, 'rates' => $rates, 'canManage' => $canManage]) ?>
        <?php if ($later !== []): ?>
            <details class="td-later">
                <summary><?= e(t('treasury.later', ['n' => count($later)])) ?></summary>
                <?= $view->partial('treasury/planned_items', ['items' => $later, 'accounts' => $accounts, 'rates' => $rates, 'canManage' => $canManage, 'dialogs' => false]) ?>
            </details>
        <?php endif; ?>
    </section>
</div>
