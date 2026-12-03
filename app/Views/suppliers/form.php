<?php
/** @var array $item  @var int|null $id */
$f = static fn (string $name, string $type = 'text', array $extra = []) => $view->partial('partials/field', $extra + [
    'name' => $name, 'labelKey' => 'fields.' . $name, 'type' => $type, 'value' => old($name, $item[$name] ?? null),
]);
$active = (bool) old('is_active', $item['is_active'] ?? true);
?>
<div class="page-header">
    <h1><?= e($title) ?></h1>
    <?php if ($id !== null): ?>
        <div class="page-header__actions">
            <a class="btn" href="<?= e(url('/movements', ['supplier_id' => $id])) ?>"><i data-lucide="arrow-down-to-line"></i><?= e(t('suppliers.entries')) ?></a>
        </div>
    <?php endif; ?>
</div>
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
