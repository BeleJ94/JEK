<?php
/**
 * Journal des mouvements de stock : filtres, liste triable et exportable ; un clic sur une ligne ouvre sa fenêtre de détail
 * exportable (movements.js).
 * @var array $filters  @var array|null $product article sur lequel la liste est filtrée  @var list<array> $categories
 * @var list<array> $warehouses  @var list<array> $suppliers  @var array $today  @var list<string> $types  @var bool $canMove
 */
$sel = static fn (mixed $current, mixed $value): string => $current !== null && (string) $current === (string) $value ? ' selected' : '';
$view->share('pageScripts', ['js/movements.js']);
$icons = ['in' => 'arrow-down-to-line', 'out' => 'arrow-up-from-line', 'transfer' => 'arrow-left-right', 'adjust' => 'clipboard-check', 'downgrade' => 'trending-down', 'restore' => 'wrench'];
// Raccourcis de l'en-tête : les mouvements courants ; la remise en état se choisit dans le formulaire.
$shortcuts = array_values(array_diff($types, ['restore']));
if (count($warehouses) < 2) {
    $shortcuts = array_values(array_diff($shortcuts, ['transfer']));
}
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="arrow-left-right"></i></span>
        <div>
            <h1><?= e(t('nav.movements')) ?></h1>
            <div class="page-title__meta"><span><?= e(t('movements.today', ['total' => $today['total'], 'in' => $today['in'], 'out' => $today['out']])) ?></span></div>
        </div>
    </div>
    <div class="page-header__actions">
        <?= $view->partial('partials/export_buttons', ['table' => 'movements', 'exportTitle' => t('nav.movements')]) ?>
        <?php if ($canMove): ?>
            <?php foreach ($shortcuts as $i => $type): ?>
                <a class="btn<?= $i === 0 ? ' btn--primary' : '' ?>" href="<?= e(url('/movements/create', ['type' => $type, 'product_id' => $product['id'] ?? null])) ?>"><i data-lucide="<?= e($icons[$type]) ?>"></i><?= e(t('movement_type.' . $type)) ?></a>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<?php if ($product !== null): ?>
    <div class="alert alert--info"><i data-lucide="package"></i><div>
        <?= e(t('movements.for_product', ['product' => $product['sku'] . ' — ' . $product['name']])) ?>
        · <a href="<?= e(url('/products/' . $product['id'])) ?>"><?= e(t('movements.open_product')) ?></a>
        · <a href="<?= e(url('/movements')) ?>"><?= e(t('movements.all_products')) ?></a>
    </div></div>
<?php endif; ?>

<section class="card">
    <form class="filters" data-filters-for="movements">
        <?php if ($product !== null): ?><input type="hidden" name="product_id" value="<?= e($product['id']) ?>"><?php endif; ?>
        <div class="field">
            <label for="filter-type"><?= e(t('fields.type')) ?></label>
            <select id="filter-type" name="type" class="input" data-filter>
                <option value=""><?= e(t('common.all')) ?></option>
                <?php foreach (\App\Domain\Movement::TYPES as $type): ?>
                    <option value="<?= e($type) ?>"<?= $sel($filters['type'], $type) ?>><?= e(t('movement_type.' . $type)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="filter-mv-state"><?= e(t('fields.state_of_goods')) ?></label>
            <select id="filter-mv-state" name="state" class="input" data-filter>
                <option value=""><?= e(t('common.all')) ?></option>
                <?php foreach (\App\Domain\Movement::STATES as $state): ?>
                    <option value="<?= e($state) ?>"<?= $sel($filters['state'], $state) ?>><?= e(t('stock_state.' . $state)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php if (count($warehouses) > 1): ?>
        <div class="field">
            <label for="filter-warehouse"><?= e(t('fields.warehouse_id')) ?></label>
            <select id="filter-warehouse" name="warehouse_id" class="input" data-filter>
                <option value=""><?= e(t('filters.all_warehouses')) ?></option>
                <?php foreach ($warehouses as $warehouse): ?>
                    <option value="<?= e($warehouse['id']) ?>"<?= $sel($filters['warehouse_id'], $warehouse['id']) ?>><?= e($warehouse['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <div class="field">
            <label for="filter-from"><?= e(t('common.from')) ?></label>
            <input id="filter-from" type="date" name="from" class="input" value="<?= e($filters['from']) ?>" max="<?= e(date('Y-m-d')) ?>" data-filter>
        </div>
        <div class="field">
            <label for="filter-to"><?= e(t('common.to')) ?></label>
            <input id="filter-to" type="date" name="to" class="input" value="<?= e($filters['to']) ?>" max="<?= e(date('Y-m-d')) ?>" data-filter>
        </div>
        <button type="button" class="btn btn--sm filters__toggle" data-filters-toggle aria-expanded="false">
            <i data-lucide="sliders-horizontal"></i><?= e(t('common.more_filters')) ?><span class="filters__toggle-count" data-filters-more-count hidden></span>
        </button>
        <div class="filters__more" data-filters-more hidden>
            <div class="field">
                <label for="filter-reason"><?= e(t('fields.reason')) ?></label>
                <select id="filter-reason" name="reason" class="input" data-filter>
                    <option value=""><?= e(t('common.all')) ?></option>
                    <?php foreach (\App\Domain\Movement::reasons() as $reason): ?>
                        <option value="<?= e($reason) ?>"<?= $sel($filters['reason'], $reason) ?>><?= e(t('movement_reason.' . $reason)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="filter-category"><?= e(t('fields.category_id')) ?></label>
                <select id="filter-category" name="category_id" class="input" data-filter>
                    <option value=""><?= e(t('common.all_f')) ?></option>
                    <?php foreach ($categories as $category): ?>
                        <option value="<?= e($category['id']) ?>"<?= $sel($filters['category_id'], $category['id']) ?>><?= e($category['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php if ($suppliers !== []): ?>
            <div class="field">
                <label for="filter-supplier"><?= e(t('fields.supplier_id')) ?></label>
                <select id="filter-supplier" name="supplier_id" class="input" data-filter>
                    <option value=""><?= e(t('common.all')) ?></option>
                    <?php foreach ($suppliers as $supplier): ?>
                        <option value="<?= e($supplier['id']) ?>"<?= $sel($filters['supplier_id'], $supplier['id']) ?>><?= e($supplier['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
        </div>
    </form>
    <div class="table-wrap">
        <table class="display" data-table="movements" data-summary-url="<?= e(url('/products/{id}/summary')) ?>" data-voucher-url="<?= e(url('/vouchers/{id}')) ?>" data-source="<?= e(url('/movements/data')) ?>" data-row-link="<?= e(url('/products/{product_id}')) ?>" data-row-modal></table>
    </div>
</section>
