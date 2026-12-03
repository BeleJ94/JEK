<?php
/**
 * Lignes d'un tableau de mouvements (accueil, fiche d'un article).
 * @var list<array> $movements  @var bool $withProduct afficher l'article (inutile sur sa propre fiche)
 */
$withProduct ??= true;
$tones = ['in' => 'success', 'out' => 'warning', 'transfer' => 'info', 'adjust' => 'neutral', 'downgrade' => 'danger', 'restore' => 'info'];
?>
<?php foreach ($movements as $m): ?>
    <?php
    $quantity = (float) $m['quantity'];
    $type = (string) $m['type'];
    // Signe vu du stock en bon état pour un changement d'état : un déclassement le diminue, une remise en état l'augmente.
    $sign = $type === 'transfer' ? '⇄ ' : ($type === 'downgrade' ? '↘ ' : ($type === 'restore' ? '↗ ' : ($type === 'out' || ($type === 'adjust' && $quantity < 0) ? '−' : '+')));
    $tone = $type === 'transfer' ? 'move' : (in_array($sign, ['−', '↘ '], true) ? 'out' : 'in');
    $bad = ($m['state'] ?? 'good') === 'bad';
    $sub = array_filter([
        in_array($type, ['in', 'out', 'downgrade', 'restore'], true) ? t('movement_reason.' . $m['reason']) : null,
        $bad && !in_array($type, ['downgrade', 'restore'], true) ? t('stock_state.bad') : null,
    ]);
    ?>
    <tr>
        <td class="nowrap"><?= e(format_date($m['moved_on'])) ?><br><span class="muted small"><?= e($m['reference']) ?></span></td>
        <td><?= badge($tones[$type] ?? 'neutral', t('movement_type.' . $type)) ?><?php if ($sub !== []): ?><br><span class="muted small"><?= e(implode(' · ', $sub)) ?></span><?php endif; ?></td>
        <?php if ($withProduct): ?>
            <td><a href="<?= e(url('/products/' . $m['product_id'])) ?>"><strong><?= e($m['product_name']) ?></strong></a><br><span class="muted small"><?= e($m['sku']) ?></span></td>
        <?php endif; ?>
        <td><?= e($m['warehouse_name']) ?><?= $m['to_warehouse_name'] ? ' <span class="muted">→</span> ' . e($m['to_warehouse_name']) : '' ?></td>
        <td class="num nowrap"><strong class="qty qty--<?= e($tone) ?>"><?= e($sign . format_qty(abs($quantity))) ?></strong> <span class="muted"><?= e($m['unit']) ?></span></td>
        <td class="num nowrap"><?= e(format_qty($m['balance_after']) . ' ' . $m['unit']) ?><?php if ($bad): ?><br><span class="muted small"><?= e(t('stock_state.bad')) ?></span><?php endif; ?></td>
        <td><?= e(implode(' · ', array_filter([$m['document'], $m['supplier_name'], $m['notes']])) ?: '—') ?></td>
        <td><?= e($m['user_name'] ?? '—') ?></td>
    </tr>
<?php endforeach; ?>
