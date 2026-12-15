<?php
/**
 * Fiche utilisateur (création / modification) en quatre étapes : identité, connexion, rôle, périmètre (sites et caisses).
 * Le récapitulatif à droite suit la saisie (js/user-form.js). Le rôle se choisit sur des cartes qui disent ce qu'il
 * permet ; pour la Direction et l'Audit, le périmètre est sans effet (ils voient tout) et se replie.
 * On ne change ni son propre rôle ni son propre état : les champs sont figés et renvoyés tels quels.
 *
 * @var array $item  @var int|null $id  @var \App\Domain\Role[] $roles  @var int $minPassword  @var list<array> $sites
 * @var list<array> $accounts comptes de trésorerie
 */
$view->share('pageScripts', ['js/user-form.js']);
$f = static fn (string $name, string $type = 'text', array $extra = []) => $view->partial('partials/field', $extra + [
    'name' => $name, 'labelKey' => 'fields.' . $name, 'type' => $type, 'value' => old($name, $item[$name] ?? null),
]);
$active = (bool) old('is_active', $item['is_active'] ?? true);
$chosenRole = (string) old('role', $item['role'] ?? 'viewer');
$chosenSites = array_map('intval', (array) old('sites', $item['sites'] ?? []));
$chosenAccounts = array_map('intval', (array) old('accounts', $item['accounts'] ?? []));
$accountsBySite = [];
foreach ($accounts as $a) {
    $accountsBySite[(int) $a['site_id']]['name'] = $a['site_name'];
    $accountsBySite[(int) $a['site_id']]['list'][] = $a;
}
$roleIcons = ['admin' => 'crown', 'manager' => 'boxes', 'clerk' => 'package', 'viewer' => 'eye', 'finance' => 'wallet', 'audit' => 'shield-check'];
$roleHints = [
    'admin' => t('login_role_hint.admin'), 'manager' => t('login_role_hint.manager'), 'clerk' => t('login_role_hint.clerk'),
    'viewer' => t('login_role_hint.viewer'), 'finance' => t('login_role_hint.finance'), 'audit' => t('login_role_hint.audit'),
];
$roleLabels = [
    'admin' => t('role.admin'), 'manager' => t('role.manager'), 'clerk' => t('role.clerk'),
    'viewer' => t('role.viewer'), 'finance' => t('role.finance'), 'audit' => t('role.audit'),
];
$name = trim(($item['first_name'] ?? '') . ' ' . ($item['last_name'] ?? ''));
$initials = mb_strtoupper(mb_substr((string) ($item['first_name'] ?? ''), 0, 1) . mb_substr((string) ($item['last_name'] ?? ''), 0, 1));
$locked = !empty($item['locked_until']) && strtotime((string) $item['locked_until']) > time();
$self = $id !== null && $id === $currentUser->id;
$err = static fn (string $field): string => ($m = field_error($field)) ? '<span class="error">' . e($m) . '</span>' : '';
$firstAttrs = ['maxlength' => 80, 'data-uf' => 'first'] + ($id === null ? ['autofocus' => 'autofocus'] : []);
$userAttrs = ['maxlength' => 60, 'autocapitalize' => 'none', 'spellcheck' => 'false', 'pattern' => '[A-Za-z0-9][A-Za-z0-9._\-]{2,59}', 'data-uf' => 'username']
    + ($id === null && empty($item['username']) ? ['data-auto' => '1'] : []);
$login = (string) (($item['username'] ?? '') ?: ($item['email'] ?? ''));
?>
<div class="page-header uf-head">
    <div class="page-title">
        <span class="uf-avatar" data-uf-avatar aria-hidden="true"><?= $initials !== '' ? e($initials) : '<i data-lucide="user-plus"></i>' ?></span>
        <div>
            <h1 data-uf-out="title" data-empty="<?= e(t('users.new')) ?>"><?= e($name !== '' ? $name : $title) ?></h1>
            <div class="page-title__meta uf-head__meta">
                <?php if ($id === null): ?>
                    <span><?= e(t('users.new_intro')) ?></span>
                <?php else: ?>
                    <span class="badge badge--info" data-uf-out="role"><?= e($roleLabels[$chosenRole] ?? $chosenRole) ?></span>
                    <?php if ($locked): ?>
                        <span class="badge badge--danger"><?= e(t('users.locked_until', ['date' => format_date($item['locked_until'], true)])) ?></span>
                    <?php else: ?>
                        <span class="badge badge--<?= $active ? 'success' : 'muted' ?>"><?= e($active ? t('user_state.active') : t('user_state.inactive')) ?></span>
                    <?php endif; ?>
                    <span><i data-lucide="log-in"></i><?= e(!empty($item['last_login_at']) ? t('users.last_login', ['date' => format_date($item['last_login_at'], true)]) : t('users.never_logged')) ?></span>
                    <?php if (!empty($item['created_at'])): ?><span><i data-lucide="calendar"></i><?= e(t('users.created_on', ['date' => format_date($item['created_at'])])) ?></span><?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <div class="page-header__actions">
        <a class="btn" href="<?= e(url('/users')) ?>"><i data-lucide="arrow-left"></i><?= e(t('nav.users')) ?></a>
        <?php if ($id !== null && $currentUser->can('activity.view')): ?>
            <a class="btn" href="<?= e(url('/activity', ['user_id' => $id])) ?>"><i data-lucide="history"></i><?= e(t('activity.user_activity')) ?></a>
        <?php endif; ?>
    </div>
</div>

<form method="post" action="<?= e(url($id ? "/users/$id" : '/users')) ?>" class="uf" autocomplete="off" data-user-form
      data-t-all-sites="<?= e(t('users.summary_all_sites')) ?>" data-t-all-accounts="<?= e(t('users.summary_all_accounts')) ?>"
      data-t-everything="<?= e(t('users.summary_everything')) ?>" data-t-weak="<?= e(t('users.strength_weak')) ?>"
      data-t-fair="<?= e(t('users.strength_fair')) ?>" data-t-strong="<?= e(t('users.strength_strong')) ?>"
      data-t-show="<?= e(t('users.show_password')) ?>" data-t-hide="<?= e(t('users.hide_password')) ?>" data-min="<?= e($minPassword) ?>">
    <?= csrf_field() ?>
    <div class="uf-main">
        <section class="card uf-step">
            <header class="uf-step__head"><span class="uf-step__n">1</span><div><h2><?= e(t('users.step_identity')) ?></h2><p><?= e(t('users.step_identity_hint')) ?></p></div></header>
            <div class="form-grid">
                <?= $f('first_name', 'text', ['required' => true, 'attrs' => $firstAttrs]) ?>
                <?= $f('last_name', 'text', ['required' => true, 'attrs' => ['maxlength' => 80, 'data-uf' => 'last']]) ?>
                <?= $f('locale', 'select', ['required' => true, 'options' => ['fr' => 'Français', 'en' => 'English'], 'attrs' => ['data-uf' => 'locale']]) ?>
            </div>
        </section>

        <section class="card uf-step">
            <header class="uf-step__head"><span class="uf-step__n">2</span><div><h2><?= e(t('users.step_login')) ?></h2><p><?= e(t('users.step_login_hint')) ?></p></div></header>
            <div class="form-grid">
                <?= $f('username', 'text', ['attrs' => $userAttrs, 'hint' => t('users.username_hint')]) ?>
                <?= $f('email', 'email', ['attrs' => ['maxlength' => 190, 'data-uf' => 'email'], 'hint' => t('users.email_hint')]) ?>
                <div class="field span-2">
                    <label for="f-password" class="<?= $id === null ? 'required' : '' ?>"><?= e(t('fields.password')) ?></label>
                    <div class="uf-password">
                        <input id="f-password" type="password" name="password" class="input" value="" minlength="<?= e($minPassword) ?>" autocomplete="new-password" data-uf="password"<?= $id === null ? ' required' : '' ?><?= field_error('password') ? ' aria-invalid="true"' : '' ?>>
                        <button type="button" class="btn uf-icon-btn" data-uf-reveal title="<?= e(t('users.show_password')) ?>" aria-label="<?= e(t('users.show_password')) ?>"><i data-lucide="eye"></i></button>
                        <button type="button" class="btn" data-uf-generate><i data-lucide="wand-sparkles"></i><?= e(t('users.generate_password')) ?></button>
                    </div>
                    <div class="uf-meter" data-uf-meter hidden><span class="uf-meter__bar"><span></span></span><small></small></div>
                    <span class="hint"><?= e($id === null ? t('users.password_hint', ['min' => $minPassword]) : t('users.password_keep')) ?></span>
                    <?= $err('password') ?>
                </div>
            </div>
        </section>

        <section class="card uf-step">
            <header class="uf-step__head"><span class="uf-step__n">3</span><div><h2><?= e(t('users.step_role')) ?></h2><p><?= e(t('users.step_role_hint')) ?></p></div></header>
            <div class="uf-roles" role="radiogroup" aria-label="<?= e(t('fields.role')) ?>">
                <?php foreach ($roles as $role): $v = $role->value; ?>
                    <label class="uf-role">
                        <input type="radio" name="role" value="<?= e($v) ?>"<?= $chosenRole === $v ? ' checked' : '' ?><?= $self ? ' disabled' : '' ?> data-label="<?= e($roleLabels[$v] ?? $v) ?>" data-global="<?= in_array($v, ['admin', 'audit'], true) ? '1' : '0' ?>">
                        <span class="uf-role__icon"><i data-lucide="<?= e($roleIcons[$v] ?? 'user') ?>"></i></span>
                        <span class="uf-role__text"><strong><?= e($roleLabels[$v] ?? $v) ?></strong><small><?= e($roleHints[$v] ?? '') ?></small></span>
                    </label>
                <?php endforeach; ?>
            </div>
            <?php if ($self): ?><input type="hidden" name="role" value="<?= e($chosenRole) ?>"><p class="hint uf-self"><i data-lucide="info"></i><?= e(t('users.self_role')) ?></p><?php endif; ?>
            <?= $err('role') ?>
        </section>

        <?php if ($sites !== [] || $accounts !== []): ?>
        <section class="card uf-step" data-uf-scope>
            <header class="uf-step__head"><span class="uf-step__n">4</span><div><h2><?= e(t('users.step_scope')) ?></h2><p><?= e(t('users.step_scope_hint')) ?></p></div></header>
            <div class="uf-global" data-uf-global hidden><i data-lucide="globe"></i><span><?= e(t('users.scope_global')) ?></span></div>
            <div data-uf-scope-body>
                <?php if ($sites !== []): ?>
                <fieldset class="uf-group">
                    <legend class="uf-group__head"><span><?= e(t('users.sites')) ?></span><button type="button" class="link-btn" data-uf-clear="sites[]"><?= e(t('users.all_sites_button')) ?></button></legend>
                    <div class="uf-chips">
                        <?php foreach ($sites as $s): ?>
                            <label class="uf-chip<?= (int) $s['is_active'] === 1 ? '' : ' is-off' ?>"><input type="checkbox" name="sites[]" value="<?= e($s['id']) ?>" data-name="<?= e($s['name']) ?>"<?= in_array((int) $s['id'], $chosenSites, true) ? ' checked' : '' ?>><i data-lucide="map-pin"></i><?= e($s['name']) ?><?= (int) $s['is_active'] === 1 ? '' : ' <small>(' . e(t('user_state.inactive')) . ')</small>' ?></label>
                        <?php endforeach; ?>
                    </div>
                    <span class="hint"><?= e(t('users.sites_hint')) ?></span>
                    <?= $err('sites') ?>
                </fieldset>
                <?php endif; ?>
                <?php if ($accounts !== []): ?>
                <fieldset class="uf-group">
                    <legend class="uf-group__head"><span><?= e(t('users.accounts')) ?></span><button type="button" class="link-btn" data-uf-clear="accounts[]"><?= e(t('users.all_accounts_button')) ?></button></legend>
                    <?php foreach ($accountsBySite as $siteId => $group): ?>
                        <div class="uf-acc-site" data-site="<?= e($siteId) ?>">
                            <span class="uf-acc-site__name"><i data-lucide="map-pin"></i><?= e($group['name']) ?></span>
                            <div class="uf-chips">
                                <?php foreach ($group['list'] as $a): ?>
                                    <label class="uf-chip<?= (int) $a['is_active'] === 1 ? '' : ' is-off' ?>"><input type="checkbox" name="accounts[]" value="<?= e($a['id']) ?>" data-site="<?= e($a['site_id']) ?>" data-name="<?= e($a['name']) ?>"<?= in_array((int) $a['id'], $chosenAccounts, true) ? ' checked' : '' ?>><i data-lucide="landmark"></i><?= e($a['name']) ?></label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                    <span class="hint"><?= e(t('users.accounts_hint')) ?></span>
                    <?= $err('accounts') ?>
                </fieldset>
                <?php endif; ?>
            </div>
        </section>
        <?php endif; ?>
    </div>

    <aside class="uf-side">
        <section class="card uf-summary">
            <h2 class="pf-cap"><?= e(t('users.summary')) ?></h2>
            <div class="uf-summary__who">
                <span class="uf-avatar uf-avatar--lg" data-uf-avatar><?= $initials !== '' ? e($initials) : '<i data-lucide="user"></i>' ?></span>
                <div><strong data-uf-out="name"><?= e($name !== '' ? $name : '—') ?></strong><small data-uf-out="login"><?= e($login !== '' ? $login : '—') ?></small></div>
            </div>
            <dl class="uf-summary__list">
                <dt><?= e(t('fields.role')) ?></dt><dd data-uf-out="role"><?= e($roleLabels[$chosenRole] ?? '—') ?></dd>
                <dt><?= e(t('users.sites')) ?></dt><dd data-uf-out="sites">—</dd>
                <dt><?= e(t('users.accounts')) ?></dt><dd data-uf-out="accounts">—</dd>
                <dt><?= e(t('fields.locale')) ?></dt><dd data-uf-out="locale"><?= e(($item['locale'] ?? 'fr') === 'en' ? 'English' : 'Français') ?></dd>
            </dl>
            <div class="uf-status">
                <input type="hidden" name="is_active" value="0">
                <label class="uf-status__toggle">
                    <span><strong><?= e(t('fields.is_active')) ?></strong><small><?= e(t('users.active_hint')) ?></small></span>
                    <input type="checkbox" class="st-switch" name="is_active" value="1"<?= $active ? ' checked' : '' ?><?= $self ? ' disabled' : '' ?>>
                </label>
                <?php if ($self): ?><input type="hidden" name="is_active" value="1"><?php endif; ?>
            </div>
            <div class="uf-actions">
                <button type="submit" class="btn btn--primary btn--block"><i data-lucide="save"></i><?= e($id === null ? t('users.create_go') : t('common.save')) ?></button>
                <a class="btn btn--block" href="<?= e(url('/users')) ?>"><?= e(t('common.cancel')) ?></a>
            </div>
        </section>
    </aside>
</form>
