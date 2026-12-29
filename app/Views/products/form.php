<?php
/**
 * Création ou modification d'un article.
 * @var array $item  @var int|null $id  @var list<array> $categories  @var list<array> $warehouses  @var bool $canCosts  @var \App\Domain\RateTable $rates
 */
$view->share('pageScripts', ['js/currency.js']);
$currencies = ['USD', ...$rates->codes()];
$f = static fn (string $name, string $type = 'text', array $extra = []) => $view->partial('partials/field', $extra + [
    'name' => $name, 'labelKey' => 'fields.' . $name, 'type' => $type, 'value' => old($name, $item[$name] ?? null),
]);
// Nombre affiché dans un champ : point décimal, sans zéros inutiles.
$num = static fn (mixed $v, int $decimals = 2): string => $v === null || $v === '' ? '' : rtrim(rtrim(number_format((float) $v, $decimals, '.', ''), '0'), '.');
$categoryOptions = ['' => '—'] + array_column($categories, 'name', 'id');
// Une catégorie désactivée reste proposée sur l'article qui la porte déjà.
if (!empty($item['category_id']) && !isset($categoryOptions[$item['category_id']])) {
    $categoryOptions[$item['category_id']] = (string) ($item['category_name'] ?? '');
}
$warehouseOptions = array_column($warehouses, 'name', 'id');
// Prix ou coût avec sa monnaie ; sans aucun taux saisi, un simple champ en dollars.
$money = static function (string $name, ?string $value, string $currency, string $hint) use ($view, $currencies): string {
    if (count($currencies) === 1) {
        return $view->partial('partials/field', ['name' => $name, 'labelKey' => 'fields.' . $name, 'type' => 'text', 'value' => $value, 'attrs' => ['inputmode' => 'decimal'], 'hint' => $hint]);
    }

    return $view->partial('partials/money_field', ['name' => $name, 'value' => $value, 'currency' => $currency, 'currencies' => $currencies, 'hint' => $hint]);
};
$priceCurrency = (string) old('price_currency', $item['price_currency'] ?? 'USD');
$active = (bool) old('is_active', $item['is_active'] ?? true);
?>
<div class="page-header">
    <h1><?= e($title) ?></h1>
</div>
<form method="post" action="<?= e(url($id ? "/products/$id" : '/products')) ?>" class="card form form--sections" autocomplete="off">
    <?= csrf_field() ?>
    <fieldset class="form-section">
        <legend><i data-lucide="package"></i><?= e(t('products.section_identity')) ?></legend>
        <div class="form-grid">
            <?= $f('name', 'text', ['required' => true, 'class' => 'span-2', 'attrs' => ['maxlength' => 150, 'autofocus' => 'autofocus']]) ?>
            <?= $f('sku', 'text', ['attrs' => ['maxlength' => 40, 'placeholder' => t('products.sku_placeholder')], 'hint' => t('products.sku_hint')]) ?>
            <?= $f('barcode', 'text', ['attrs' => ['maxlength' => 60, 'inputmode' => 'numeric'], 'hint' => t('products.barcode_hint')]) ?>
            <?= $f('category_id', 'select', ['options' => $categoryOptions]) ?>
            <?= $f('unit', 'text', ['required' => true, 'attrs' => ['maxlength' => 20, 'list' => 'unit-list'], 'hint' => t('products.unit_hint')]) ?>
            <datalist id="unit-list">
                <?php foreach (explode('|', t('products.units')) as $unit): ?><option value="<?= e($unit) ?>"></option><?php endforeach; ?>
            </datalist>
        </div>
    </fieldset>

    <fieldset class="form-section">
        <legend><i data-lucide="coins"></i><?= e(t('products.section_values')) ?></legend>
        <div class="form-grid">
            <?php if ($canCosts): ?>
                <?= $money('cost', old('cost', $num($item['cost'] ?? null, 4)), (string) old('cost_currency', 'USD'), count($currencies) > 1 ? t('products.cost_hint_multi') : t('products.cost_hint', ['currency' => currency_symbol()])) ?>
            <?php endif; ?>
            <?= $money('price', old('price', $num($item['price_amount'] ?? $item['price'] ?? null)), $priceCurrency, count($currencies) > 1 ? t('products.price_hint_multi') : t('products.price_hint', ['currency' => currency_symbol()])) ?>
            <?php if (count($currencies) > 1): ?><?= $view->partial('partials/fx_rates', ['rates' => $rates]) ?><?php endif; ?>
            <?= $view->partial('partials/currency_setup', ['rates' => $rates]) ?>
            <div class="field">
                <label for="field-tax_rate"><?= e(t('fields.tax_rate')) ?></label>
                <div class="input-group"><input id="field-tax_rate" name="tax_rate" class="input" inputmode="decimal" value="<?= e(old('tax_rate', $num($item['tax_rate'] ?? null))) ?>"><span class="input-unit">%</span></div>
                <input type="hidden" name="tax_enabled" value="0">
                <label class="check"><input type="checkbox" name="tax_enabled" value="1"<?= old('tax_enabled', $item['tax_enabled'] ?? 0) ? ' checked' : '' ?>> <?= e(t('fields.tax_enabled')) ?></label>
                <span class="hint"><?= e(t('products.tax_hint')) ?></span>
                <?php if (field_error('tax_rate')): ?><span class="error"><?= e(field_error('tax_rate')) ?></span><?php endif; ?>
            </div>
            <?= $view->partial('partials/field', ['name' => 'alert_threshold', 'labelKey' => 'fields.alert_threshold', 'type' => 'text', 'value' => old('alert_threshold', $num($item['alert_threshold'] ?? 0, 3)),
                'attrs' => ['inputmode' => 'decimal'], 'hint' => t('products.threshold_hint')]) ?>
        </div>
    </fieldset>

    <?php if ($id === null && $warehouseOptions !== []): ?>
    <fieldset class="form-section">
        <legend><i data-lucide="warehouse"></i><?= e(t('products.section_initial')) ?></legend>
        <p class="hint"><?= e(t('products.initial_hint')) ?></p>
        <div class="form-grid">
            <?= $view->partial('partials/field', ['name' => 'initial_quantity', 'labelKey' => 'fields.initial_quantity', 'type' => 'text', 'value' => old('initial_quantity'), 'attrs' => ['inputmode' => 'decimal']]) ?>
            <?= $view->partial('partials/field', ['name' => 'initial_warehouse_id', 'labelKey' => 'fields.initial_warehouse_id', 'type' => 'select', 'options' => $warehouseOptions, 'value' => old('initial_warehouse_id', array_key_first($warehouseOptions))]) ?>
        </div>
    </fieldset>
    <?php endif; ?>

    <fieldset class="form-section">
        <legend><i data-lucide="notebook-pen"></i><?= e(t('fields.notes')) ?></legend>
        <div class="form-grid">
            <?= $f('notes', 'textarea', ['class' => 'span-2', 'attrs' => ['maxlength' => 500, 'rows' => 2]]) ?>
            <div class="field">
                <input type="hidden" name="is_active" value="0">
                <label class="check"><input type="checkbox" name="is_active" value="1"<?= $active ? ' checked' : '' ?>> <?= e(t('fields.is_active')) ?></label>
                <span class="hint"><?= e(t('products.active_hint')) ?></span>
            </div>
        </div>
    </fieldset>

    <div class="form-actions">
        <a class="btn" href="<?= e(url($id ? "/products/$id" : '/products')) ?>"><?= e(t('common.cancel')) ?></a>
        <button type="submit" class="btn btn--primary"><i data-lucide="save"></i><?= e(t('common.save')) ?></button>
    </div>
</form>
