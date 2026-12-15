<?php
/** @var array $item  @var int|null $id  @var float|null $due dette (valeur reçue non payée), null sans amounts.view  @var bool $canPurchases */
$f = static fn (string $name, string $type = 'text', array $extra = []) => $view->partial('partials/field', $extra + [
    'name' => $name, 'labelKey' => 'fields.' . $name, 'type' => $type, 'value' => old($name, $item[$name] ?? null),
]);
$active = (bool) old('is_active', $item['is_active'] ?? true);
?>
<div class="page-header">
    <h1><?= e($title) ?></h1>
    <?php if ($id !== null): ?>
        <div class="page-header__actions">
            <?php if ($canPurchases ?? false): ?><a class="btn" href="<?= e(url('/purchases', ['supplier_id' => $id])) ?>"><i data-lucide="clipboard-list"></i><?= e(t('nav.purchases')) ?></a><?php endif; ?>
            <a class="btn" href="<?= e(url('/movements', ['supplier_id' => $id])) ?>"><i data-lucide="arrow-down-to-line"></i><?= e(t('suppliers.entries')) ?></a>
        </div>
    <?php endif; ?>
</div>
<?php if (($due ?? 0) > 0): ?>
    <div class="note"><i data-lucide="wallet"></i><?= e(t('suppliers.due', ['amount' => format_money($due)])) ?>
        <?php if ($canPurchases ?? false): ?> <a href="<?= e(url('/purchases', ['supplier_id' => $id, 'due' => 'yes'])) ?>"><?= e(t('suppliers.due_link')) ?></a><?php endif; ?></div>
<?php endif; ?>
<form method="post" action="<?= e(url($id ? "/suppliers/$id" : '/suppliers')) ?>" class="card form" autocomplete="off">
    <?= csrf_field() ?>
    <div class="form-grid">
        <?= $f('name', 'text', ['required' => true, 'attrs' => ['maxlength' => 120, 'autofocus' => 'autofocus']]) ?>
        <?= $f('contact', 'text', ['attrs' => ['maxlength' => 120]]) ?>
        <?= $f('phone', 'text', ['attrs' => ['maxlength' => 30, 'inputmode' => 'tel']]) ?>
        <?= $f('email', 'email', ['attrs' => ['maxlength' => 190]]) ?>
        <?= $f('address', 'text', ['class' => 'span-2', 'attrs' => ['maxlength' => 255]]) ?>
        <?= $f('notes', 'textarea', ['class' => 'span-2', 'attrs' => ['maxlength' => 500, 'rows' => 2]]) ?>
        <div class="field">
            <input type="hidden" name="is_active" value="0">
            <label class="check"><input type="checkbox" name="is_active" value="1"<?= $active ? ' checked' : '' ?>> <?= e(t('fields.is_active')) ?></label>
        </div>
    </div>
    <div class="form-actions">
        <a class="btn" href="<?= e(url('/suppliers')) ?>"><?= e(t('common.cancel')) ?></a>
        <button type="submit" class="btn btn--primary"><i data-lucide="save"></i><?= e(t('common.save')) ?></button>
    </div>
</form>
