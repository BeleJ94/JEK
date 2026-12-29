<?php
/**
 * Nouvelle commande fournisseur : fournisseur, dépôt de livraison, dates, référence du fournisseur, puis la grille
 * d'articles (quantité, coût unitaire proposé = coût moyen de l'article). js/purchase.js ajoute les lignes et calcule le total ;
 * le serveur refait tous les contrôles.
 *
 * @var list<array> $suppliers  @var list<array> $warehouses  @var list<array> $products
 * @var int|string|null $supplierId  @var int|null $productId  @var array $lines [idArticle => [quantity, unit_cost]]  @var \App\Domain\RateTable $rates
 */
$view->share('pageScripts', ['js/smart-select.js', 'js/currency.js', 'js/purchase.js']);
$err = static fn (string $name): string => field_error($name) ? '<span class="error">' . e(field_error($name)) . '</span>' : '';
$today = date('Y-m-d');
if ($lines === [] && $productId !== null) {
    $lines = [$productId => ['quantity' => '', 'unit_cost' => '']];
}
$initial = [];
foreach ($lines as $id => $line) {
    if (is_array($line)) {
        $initial[] = ['id' => (int) $id, 'quantity' => (string) ($line['quantity'] ?? ''), 'unit_cost' => (string) ($line['unit_cost'] ?? '')];
    }
}
$warehouseId = old('warehouse_id', $warehouses[0]['id'] ?? null);
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="clipboard-list"></i></span>
        <div><h1><?= e(t('purchases.new')) ?></h1><div class="page-title__meta"><span><?= e(t('purchases.new_intro')) ?></span></div></div>
    </div>
</div>

<?php if ($suppliers === [] || $products === []): ?>
    <section class="card"><p class="empty">
        <?= e(t($suppliers === [] ? 'purchases.no_supplier' : 'movements.no_product')) ?>
        <a href="<?= e(url($suppliers === [] ? '/suppliers/create' : '/products/create')) ?>"><?= e(t($suppliers === [] ? 'suppliers.new' : 'products.new')) ?></a>
    </p></section>
<?php else: ?>
<form method="post" action="<?= e(url('/purchases')) ?>" class="sd" autocomplete="off" data-purchase-form data-confirm-kind="create">
    <?= csrf_field() ?>
    <section class="card sd-head">
        <div class="sd-head__fields">
            <div class="field sd-head__wide">
                <label for="po-supplier" class="required"><?= e(t('purchases.supplier')) ?></label>
                <select id="po-supplier" name="supplier_id" class="input" required data-smart data-smart-placeholder="<?= e(t('purchases.supplier_placeholder')) ?>" data-smart-empty="<?= e(t('js.no_result')) ?>">
                    <option value=""></option>
                    <?php foreach ($suppliers as $s): ?><option value="<?= e($s['id']) ?>"<?= (string) $supplierId === (string) $s['id'] ? ' selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?>
                </select>
                <?= $err('supplier_id') ?>
            </div>
            <div class="field">
                <label for="po-ref"><?= e(t('purchases.supplier_ref')) ?></label>
                <input id="po-ref" name="supplier_ref" class="input" maxlength="60" value="<?= e(old('supplier_ref')) ?>">
                <?= $err('supplier_ref') ?>
            </div>
            <div class="field">
                <label for="po-warehouse" class="required"><?= e(t('purchases.deliver_to')) ?></label>
                <select id="po-warehouse" name="warehouse_id" class="input" required>
                    <?php foreach ($warehouses as $w): ?><option value="<?= e($w['id']) ?>"<?= (string) $warehouseId === (string) $w['id'] ? ' selected' : '' ?>><?= e((count(array_unique(array_column($warehouses, 'site_id'))) > 1 ? $w['site_name'] . ' · ' : '') . $w['name']) ?></option><?php endforeach; ?>
                </select>
                <?= $err('warehouse_id') ?>
            </div>
            <div class="field">
                <label for="po-date" class="required"><?= e(t('purchases.ordered_on')) ?></label>
                <input id="po-date" type="date" name="ordered_on" class="input" required value="<?= e(old('ordered_on', $today)) ?>" max="<?= e($today) ?>">
                <?= $err('ordered_on') ?>
            </div>
            <div class="field">
                <label for="po-expected"><?= e(t('purchases.expected_on')) ?></label>
                <input id="po-expected" type="date" name="expected_on" class="input" value="<?= e(old('expected_on')) ?>">
                <?= $err('expected_on') ?>
            </div>
            <?php if ($rates->codes() !== []): ?>
            <div class="field">
                <label for="po-currency"><?= e(t('purchases.currency')) ?></label>
                <select id="po-currency" name="currency" class="input" data-po-currency>
                    <?php foreach (['USD', ...$rates->codes()] as $code): ?><option value="<?= e($code) ?>"<?= old('currency') === $code ? ' selected' : '' ?>><?= e(t('currency.' . $code)) ?></option><?php endforeach; ?>
                </select>
                <span class="hint" data-po-rate hidden></span>
                <?= $view->partial('partials/fx_rates', ['rates' => $rates]) ?>
                <?= $err('currency') ?>
            </div>
            <?php endif; ?>
        </div>
    </section>

    <section class="card sd-lines">
        <div class="sd-lines__bar">
            <h2><i data-lucide="list"></i><?= e(t('purchases.lines')) ?> <span class="badge badge--muted" data-po-count>0</span></h2>
            <div class="sd-lines__add">
                <select id="po-add" class="input" data-smart data-smart-placeholder="<?= e(t('reservations.add_placeholder')) ?>" data-smart-empty="<?= e(t('js.no_result')) ?>" data-po-add aria-label="<?= e(t('reservations.add_placeholder')) ?>">
                    <option value=""></option>
                    <?php foreach ($products as $p): ?><option value="<?= e($p['id']) ?>" data-hint="<?= e($p['sku']) ?>"><?= e($p['name']) ?></option><?php endforeach; ?>
                </select>
            </div>
        </div>
        <?= $err('lines') ?>
        <div class="table-wrap">
            <table class="table sd-table">
                <thead><tr>
                    <th class="sd-table__no">#</th>
                    <th><?= e(t('fields.product_id')) ?></th>
                    <th class="num"><?= e(t('fields.quantity')) ?></th>
                    <th class="num"><?= e(t('fields.unit_cost')) ?></th>
                    <th class="num"><?= e(t('reservations.line_total')) ?></th>
                    <th></th>
                </tr></thead>
                <tbody data-po-lines></tbody>
            </table>
        </div>
        <p class="empty sd-lines__empty" data-po-empty><?= e(t('reservations.lines_empty')) ?></p>
    </section>

    <div class="sd-foot">
        <section class="card sd-foot__notes">
            <div class="field">
                <label for="po-notes"><?= e(t('fields.notes')) ?></label>
                <textarea id="po-notes" name="notes" class="input" rows="2" maxlength="255"><?= e(old('notes')) ?></textarea>
                <?= $err('notes') ?>
            </div>
        </section>
        <section class="card sd-totals" aria-live="polite">
            <dl><div class="sd-totals__grand"><dt><?= e(t('purchases.total')) ?></dt><dd data-po-total>—</dd></div><div data-po-usd hidden><dt><?= e(t('purchases.total_usd')) ?></dt><dd></dd></div></dl>
        </section>
    </div>

    <div class="form-actions sd-actions">
        <a class="btn" href="<?= e(url('/purchases')) ?>"><?= e(t('common.cancel')) ?></a>
        <button type="submit" class="btn btn--primary"><i data-lucide="save"></i><?= e(t('purchases.save')) ?></button>
    </div>
</form>
<script type="application/json" id="purchase-data"><?= json_for_html([
    'products' => array_column(array_map(static fn (array $p): array => ['id' => $p['id'], 'sku' => $p['sku'], 'name' => $p['name'], 'unit' => $p['unit'], 'cost' => $p['cost']], $products), null, 'id'),
    'lines' => $initial, 'text' => ['remove' => t('reservations.remove_line')],
]) ?></script>
<?php endif; ?>
