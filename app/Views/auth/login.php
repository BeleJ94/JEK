<?php
/**
 * Connexion en deux étapes : 1) choix du type de compte (cartes illustrées), 2) identifiant et mot de passe.
 * @var \App\Domain\Role|null $type  @var \App\Domain\Role[] $roles  @var string $login  @var string|null $error
 * @var string $appName  @var string $company
 */
$roleIcons = ['admin' => 'crown', 'manager' => 'warehouse', 'clerk' => 'package-open', 'viewer' => 'eye', 'finance' => 'wallet', 'audit' => 'shield-check'];
$art = static fn (string $role): string => '<span class="role-art role-art--' . e($role) . '" aria-hidden="true"><span class="role-art__blob"></span><span class="role-art__ring"></span>'
    . '<span class="role-art__dot role-art__dot--a"></span><span class="role-art__dot role-art__dot--b"></span><i data-lucide="' . e($roleIcons[$role] ?? 'user') . '"></i></span>';
?>
<div class="login">
    <aside class="login__hero" aria-hidden="true">
        <div class="login__brand"><?= $view->partial('partials/logo', ['company' => $company, 'class' => 'brand-logo--plate']) ?></div>
        <div class="login__pitch">
            <h2><?= e(t('auth.hero_title')) ?></h2>
            <p><?= e(t('auth.hero_text', ['app' => $appName, 'company' => $company])) ?></p>
        </div>
        <div class="login__art"><?= $view->partial('partials/login_art') ?></div>
        <ul class="login__features">
            <?php foreach (['levels' => 'package-check', 'movements' => 'arrow-left-right', 'alerts' => 'bell-ring'] as $feature => $icon): ?>
                <li>
                    <span class="login__feature-icon"><i data-lucide="<?= e($icon) ?>"></i></span>
                    <div><strong><?= e(t('login_feature.' . $feature)) ?></strong><span><?= e(t('login_feature_text.' . $feature)) ?></span></div>
                </li>
            <?php endforeach; ?>
        </ul>
        <div class="login__footnote">© <?= date('Y') ?> <?= e($company) ?></div>
    </aside>

    <section class="login__panel">
        <div class="login__top">
            <div class="login__brand login__brand--compact"><?= $view->partial('partials/logo', ['company' => $company, 'class' => 'brand-logo--plate']) ?></div>
            <?= $view->partial('partials/lang_switch', ['currentPath' => '/login']) ?>
        </div>

        <div class="login__form<?= $type === null ? ' login__form--wide' : '' ?>">
            <ol class="login__steps" aria-label="<?= e(t('auth.steps')) ?>">
                <li class="<?= $type === null ? 'is-current' : 'is-done' ?>"><span>1</span><?= e(t('auth.step_type')) ?></li>
                <li class="<?= $type !== null ? 'is-current' : '' ?>"><span>2</span><?= e(t('auth.step_credentials')) ?></li>
            </ol>
            <?php if ($type === null): ?>
                <h1><?= e(t('auth.type_title')) ?></h1>
                <p class="muted"><?= e(t('auth.type_subtitle', ['company' => $company])) ?></p>
                <?php if (!empty($error)): ?>
                    <div class="alert alert--error" role="alert"><i data-lucide="alert-triangle"></i><div><?= e($error) ?></div></div>
                <?php endif; ?>
                <ul class="role-pick">
                    <?php foreach ($roles as $role): ?>
                        <li><a class="role-card" href="<?= e(url('/login', ['type' => $role->value])) ?>">
                            <?= $art($role->value) ?>
                            <span class="role-card__text"><strong><?= e(t($role->labelKey())) ?></strong><small><?= e(t('login_role_hint.' . $role->value)) ?></small></span>
                            <i data-lucide="chevron-right" class="role-card__go"></i>
                        </a></li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <div class="role-chosen">
                    <?= $art($type->value) ?>
                    <div><small class="muted"><?= e(t('auth.account_type')) ?></small><strong><?= e(t($type->labelKey())) ?></strong></div>
                    <a class="btn btn--ghost btn--sm" href="<?= e(url('/login')) ?>"><i data-lucide="arrow-left"></i><?= e(t('auth.change_type')) ?></a>
                </div>
                <h1><?= e(t('auth.title')) ?></h1>
                <p class="muted"><?= e(t('auth.subtitle', ['company' => $company])) ?></p>
                <?php if (!empty($error)): ?>
                    <div class="alert alert--error" role="alert"><i data-lucide="alert-triangle"></i><div><?= e($error) ?></div></div>
                <?php endif; ?>
                <form method="post" action="<?= e(url('/login')) ?>" class="grid">
                    <?= csrf_field() ?>
                    <input type="hidden" name="type" value="<?= e($type->value) ?>">
                    <div class="field">
                        <label for="login"><?= e(t('auth.login_label')) ?></label>
                        <div class="input-icon">
                            <i data-lucide="user"></i>
                            <input id="login" name="login" type="text" class="input" autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus
                                   maxlength="190" placeholder="<?= e(t('auth.login_placeholder')) ?>" value="<?= e($login) ?>">
                        </div>
                    </div>
                    <div class="field">
                        <label for="password"><?= e(t('fields.password')) ?></label>
                        <div class="input-icon">
                            <i data-lucide="lock"></i>
                            <input id="password" name="password" type="password" class="input" autocomplete="current-password" required>
                            <button type="button" class="input-icon__toggle" data-toggle-password="password"
                                    aria-label="<?= e(t('auth.show_password')) ?>" aria-pressed="false"
                                    data-label-show="<?= e(t('auth.show_password')) ?>" data-label-hide="<?= e(t('auth.hide_password')) ?>">
                                <i data-lucide="eye"></i>
                            </button>
                        </div>
                    </div>
                    <button type="submit" class="btn btn--primary btn--block login__submit">
                        <?= e(t('auth.submit')) ?> <i data-lucide="arrow-right"></i>
                    </button>
                </form>
            <?php endif; ?>
            <p class="login__secure muted"><i data-lucide="shield-check"></i><?= e(t('auth.secure_note')) ?></p>
        </div>
    </section>
</div>
