<?php
/** @var array $item  @var int|null $id  @var \App\Domain\Role[] $roles  @var int $minPassword */
$roleOptions = [];
foreach ($roles as $role) { $roleOptions[$role->value] = t($role->labelKey()); }
$f = static fn (string $name, string $type = 'text', array $extra = []) => $view->partial('partials/field', $extra + [
    'name' => $name, 'labelKey' => 'fields.' . $name, 'type' => $type, 'value' => old($name, $item[$name] ?? null),
]);
$active = (bool) old('is_active', $item['is_active'] ?? true);
?>
<div class="page-header">
    <h1><?= e($title) ?></h1>
    <?php if ($id !== null && $currentUser->can('activity.view')): ?>
        <div class="page-header__actions">
            <a class="btn" href="<?= e(url('/activity', ['user_id' => $id])) ?>"><i data-lucide="history"></i><?= e(t('activity.user_activity')) ?></a>
        </div>
    <?php endif; ?>
</div>
<form method="post" action="<?= e(url($id ? "/users/$id" : '/users')) ?>" class="card form" autocomplete="off">
    <?= csrf_field() ?>
    <div class="form-grid">
        <?= $f('first_name', 'text', ['required' => true, 'attrs' => ['maxlength' => 80]]) ?>
        <?= $f('last_name', 'text', ['required' => true, 'attrs' => ['maxlength' => 80]]) ?>
        <?= $f('username', 'text', ['attrs' => ['maxlength' => 60, 'autocapitalize' => 'none', 'spellcheck' => 'false', 'pattern' => '[A-Za-z0-9][A-Za-z0-9._\-]{2,59}'], 'hint' => t('users.username_hint')]) ?>
        <?= $f('email', 'email', ['attrs' => ['maxlength' => 190], 'hint' => t('users.email_hint')]) ?>
        <?= $view->partial('partials/field', ['name' => 'password', 'labelKey' => 'fields.password', 'type' => 'password', 'value' => '', 'required' => $id === null,
            'attrs' => ['minlength' => $minPassword, 'autocomplete' => 'new-password'],
            'hint' => $id === null ? t('users.password_hint', ['min' => $minPassword]) : t('users.password_keep')]) ?>
        <?= $f('role', 'select', ['required' => true, 'options' => $roleOptions]) ?>
        <?= $f('locale', 'select', ['required' => true, 'options' => ['fr' => 'Français', 'en' => 'English']]) ?>
        <div class="field">
            <input type="hidden" name="is_active" value="0">
            <label class="check"><input type="checkbox" name="is_active" value="1"<?= $active ? ' checked' : '' ?>> <?= e(t('fields.is_active')) ?></label>
        </div>
    </div>
    <div class="form-actions">
        <a class="btn" href="<?= e(url('/users')) ?>"><?= e(t('common.cancel')) ?></a>
        <button type="submit" class="btn btn--primary"><i data-lucide="save"></i><?= e(t('common.save')) ?></button>
    </div>
</form>
