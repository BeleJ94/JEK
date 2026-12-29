<?php
/**
 * Saisie de mouvements de stock, pour un ou plusieurs articles à la fois.
 * En haut, ce qui est commun (type, dépôt, état, motif, date, pièce) ; en dessous, le tableau des articles : on cherche,
 * on tape une quantité sur chaque article concerné, la sélection se résume à droite (js/movement.js).
 * Les lignes saisies sont envoyées dans lines[article][quantity | counted | unit_cost] ; l'enregistrement passe par la
 * fenêtre de confirmation commune, qui les reprend (bloc [data-confirm-parked]).
 *
 * @var list<string> $types types que l'utilisateur peut saisir  @var string $type  @var string $state état prérempli  @var int|string|null $productId
 * @var int|string|null $warehouseId  @var int|null $back article vers lequel revenir  @var list<array> $products  @var array $lines saisie à reprendre
 * @var list<array> $warehouses dépôts d'origine  @var list<array> $destinations dépôts de destination (tous sites)
 * @var bool $needsApproval entrée et sortie hors vente soumises à la Direction  @var bool $canSell motif « Vente » proposé  @var list<array> $sales réservations à livrer  @var ?int $saleId
 * @var list<array> $suppliers  @var bool $canCosts  @var \App\Domain\RateTable $rates
 */
$view->share('pageScripts', ['js/currency.js', 'js/movement.js']);
$destinationsBySite = [];
foreach ($destinations as $w) {
    $destinationsBySite[$w['site_name']][] = $w;
}
if (count($destinations) < 2 || $warehouses === []) {
    $types = array_values(array_diff($types, ['transfer']));
}
$type = in_array($type, $types, true) ? $type : ($types[0] ?? 'in');
$warehouseId = $warehouseId ?: ($warehouses[0]['id'] ?? null);
$reasons = [];
foreach (\App\Domain\Movement::manualReasons() + ['out_bad' => array_values(array_diff(\App\Domain\Movement::BAD_OUT_REASONS, [\App\Domain\Movement::TRANSIT]))] as $key => $list) {
    $reasons[$key] = array_map(static fn (string $r): array => ['value' => $r, 'label' => t('movement_reason.' . $r)], $list);
}
// Une vente sort par la livraison de sa réservation : ce motif remplace le tableau des articles par la liste à livrer (_sale).
// Achat du dépôt : seulement par la réception d'une commande fournisseur.
if ($needsApproval) {
    $reasons['in'] = array_values(array_filter($reasons['in'], static fn (array $r): bool => $r['value'] !== 'purchase'));
    // Un retour client se constate sur sa réservation : ici, dernier recours.
    usort($reasons['in'], static fn (array $a, array $b): int => ($a['value'] === 'return') <=> ($b['value'] === 'return'));
}
if ($canSell) {
    array_unshift($reasons['out'], ['value' => \App\Domain\Movement::SALE, 'label' => t('movement_reason.sale')]);
}
$err = static fn (string $name): string => field_error($name) ? '<span class="error">' . e(field_error($name)) . '</span>' : '';
$help = ['in' => t($needsApproval ? 'movements.help_in_ask' : 'movements.help_in'), 'out' => t('movements.help_out'), 'transfer' => t('movements.help_transfer'), 'adjust' => t('movements.help_adjust'),
    'downgrade' => t('movements.help_downgrade'), 'restore' => t('movements.help_restore')];
$categories = array_values(array_unique(array_filter(array_column($products, 'category'))));
sort($categories);
// Erreur d'une saisie à un seul article (ancien envoi) : montrée au même endroit que celles du tableau.
$linesError = $saleId !== null ? null : field_error('lines') ?? field_error('quantity') ?? field_error('counted') ?? field_error('product_id');
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="arrow-left-right"></i></span>
        <div><h1><?= e(t('movements.new')) ?></h1><div class="page-title__meta"><span><?= e(t('movements.new_intro')) ?></span></div></div>
    </div>
</div>

<?php if ($products === []): ?>
    <section class="card"><p class="empty"><?= e(t('movements.no_product')) ?> <a href="<?= e(url('/products/create')) ?>"><?= e(t('products.new')) ?></a></p></section>
<?php else: ?>
<form method="post" action="<?= e(url('/movements')) ?>" class="mv" autocomplete="off" data-movement-form data-confirm-kind="create">
    <?= csrf_field() ?>
    <?php if ($back !== null): ?><input type="hidden" name="back" value="<?= e($back) ?>"><?php endif; ?>

    <section class="card mv-head">
        <div class="mv-head__type">
            <div class="segmented" role="radiogroup" aria-label="<?= e(t('fields.type')) ?>">
                <?php foreach ($types as $option): ?>
                    <label><input type="radio" name="type" value="<?= e($option) ?>"<?= $option === $type ? ' checked' : '' ?> data-mv-type><span><?= e(t('movement_type.' . $option)) ?></span></label>
                <?php endforeach; ?>
            </div>
            <p class="hint" data-mv-help><?= e($help[$type]) ?></p>
        </div>
        <div class="mv-head__fields">
            <div class="field">
                <label for="mv-warehouse" class="required" data-mv-warehouse-label data-label="<?= e(t('fields.warehouse_id')) ?>" data-label-transfer="<?= e(t('movements.from_warehouse')) ?>"><?= e(t('fields.warehouse_id')) ?></label>
                <select id="mv-warehouse" name="warehouse_id" class="input" required data-mv-warehouse>
                    <?php foreach ($warehouses as $w): ?>
                        <option value="<?= e($w['id']) ?>"<?= (string) $warehouseId === (string) $w['id'] ? ' selected' : '' ?>><?= e($w['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <?= $err('warehouse_id') ?>
            </div>
            <div class="field" data-mv-for="transfer">
                <label for="mv-to" class="required"><?= e(t('fields.to_warehouse_id')) ?></label>
                <select id="mv-to" name="to_warehouse_id" class="input" required data-mv-to>
                    <option value=""></option>
                    <?php foreach ($destinationsBySite as $site => $list): ?>
                        <optgroup label="<?= e($site) ?>">
                        <?php foreach ($list as $w): ?>
                            <option value="<?= e($w['id']) ?>"<?= (string) old('to_warehouse_id') === (string) $w['id'] ? ' selected' : '' ?>><?= e($w['name']) ?></option>
                        <?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?>
                </select>
                <?= $err('to_warehouse_id') ?>
                <?php if (count($destinationsBySite) > 1): ?><span class="hint"><?= e(t('movements.transfer_site_hint')) ?></span><?php endif; ?>
            </div>
            <div class="field" data-mv-for="in out transfer adjust" title="<?= e(t('movements.state_hint')) ?>">
                <span class="label"><?= e(t('fields.state_of_goods')) ?></span>
                <div class="segmented segmented--sm" role="radiogroup" aria-label="<?= e(t('fields.state_of_goods')) ?>">
                    <?php foreach (\App\Domain\Movement::STATES as $option): ?>
                        <label><input type="radio" name="state" value="<?= e($option) ?>"<?= $option === $state ? ' checked' : '' ?> data-mv-state><span><?= e(t('stock_state.' . $option)) ?></span></label>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="field" data-mv-for="in out downgrade restore">
                <label for="mv-reason" class="required"><?= e(t('fields.reason')) ?></label>
                <select id="mv-reason" name="reason" class="input" required data-mv-reason data-value="<?= e($saleId !== null ? 'sale' : old('reason')) ?>"></select>
                <?= $err('reason') ?>
            </div>
            <?php if ($needsApproval): ?>
            <p class="mv-head__buy" data-mv-for="in"><i data-lucide="clipboard-list"></i><span><?= e(t('exits.purchase_hint')) ?></span><a class="btn btn--sm" href="<?= e(url('/purchases', ['status' => 'to_receive'])) ?>"><?= e(t('exits.purchase_link')) ?></a></p>
            <?php endif; ?>
            <div class="field" data-mv-nosale data-mv-norequest>
                <label for="mv-date" class="required"><?= e(t('fields.moved_on')) ?></label>
                <input id="mv-date" type="date" name="moved_on" class="input" required value="<?= e(old('moved_on', date('Y-m-d'))) ?>" max="<?= e(date('Y-m-d')) ?>">
                <?= $err('moved_on') ?>
            </div>
            <?php if (!$needsApproval): ?>
            <div class="field" data-mv-for="in">
                <label for="mv-supplier"><?= e(t('fields.supplier_id')) ?></label>
                <select id="mv-supplier" name="supplier_id" class="input">
                    <option value="">—</option>
                    <?php foreach ($suppliers as $s): ?>
                        <option value="<?= e($s['id']) ?>"<?= (string) old('supplier_id') === (string) $s['id'] ? ' selected' : '' ?>><?= e($s['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <?= $err('supplier_id') ?>
            </div>
            <?php endif; ?>
            <?php if ($canCosts && !$needsApproval && $rates->codes() !== []): ?>
            <div class="field" data-mv-for="in">
                <label for="mv-currency"><?= e(t('purchases.currency')) ?></label>
                <select id="mv-currency" name="cost_currency" class="input" data-mv-currency>
                    <?php foreach (['USD', ...$rates->codes()] as $code): ?><option value="<?= e($code) ?>"<?= old('cost_currency') === $code ? ' selected' : '' ?>><?= e(t('currency.' . $code)) ?></option><?php endforeach; ?>
                </select>
                <?= $view->partial('partials/fx_rates', ['rates' => $rates]) ?>
                <?= $err('cost_currency') ?>
            </div>
            <?php endif; ?>
            <div class="field" data-mv-nosale>
                <label for="mv-document"><?= e(t('fields.document')) ?></label>
                <input id="mv-document" name="document" class="input" maxlength="60" value="<?= e(old('document')) ?>" placeholder="<?= e(t('movements.document_placeholder')) ?>">
                <?= $err('document') ?>
            </div>
            <div class="field mv-head__notes" data-mv-nosale>
                <label for="mv-notes"><?= e(t('fields.notes')) ?></label>
                <input id="mv-notes" name="notes" class="input" maxlength="255" value="<?= e(old('notes')) ?>">
                <?= $err('notes') ?>
            </div>
        </div>
    </section>

    <div class="mv-body" data-mv-nosale>
        <section class="card mv-items">
            <div class="mv-items__bar">
                <div class="mv-search">
                    <i data-lucide="search"></i>
                    <input type="search" class="input" placeholder="<?= e(t('movements.search_placeholder')) ?>" aria-label="<?= e(t('movements.search_placeholder')) ?>" title="<?= e(t('movements.search_keys')) ?>" data-mv-search>
                </div>
                <?php if ($categories !== []): ?>
                <select class="input" aria-label="<?= e(t('fields.category_id')) ?>" data-mv-category>
                    <option value=""><?= e(t('fields.category_id')) ?> : <?= e(t('common.all_f')) ?></option>
                    <?php foreach ($categories as $category): ?>
                        <option value="<?= e($category) ?>"><?= e($category) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php endif; ?>
                <label class="mv-only"><input type="checkbox" data-mv-only> <?= e(t('movements.only_selected')) ?> <span class="chip" data-mv-count>0</span></label>
            </div>
            <p class="error mv-items__error" data-mv-error<?= $linesError ? '' : ' hidden' ?>><?= e($linesError ?? t('stock.error_no_line')) ?></p>
            <div class="table-wrap"><table class="display compact" data-mv-table></table></div>
            <p class="hint mv-items__hint"><i data-lucide="keyboard"></i><?= e(t('movements.items_hint')) ?> <?= e(t('movements.search_keys')) ?>.</p>
        </section>

        <aside class="card mv-cart" aria-live="polite">
            <div class="mv-cart__title">
                <h2><i data-lucide="list-checks"></i><?= e(t('movements.cart_title')) ?> <span class="chip" data-mv-count>0</span></h2>
                <button type="button" class="link-btn small" data-mv-clear hidden><?= e(t('movements.cart_clear')) ?></button>
            </div>
            <p class="empty" data-mv-cart-empty><?= e(t('movements.cart_empty')) ?></p>
            <ul class="mv-cart__lines" data-mv-cart></ul>
            <p class="mv-cart__total" data-mv-total hidden></p>
            <p class="stock-box__warning" data-mv-warning hidden><i data-lucide="triangle-alert"></i><span><?= e(t('movements.cart_warning')) ?></span></p>
            <?php if ($needsApproval): ?><p class="hint" data-mv-request hidden><i data-lucide="info" class="icon-inline"></i> <?= e(t('exits.form_hint')) ?></p><?php endif; ?>
            <div class="mv-cart__actions">
                <button type="submit" class="btn btn--primary"><i data-lucide="save"></i><span data-mv-save data-request="<?= e(t('exits.send')) ?>"><?= e(t('common.save')) ?></span></button>
                <button type="submit" class="btn" name="then" value="again"><i data-lucide="repeat"></i><span data-mv-save data-request="<?= e(t('exits.send_again')) ?>"><?= e(t('movements.save_again')) ?></span></button>
                <a class="btn btn--ghost" href="<?= e(url($back !== null ? '/products/' . $back : '/movements')) ?>"><?= e(t('common.cancel')) ?></a>
            </div>
        </aside>
    </div>

    <?php /* Lignes envoyées : une saisie par article sélectionné, tenue à jour par js/movement.js. */ ?>
    <div hidden data-confirm-parked data-mv-lines></div>
</form>
<?php if ($canSell) { echo $view->partial('movements/_sale', ['sales' => $sales, 'saleId' => $saleId]); } ?>
<script type="application/json" id="movement-data"><?= json_for_html([
    'selected' => $productId !== null && $productId !== '' ? (int) $productId : null,
    'products' => array_values($products),
    'warehouses' => array_column($destinations, 'name', 'id'),
    'reasons' => $reasons,
    'states' => ['good' => t('stock_state.good'), 'bad' => t('stock_state.bad')],
    'help' => $help,
    'lines' => $lines,
    'costs' => $canCosts && !$needsApproval,
    'approval' => $needsApproval,
]) ?></script>
<?php endif; ?>
