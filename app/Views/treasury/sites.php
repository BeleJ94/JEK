<?php
/**
 * Soldes entre sites (TreasuryController::sites) : pour chaque paire de sites, ce que l'un doit à l'autre (encaissements
 * faits pour l'autre site, virements entre sites), avec le détail des opérations. La marchandise reçue d'un autre site
 * est montrée au coût, à titre d'information, hors solde.
 *
 * @var array{pairs: list<array>, operations: list<array>} $balances  @var ?string $from  @var ?string $to
 * @var bool $partial seulement les opérations des caisses de l'utilisateur  @var bool $canManage  @var bool $canCosts  @var array<int, ?int> $settle site => [compte débiteur, compte créancier]
 */
$pairs = $balances['pairs'];
$ops = $balances['operations'];
$today = date('Y-m-d');
$kinds = ['collect' => ['hand-coins', t('treasury.sites_kind_collect')], 'transfer' => ['arrow-left-right', t('treasury.sites_kind_transfer')], 'goods' => ['truck', t('treasury.sites_kind_goods')]];
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="scale"></i></span>
        <div>
            <h1><?= e(t('treasury.sites_title')) ?></h1>
            <div class="page-title__meta"><span><?= e(t('treasury.sites_intro')) ?></span></div>
        </div>
    </div>
</div>

<form class="filters card" method="get" action="<?= e(url('/treasury/sites')) ?>">
    <div class="field"><label for="sb-from"><?= e(t('common.from')) ?></label><input id="sb-from" type="date" name="from" class="input" value="<?= e($from) ?>" max="<?= e($today) ?>"></div>
    <div class="field"><label for="sb-to"><?= e(t('common.to')) ?></label><input id="sb-to" type="date" name="to" class="input" value="<?= e($to) ?>" max="<?= e($today) ?>"></div>
    <div class="field"><button type="submit" class="btn"><i data-lucide="filter"></i><?= e(t('treasury.sites_apply')) ?></button></div>
</form>

<?php if ($partial): ?><p class="hint"><i data-lucide="info" class="icon-inline"></i> <?= e(t('treasury.sites_partial')) ?></p><?php endif; ?>
<?php if ($pairs === []): ?>
    <div class="empty-state card"><i data-lucide="scale"></i><p><?= e(t('treasury.sites_none')) ?></p></div>
<?php else: ?>
<div class="sb-grid">
    <?php foreach ($pairs as $p):
        $debtorName = $p['debtor'] === $p['a'] ? $p['a_name'] : $p['b_name'];
        $creditorName = $p['creditor'] === $p['a'] ? $p['a_name'] : $p['b_name'];
        [$fromAccount, $toAccount] = $settle[$p['key']] ?? [null, null];
        ?>
    <section class="card sb-pair">
        <h2 class="sb-pair__sites"><?= e($p['a_name']) ?> <i data-lucide="arrow-left-right"></i> <?= e($p['b_name']) ?></h2>
        <?php if ($p['amount'] < 0.005): ?>
            <p class="sb-pair__net sb-pair__net--zero"><i data-lucide="check"></i><?= e(t('treasury.sites_even')) ?></p>
        <?php else: ?>
            <p class="sb-pair__net"><?= e(t('treasury.sites_owes', ['debtor' => $debtorName, 'creditor' => $creditorName])) ?> <strong><?= e(format_money($p['amount'])) ?></strong></p>
        <?php endif; ?>
        <table class="sb-pair__rows">
            <tr><td><?= e(t('treasury.sites_collected_for', ['by' => $p['b_name'], 'for' => $p['a_name']])) ?></td><td class="num"><?= e(format_money($p['collect_b'])) ?></td></tr>
            <tr><td><?= e(t('treasury.sites_collected_for', ['by' => $p['a_name'], 'for' => $p['b_name']])) ?></td><td class="num"><?= e(format_money($p['collect_a'])) ?></td></tr>
            <tr><td><?= e(t('treasury.sites_sent', ['from' => $p['a_name'], 'to' => $p['b_name']])) ?></td><td class="num"><?= e(format_money($p['sent_a'])) ?></td></tr>
            <tr><td><?= e(t('treasury.sites_sent', ['from' => $p['b_name'], 'to' => $p['a_name']])) ?></td><td class="num"><?= e(format_money($p['sent_b'])) ?></td></tr>
            <?php if ($canCosts && ($p['goods_a'] > 0 || $p['goods_b'] > 0)): ?>
            <tr class="sb-pair__info"><td><?= e(t('treasury.sites_goods')) ?></td><td class="num"><?= e(format_money($p['goods_a'])) ?> / <?= e(format_money($p['goods_b'])) ?></td></tr>
            <?php endif; ?>
        </table>
        <?php if ($canManage && $p['amount'] >= 0.005 && $fromAccount !== null && $toAccount !== null): ?>
            <a class="btn btn--primary btn--sm" href="<?= e(url('/treasury/create', ['type' => 'transfer', 'account_id' => $fromAccount, 'to_account_id' => $toAccount,
                'amount' => number_format($p['amount'], 2, '.', ''), 'label' => t('treasury.sites_settle_label', ['debtor' => $debtorName, 'creditor' => $creditorName]), 'back' => '/treasury/sites'])) ?>"><i data-lucide="send"></i><?= e(t('treasury.sites_settle')) ?></a>
        <?php endif; ?>
    </section>
    <?php endforeach; ?>
</div>

<section class="card">
    <div class="card__head"><h2><?= e(t('treasury.sites_operations')) ?> <span class="badge badge--muted"><?= e(count($ops)) ?></span></h2></div>
    <div class="fx-scroll">
        <table class="table sb-ops">
            <thead><tr><th><?= e(t('treasury.sites_date')) ?></th><th><?= e(t('fields.type')) ?></th><th><?= e(t('fields.reference')) ?></th><th><?= e(t('treasury.sites_who')) ?></th><th class="num"><?= e(t('fields.amount')) ?></th></tr></thead>
            <tbody>
            <?php foreach ($ops as $o): if ($o['kind'] === 'goods' && !$canCosts) { continue; } ?>
                <tr<?= $o['kind'] === 'goods' ? ' class="sb-ops__info"' : '' ?>>
                    <td class="nowrap"><?= e(format_date($o['day'])) ?></td>
                    <td class="nowrap"><i data-lucide="<?= e($kinds[$o['kind']][0]) ?>" class="icon-inline"></i> <?= e($kinds[$o['kind']][1]) ?></td>
                    <td><a href="<?= e(url($o['link'])) ?>"><?= e($o['reference']) ?></a><?php if ($o['detail'] !== ''): ?><span class="cell-id__sub"><?= e($o['detail']) ?></span><?php endif; ?></td>
                    <td><?= e(t('treasury.sites_op_owes', ['debtor' => $o['debtor_name'], 'creditor' => $o['creditor_name']])) ?></td>
                    <td class="num nowrap"><?= e(format_money($o['amount'])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="hint"><?= e(t('treasury.sites_hint')) ?></p>
</section>
<?php endif; ?>
