<?php
/**
 * Fiche d'un article, en vue de synthèse : position de stock (bon état, réservé, disponible, mauvais état, seuil),
 * valeur et prix, puis derniers mouvements à gauche et, à droite, stock par dépôt, réservations en cours et repères.
 * La fiche se met à jour sur place après une activation ou une désactivation (js/live-page.js).
 *
 * @var list<array> $purchases commandes fournisseurs restant à recevoir (PurchaseRepository::openForProduct)
 * @var list<array> $transit expéditions en transit entre sites (TransferRepository::inTransitForProduct)
 * @var array $product  @var list<array> $levels  @var list<array> $movements  @var list<array> $reservations lignes réservées restant à livrer
 * @var bool $deletable  @var bool $canCosts  @var bool $canManage  @var bool $canMove  @var bool $canAdjust  @var bool $canReserve
 */
$view->share('pageScripts', ['js/live-page.js']);
$id = (int) $product['id'];
$unit = (string) $product['unit'];
$quantity = (float) $product['quantity'];
$bad = (float) $product['bad_quantity'];
$reserved = (float) $product['reserved_quantity'];
$free = max(0.0, $quantity - $reserved);
$threshold = (float) $product['alert_threshold'];
$cost = (float) $product['cost'];
$price = $product['price'] !== null ? (float) $product['price'] : null;
$isActive = (int) $product['is_active'] === 1;
$level = !$isActive ? 'inactive' : ($quantity <= 0 ? 'out' : ($quantity <= $threshold ? 'low' : 'ok'));
$tone = ['inactive' => 'muted', 'out' => 'danger', 'low' => 'warning', 'ok' => 'success'][$level];
$move = static fn (string $type, ?int $warehouse = null): string => url('/movements/create', ['type' => $type, 'product_id' => $id, 'warehouse_id' => $warehouse]);
// Jauge : bon état (non réservé + réservé) rapporté au plus grand du stock et du seuil, avec un peu d'air.
$scale = max($quantity, $threshold * 1.25, 1.0);
$pct = static fn (float $v): string => number_format(min(100.0, max(0.0, $v / $scale * 100)), 2, '.', '');
$tax = (int) $product['tax_enabled'] === 1 ? t('invoices.total_tax', ['rate' => format_qty($product['tax_rate'])]) : t('products.tax_none');
$tones = ['in' => 'success', 'out' => 'warning', 'transfer' => 'info', 'adjust' => 'neutral', 'downgrade' => 'danger', 'restore' => 'info'];
$canAct = $canMove && $isActive;
?>
<div data-live-page data-t-error="<?= e(t('js.error_generic')) ?>">
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon<?= $level === 'out' ? ' page-title__icon--alert' : '' ?>"><i data-lucide="package"></i></span>
        <div>
            <h1><?= e($product['name']) ?> <?= badge($tone, t('stock_level.' . $level)) ?></h1>
            <div class="page-title__meta">
                <span><i data-lucide="hash"></i><?= e($product['sku']) ?></span>
                <?php if ($product['category_name']): ?><span><i data-lucide="tag"></i><?= e($product['category_name']) ?></span><?php endif; ?>
                <span><i data-lucide="ruler"></i><?= e($unit) ?></span>
                <?php if ($product['barcode']): ?><span><i data-lucide="scan-barcode"></i><?= e($product['barcode']) ?></span><?php endif; ?>
            </div>
        </div>
    </div>
    <div class="page-header__actions">
        <?= $view->partial('partials/currency_switch', ['currentUser' => $currentUser, 'currentPath' => $currentPath]) ?>
        <?php if ($canAct): ?>
            <a class="btn btn--primary" href="<?= e($move('in')) ?>"><i data-lucide="arrow-down-to-line"></i><?= e(t('movement_type.in')) ?></a>
            <a class="btn" href="<?= e($move('out')) ?>"><i data-lucide="arrow-up-from-line"></i><?= e(t('movement_type.out')) ?></a>
        <?php endif; ?>
        <?php if ($canReserve && $isActive && $free > 0): ?>
            <a class="btn" href="<?= e(url('/reservations/create', ['product_id' => $id])) ?>"><i data-lucide="bookmark-check"></i><?= e(t('reservations.reserve')) ?></a>
        <?php endif; ?>
        <?php if ($canAct || $canManage): ?>
        <div class="menu">
            <button type="button" class="btn" data-menu-toggle aria-haspopup="true" aria-expanded="false"><i data-lucide="ellipsis"></i><?= e(t('products.more')) ?></button>
            <div class="menu__list" hidden>
                <?php if ($canAct): ?>
                    <?php if (count($levels) > 1): ?><a href="<?= e($move('transfer')) ?>"><i data-lucide="arrow-left-right"></i><?= e(t('movement_type.transfer')) ?></a><?php endif; ?>
                    <?php if ($canAdjust): ?><a href="<?= e($move('adjust')) ?>"><i data-lucide="clipboard-check"></i><?= e(t('movement_type.adjust')) ?></a><?php endif; ?>
                    <?php if ($quantity > 0): ?><a href="<?= e($move('downgrade')) ?>"><i data-lucide="trending-down"></i><?= e(t('movement_type.downgrade')) ?></a><?php endif; ?>
                <?php endif; ?>
                <?php if ($canManage): ?>
                    <a href="<?= e(url("/products/$id/edit")) ?>"><i data-lucide="pencil"></i><?= e(t('common.edit')) ?></a>
                    <form method="post" action="<?= e(url("/products/$id/status")) ?>" data-live
                          data-confirm-title="<?= e(t($isActive ? 'products.deactivate' : 'products.activate')) ?>"
                          data-confirm="<?= e(t($isActive ? 'products.deactivate_confirm' : 'products.activate_confirm', ['name' => $product['name']])) ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="is_active" value="<?= $isActive ? '0' : '1' ?>">
                        <button type="submit"><i data-lucide="<?= $isActive ? 'toggle-left' : 'toggle-right' ?>"></i><?= e(t($isActive ? 'products.deactivate' : 'products.activate')) ?></button>
                    </form>
                    <?php if ($deletable): ?>
                        <form method="post" action="<?= e(url("/products/$id/delete")) ?>" data-confirm-title="<?= e(t('products.delete')) ?>" data-confirm="<?= e(t('products.delete_confirm', ['name' => $product['name']])) ?>">
                            <?= csrf_field() ?>
                            <button type="submit" class="is-danger"><i data-lucide="trash-2"></i><?= e(t('products.delete')) ?></button>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>

<section class="card pf-summary">
    <div class="pf-block">
        <h2 class="pf-cap"><?= e(t('products.position')) ?></h2>
        <div class="pf-figs">
            <div class="pf-fig pf-fig--lead pf-fig--<?= e($level) ?>">
                <span class="pf-fig__label"><?= e(t('stock_state.good')) ?></span>
                <span class="pf-fig__value"><?= e(format_qty($quantity)) ?> <small><?= e($unit) ?></small></span>
            </div>
            <a class="pf-fig" href="<?= e(url('/reservations', ['product_id' => $id, 'status' => 'open'])) ?>">
                <span class="pf-fig__label"><i class="pf-dot pf-dot--reserved"></i><?= e(t('js.reserved')) ?></span>
                <span class="pf-fig__value"><?= e(format_qty($reserved)) ?></span>
            </a>
            <div class="pf-fig">
                <span class="pf-fig__label"><i class="pf-dot pf-dot--free"></i><?= e(t('js.available')) ?></span>
                <span class="pf-fig__value"><?= e(format_qty($free)) ?></span>
            </div>
            <div class="pf-fig<?= $bad > 0 ? ' pf-fig--low' : '' ?>">
                <span class="pf-fig__label"><?= e(t('stock_state.bad')) ?></span>
                <span class="pf-fig__value"><?= e(format_qty($bad)) ?></span>
            </div>
        </div>
        <div class="pf-gauge" role="img" aria-label="<?= e(t('products.good_stock') . ' : ' . format_qty($quantity) . ' ' . $unit) ?>">
            <span class="pf-gauge__free" style="width: <?= $pct($free) ?>%"></span><span class="pf-gauge__reserved" style="width: <?= $pct(min($reserved, $quantity)) ?>%"></span>
            <?php if ($threshold > 0): ?><i class="pf-gauge__mark" style="left: <?= $pct($threshold) ?>%"></i><?php endif; ?>
        </div>
        <p class="pf-note"><?= e($threshold > 0 ? t('products.threshold_at', ['threshold' => format_qty($threshold), 'unit' => $unit]) : t('products.no_threshold')) ?></p>
    </div>
    <?php if ($currentUser->can('amounts.view')): /* prix et valorisation : pas pour le magasinier */ ?>
    <div class="pf-block">
        <h2 class="pf-cap"><?= e(t('products.valuation')) ?></h2>
        <div class="pf-figs pf-figs--value">
            <div class="pf-fig">
                <span class="pf-fig__label"><?= e(t('fields.price')) ?></span>
                <span class="pf-fig__value"><?= $price !== null ? e(format_price($product, 'price')) : '—' ?><?php if ($product['price_amount'] !== null): ?> <small>= <?= e(format_money($price)) ?></small><?php endif; ?></span>
            </div>
            <?php if ($canCosts): ?>
            <div class="pf-fig">
                <span class="pf-fig__label"><?= e(t('fields.cost')) ?></span>
                <span class="pf-fig__value"><?= e(format_money($cost)) ?></span>
            </div>
            <div class="pf-fig<?= $price !== null && $price < $cost ? ' pf-fig--out' : '' ?>">
                <span class="pf-fig__label"><?= e(t('products.margin')) ?></span>
                <span class="pf-fig__value"><?= $price !== null ? e(format_money($price - $cost)) : '—' ?><?php if ($price !== null && $price > 0): ?> <small><?= e(format_number(($price - $cost) / $price * 100)) ?> %</small><?php endif; ?></span>
            </div>
            <div class="pf-fig">
                <span class="pf-fig__label"><?= e(t('dashboard.stock_value')) ?></span>
                <span class="pf-fig__value"><?= e(format_stock_value(($quantity + $bad) * $cost)) ?></span>
            </div>
            <?php endif; ?>
            <div class="pf-fig">
                <span class="pf-fig__label"><?= e(t('dashboard.sale_value')) ?></span>
                <span class="pf-fig__value"><?= $price !== null ? e(format_stock_value($quantity * $price)) : '—' ?></span>
            </div>
        </div>
        <p class="pf-note"><?= e(t('products.price_per', ['unit' => $unit])) ?> · <?= e($tax) ?><?php if ($canCosts): ?> · <?= e(t('products.cost_average')) ?><?php if ($bad > 0): ?> · <?= e(t('stock_state.good')) ?> : <?= e(format_stock_value($quantity * $cost)) ?> · <?= e(t('stock_state.bad')) ?> : <?= e(format_stock_value($bad * $cost)) ?><?php endif; ?><?php endif; ?></p>
    </div>
    <?php endif; ?>
</section>

<div class="grid grid--main-side pf-body">
    <section class="card pf-card">
        <div class="card__title">
            <h2><i data-lucide="history"></i><?= e(t('products.movements')) ?></h2>
            <?php if ($movements !== []): ?><a class="small" href="<?= e(url('/movements', ['product_id' => $id])) ?>"><?= e(t('products.all_movements')) ?></a><?php endif; ?>
        </div>
        <?php if ($movements === []): ?>
            <p class="empty"><?= e(t('products.movements_empty')) ?></p>
        <?php else: ?>
            <div class="table-wrap"><table class="table pf-table" data-no-dt>
                <thead><tr><th><?= e(t('js.date')) ?></th><th><?= e(t('fields.type')) ?></th><th><?= e(t('fields.warehouse_id')) ?></th>
                    <th class="num"><?= e(t('fields.quantity')) ?></th><th class="num"><?= e(t('js.balance_after')) ?></th><th><?= e(t('js.document')) ?></th></tr></thead>
                <tbody>
                <?php foreach ($movements as $m): ?>
                    <?php
                    $q = (float) $m['quantity'];
                    $type = (string) $m['type'];
                    $sign = $type === 'transfer' ? '⇄ ' : ($type === 'downgrade' ? '↘ ' : ($type === 'restore' ? '↗ ' : ($type === 'out' || ($type === 'adjust' && $q < 0) ? '−' : '+')));
                    $qtone = $type === 'transfer' ? 'move' : (in_array($sign, ['−', '↘ '], true) ? 'out' : 'in');
                    $isBad = ($m['state'] ?? 'good') === 'bad';
                    $sub = implode(' · ', array_filter([
                        in_array($type, ['in', 'out', 'downgrade', 'restore'], true) ? t('movement_reason.' . $m['reason']) : null,
                        $isBad && !in_array($type, ['downgrade', 'restore'], true) ? t('stock_state.bad') : null,
                    ]));
                    $doc = implode(' · ', array_filter([$m['document'], $m['supplier_name'], $m['notes']]));
                    ?>
                    <tr title="<?= e($m['reference'] . ' · ' . ($m['user_name'] ?? '—')) ?>">
                        <td class="nowrap"><?= e(format_date($m['moved_on'])) ?></td>
                        <td class="nowrap"><?= badge($tones[$type] ?? 'neutral', t('movement_type.' . $type)) ?><?php if ($sub !== ''): ?> <span class="muted small"><?= e($sub) ?></span><?php endif; ?></td>
                        <td><?= e($m['warehouse_name']) ?><?= $m['to_warehouse_name'] ? ' <span class="muted">→</span> ' . e($m['to_warehouse_name']) : '' ?></td>
                        <td class="num nowrap"><strong class="qty qty--<?= e($qtone) ?>"><?= e($sign . format_qty(abs($q))) ?></strong></td>
                        <td class="num nowrap"><?= e(format_qty($m['balance_after'])) ?></td>
                        <td class="pf-table__doc"><?php if ($m['voucher_id']): ?><a href="<?= e(url('/vouchers/' . $m['voucher_id'])) ?>"><?= e($m['voucher_reference']) ?></a><?= $doc !== '' ? ' · ' : '' ?><?php endif; ?><?= e($doc !== '' ? $doc : ($m['voucher_id'] ? '' : '—')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </section>

    <div class="pf-side">
        <section class="card pf-card">
            <?php
            // Répartition par site puis par dépôt : une ligne de total par site dès que l'article touche plusieurs sites.
            $bySite = [];
            foreach ($levels as $l) {
                $bySite[(int) $l['site_id']][] = $l;
            }
            $multiSite = count($bySite) > 1;
            ?>
            <div class="card__title"><h2><i data-lucide="warehouse"></i><?= e(t($multiSite ? 'products.by_site' : 'products.by_warehouse')) ?></h2></div>
            <table class="table pf-table" data-no-dt>
                <thead><tr><th><?= e(t('fields.warehouse_id')) ?></th><th class="num"><?= e(t('stock_state.good')) ?></th><th class="num"><?= e(t('js.reserved')) ?></th><th class="num"><?= e(t('stock_state.bad')) ?></th><?php if ($canAct): ?><th></th><?php endif; ?></tr></thead>
                <tbody>
                <?php foreach ($bySite as $siteLevels): ?>
                    <?php if ($multiSite): ?>
                        <?php $sum = static fn (string $k): float => array_sum(array_map(static fn (array $l): float => (float) $l[$k], $siteLevels)); ?>
                        <tr class="pf-site">
                            <th scope="rowgroup"><i data-lucide="map-pin"></i><?= e($siteLevels[0]['site_name']) ?></th>
                            <td class="num nowrap"><?= e(format_qty($sum('quantity'))) ?></td>
                            <td class="num nowrap"><?= $sum('reserved_quantity') > 0 ? e(format_qty($sum('reserved_quantity'))) : '—' ?></td>
                            <td class="num nowrap"><?= $sum('bad_quantity') > 0 ? e(format_qty($sum('bad_quantity'))) : '—' ?></td>
                            <?php if ($canAct): ?><td></td><?php endif; ?>
                        </tr>
                    <?php endif; ?>
                <?php foreach ($siteLevels as $l): ?>
                    <tr<?= $multiSite ? ' class="pf-site__wh"' : '' ?>>
                        <td><strong><?= e($l['warehouse_name']) ?></strong></td>
                        <td class="num nowrap"><strong class="qty qty--<?= (float) $l['quantity'] > 0 ? 'in' : 'none' ?>"><?= e(format_qty($l['quantity'])) ?></strong></td>
                        <td class="num nowrap"><?= (float) $l['reserved_quantity'] > 0 ? e(format_qty($l['reserved_quantity'])) : '<span class="muted">—</span>' ?></td>
                        <td class="num nowrap"><?= (float) $l['bad_quantity'] > 0 ? '<strong class="qty qty--out">' . e(format_qty($l['bad_quantity'])) . '</strong>' : '<span class="muted">—</span>' ?></td>
                        <?php if ($canAct): ?>
                            <td class="nowrap pf-table__act">
                                <?php if ((int) $l['is_active'] === 1): ?>
                                    <a href="<?= e($move('in', (int) $l['warehouse_id'])) ?>" title="<?= e(t('movement_type.in')) ?>" aria-label="<?= e(t('movement_type.in') . ' · ' . $l['warehouse_name']) ?>"><i data-lucide="plus"></i></a>
                                    <?php if ((float) $l['quantity'] > 0): ?><a href="<?= e($move('out', (int) $l['warehouse_id'])) ?>" title="<?= e(t('movement_type.out')) ?>" aria-label="<?= e(t('movement_type.out') . ' · ' . $l['warehouse_name']) ?>"><i data-lucide="minus"></i></a><?php endif; ?>
                                <?php endif; ?>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                <?php endforeach; ?>
                <?php foreach ($transit ?? [] as $tr): ?>
                    <tr class="pf-transit">
                        <td><a href="<?= e(url('/transfers/' . $tr['id'])) ?>"><i data-lucide="truck"></i><?= e(t('transfers.in_transit')) ?></a><span class="cell-id__sub"><?= e($tr['reference'] . ' · ' . $tr['from_name'] . ' → ' . $tr['to_site']) ?></span></td>
                        <td class="num nowrap"><strong><?= e(format_qty($tr['quantity'])) ?></strong></td>
                        <td></td><td></td><?php if ($canAct): ?><td></td><?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </section>

        <?php if ($reservations !== []): ?>
        <section class="card pf-card">
            <div class="card__title">
                <h2><i data-lucide="bookmark-check"></i><?= e(t('products.open_reservations')) ?> <span class="badge badge--muted"><?= e(count($reservations)) ?></span></h2>
                <a class="small" href="<?= e(url('/reservations', ['product_id' => $id, 'status' => 'open'])) ?>"><?= e(t('common.all')) ?></a>
            </div>
            <ul class="pf-list">
                <?php foreach (array_slice($reservations, 0, 6) as $r): ?>
                    <li>
                        <a href="<?= e(url('/reservations/' . $r['id'])) ?>"><strong><?= e($r['customer_name']) ?></strong><small class="muted"><?= e($r['reference'] . ' · ' . format_date($r['reserved_on'])) ?></small></a>
                        <span class="nowrap"><strong><?= e(format_qty($r['remaining'])) ?></strong> <span class="muted"><?= e($unit) ?></span></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
        <?php endif; ?>

        <?php if (($purchases ?? []) !== []): ?>
        <section class="card pf-card">
            <div class="card__title">
                <h2><i data-lucide="clipboard-list"></i><?= e(t('products.open_purchases')) ?> <span class="badge badge--muted"><?= e(count($purchases)) ?></span></h2>
                <a class="small" href="<?= e(url('/purchases', ['status' => 'to_receive'])) ?>"><?= e(t('common.all')) ?></a>
            </div>
            <ul class="pf-list">
                <?php foreach (array_slice($purchases, 0, 6) as $po): ?>
                    <?php $late = $po['expected_on'] !== null && $po['expected_on'] < date('Y-m-d'); ?>
                    <li>
                        <a href="<?= e(url('/purchases/' . $po['id'])) ?>"><strong><?= e($po['supplier_name']) ?></strong><small class="muted"><?= e($po['reference'] . ' · ' . $po['warehouse_name'] . ($po['expected_on'] !== null ? ' · ' . t('products.expected', ['date' => format_date($po['expected_on'])]) : '')) ?></small><?php if ($late): ?> <span class="badge badge--danger"><?= e(t('purchases.late')) ?></span><?php endif; ?></a>
                        <span class="nowrap"><strong><?= e(format_qty($po['remaining'])) ?></strong> <span class="muted"><?= e($unit) ?></span></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
        <?php endif; ?>

        <section class="card pf-card">
            <div class="card__title"><h2><i data-lucide="info"></i><?= e(t('products.details')) ?></h2></div>
            <dl class="dl pf-dl">
                <dt><?= e(t('fields.alert_threshold')) ?></dt><dd><?= e($threshold > 0 ? format_qty($threshold) . ' ' . $unit : '—') ?></dd>
                <dt><?= e(t('fields.tax_rate')) ?></dt><dd><?= e((int) $product['tax_enabled'] === 1 ? format_qty($product['tax_rate']) . ' %' : t('products.tax_none')) ?></dd>
                <dt><?= e(t('fields.barcode')) ?></dt><dd><?= e($product['barcode'] ?: '—') ?></dd>
                <dt><?= e(t('fields.created_at')) ?></dt><dd><?= e(format_date($product['created_at'])) ?></dd>
                <?php if ($product['notes']): ?><dt><?= e(t('fields.notes')) ?></dt><dd><?= nl2br(e($product['notes'])) ?></dd><?php endif; ?>
            </dl>
        </section>
    </div>
</div>
</div>
