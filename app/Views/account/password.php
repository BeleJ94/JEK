<?php
/**
 * Mon mot de passe : mot de passe actuel, nouveau, confirmation.
 * @var array<string, string|list<string>> $errors
 */
$err = static fn (string $f): string => isset($errors[$f]) ? '<span class="error">' . e(implode(' ', (array) $errors[$f])) . '</span>' : '';
$min = \App\Services\UserService::MIN_PASSWORD;
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="key-round"></i></span>
        <div><h1><?= e($title) ?></h1><div class="page-title__meta"><span><?= e(t('password.intro')) ?></span></div></div>
    </div>
</div>

<form method="post" action="<?= e(url('/account/password')) ?>" class="card pw-card" data-no-confirm>
    <?= csrf_field() ?>
    <div class="field">
        <label for="pw-current"><?= e(t('password.current')) ?></label>
        <input id="pw-current" class="input" type="password" name="current_password" autocomplete="current-password" required autofocus>
        <?= $err('current_password') ?>
    </div>
    <div class="field">
        <label for="pw-new"><?= e(t('password.new')) ?></label>
        <input id="pw-new" class="input" type="password" name="password" autocomplete="new-password" minlength="<?= $min ?>" maxlength="200" required>
        <small class="muted"><?= e(t('password.rule', ['n' => (string) $min])) ?></small>
        <?= $err('password') ?>
    </div>
    <div class="field">
        <label for="pw-confirm"><?= e(t('password.confirm')) ?></label>
        <input id="pw-confirm" class="input" type="password" name="password_confirmation" autocomplete="new-password" required>
        <?= $err('password_confirmation') ?>
    </div>
    <label class="pw-show"><input type="checkbox" data-show-passwords> <?= e(t('password.show')) ?></label>
    <div class="pw-actions"><button type="submit" class="btn btn--primary"><i data-lucide="check"></i><?= e(t('password.save')) ?></button></div>
</form>
