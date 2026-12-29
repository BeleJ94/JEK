<?php
/**
 * Sortie avec le motif « Vente » : on choisit la réservation à livrer, sans ressaisir les articles. Chaque formulaire est celui
 * de la livraison (POST /reservations/{id}/deliver) : sortie de stock, bon de livraison et reste à livrer en une fois.
 * js/movement.js montre ce bloc et ne garde que le dépôt choisi. Aucun montant ici : le Magasinier s'en sert.
 *
 * @var list<array> $sales réservations en cours, avec leurs lignes à remettre  @var ?int $saleId livraison refusée à reprendre
 */
$today = date('Y-m-d');
$oldLines = $saleId !== null && is_array(old('lines')) ? old('lines') : [];
$input = static fn (float $n): string => rtrim(rtrim(number_format($n, 3, ',', ''), '0'), ',');
?>
<section class="card mv-sale" data-mv-sale hidden>
    <div class="sd-lines__bar">
        <h2><i data-lucide="package-check"></i><?= e(t('movements.sale_title')) ?> <span class="chip" data-mv-sale-count>0</span></h2>
        <span class="muted sd-lines__hint"><?= e(t('movements.sale_hint')) ?></span>
    </div>
    <div class="mv-search mv-sale__search"><i data-lucide="search"></i><input type="search" class="input" placeholder="<?= e(t('movements.sale_search')) ?>" aria-label="<?= e(t('movements.sale_search')) ?>" data-mv-sale-search></div>
    <?php foreach ($sales as $s): $mine = $saleId === $s['id']; ?>
        <details class="mv-sale__item" data-mv-sale-item data-warehouse="<?= e($s['warehouse_id']) ?>" data-hay="<?= e(implode(' ', [$s['reference'], $s['invoice_reference'], $s['customer_name'], $s['customer_phone'], $s['receipts'], $s['credit_reference'], ...array_column($s['lines'], 'product_name')])) ?>"<?= $mine ? ' open' : '' ?>>
            <summary>
                <span class="mv-sale__who"><strong><?= e($s['customer_name']) ?></strong><span class="muted"><?= e(implode(' · ', array_filter([$s['reference'], $s['invoice_reference'], format_date($s['wanted_on'])]))) ?></span></span>
                <span class="mv-sale__what"><?= e(implode(', ', array_map(static fn (array $l): string => $l['product_name'] . ' × ' . format_qty($l['remaining']), $s['lines']))) ?></span>
                <?= $s['deliverable'] ? badge('success', t('deliveries.to_deliver')) : badge('warning', t('movements.sale_waiting')) ?>
            </summary>
            <?php if (!$s['deliverable']): ?>
                <div class="alert alert--warning"><i data-lucide="lock"></i><span><?= e(t('credit.error_unpaid')) ?></span></div>
            <?php else: ?>
            <form method="post" action="<?= e(url('/reservations/' . $s['id'] . '/deliver')) ?>" data-confirm-title="<?= e(t('reservations.deliver')) ?>" data-confirm="<?= e(t('reservations.deliver_confirm', ['customer' => $s['customer_name']])) ?>">
                <?= csrf_field() ?>
                <?php if ($s['receipts'] || $s['credit_reference']): ?><p class="ex-item__note"><i data-lucide="receipt" class="icon-inline"></i> <?= e(t('receipts.proof')) ?> : <strong><?= e(implode(', ', array_filter([$s['receipts'], $s['credit_reference']]))) ?></strong></p><?php endif; ?>
                <input type="hidden" name="sale_id" value="<?= e($s['id']) ?>">
                <?php if ($mine && ($error = field_error('lines') ?? field_error('delivered_on')) !== null): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
                <div class="table-wrap">
                    <table class="table sd-table" data-no-dt>
                        <thead><tr><th><?= e(t('fields.product_id')) ?></th><th class="num"><?= e(t('reservations.remaining')) ?></th><th class="num"><?= e(t('reservations.deliver_now')) ?></th></tr></thead>
                        <tbody>
                        <?php foreach ($s['lines'] as $l): ?>
                            <tr>
                                <td><strong><?= e($l['product_name']) ?></strong><span class="cell-id__sub"><?= e($l['sku']) ?></span></td>
                                <td class="num nowrap"><?= e(format_qty($l['remaining'])) ?> <span class="muted"><?= e($l['unit']) ?></span></td>
                                <td class="num nowrap"><input class="input sd-in" inputmode="decimal" name="lines[<?= e($l['line_id']) ?>]" value="<?= e(is_scalar($oldLines[$l['line_id']] ?? null) && $mine ? $oldLines[$l['line_id']] : $input((float) $l['remaining'])) ?>" aria-label="<?= e($l['product_name']) ?>"> <span class="sd-unit muted"><?= e($l['unit']) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="sd-inline">
                    <div class="field"><label for="sale-date-<?= e($s['id']) ?>"><?= e(t('fields.delivered_on')) ?></label><input id="sale-date-<?= e($s['id']) ?>" type="date" name="delivered_on" class="input" required value="<?= e($mine ? old('delivered_on', $today) : $today) ?>" max="<?= e($today) ?>"></div>
                    <button type="submit" class="btn btn--primary"><i data-lucide="package-check"></i><?= e(t('reservations.deliver')) ?></button>
                </div>
            </form>
            <?php endif; ?>
        </details>
    <?php endforeach; ?>
    <p class="empty" data-mv-sale-empty hidden><?= e(t('movements.sale_empty')) ?></p>
    <p class="hint" data-mv-sale-elsewhere data-text="<?= e(t('movements.sale_elsewhere')) ?>" hidden></p>
</section>
