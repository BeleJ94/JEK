<?php
/**
 * Fiche utilisateur (création / modification) en quatre étapes : identité, connexion, rôle, périmètre (sites, puis dépôts
 * pour un Magasinier ou caisses pour les autres).
 * Le récapitulatif à droite suit la saisie (js/user-form.js). Le rôle se choisit dans une liste, avec ce qu'il
 * permet à côté ; pour la Direction et l'Audit, le périmètre est sans effet (ils voient tout) et se replie.
 * On ne change ni son propre rôle ni son propre état : les champs sont figés et renvoyés tels quels.
 *
 * @var array $item  @var int|null $id  @var \App\Domain\Role[] $roles  @var int $minPassword  @var list<array> $sites
 * @var list<array> $accounts comptes de trésorerie  @var list<array> $warehouses
 */
$view->share('pageScripts', ['js/user-form.js']);
$f = static fn (string $name, string $type = 'text', array $extra = []) => $view->partial('partials/field', $extra + [
    'name' => $name, 'labelKey' => 'fields.' . $name, 'type' => $type, 'value' => old($name, $item[$name] ?? null),
]);
$active = (bool) old('is_active', $item['is_active'] ?? true);
$chosenRole = (string) old('role', $item['role'] ?? '');
$chosenSites = array_map('intval', (array) old('sites', $item['sites'] ?? []));
$bySite = static function (array $rows): array {
    $out = [];
    foreach ($rows as $row) {
        $out[(int) $row['site_id']][] = $row;
    }

    return $out;
};
// Le Magasinier a des dépôts, jamais de caisse ; c'est l'inverse pour les autres rôles.
$scopeLists = [
    'warehouses' => ['label' => t('users.warehouses'), 'hint' => t('users.warehouses_hint'), 'all' => t('users.all_warehouses_button'), 'bySite' => $bySite($warehouses),
        'chosen' => array_map('intval', (array) old('warehouses', $item['warehouses'] ?? [])), 'shown' => $chosenRole === 'clerk'],
    'accounts' => ['label' => t('users.accounts'), 'hint' => t('users.accounts_hint'), 'all' => t('users.all_accounts_button'), 'bySite' => $bySite($accounts),
        'chosen' => array_map('intval', (array) old('accounts', $item['accounts'] ?? [])), 'shown' => !in_array($chosenRole, ['', 'clerk'], true)],
];
// Listes du périmètre : les éléments actifs d'abord.
$activeFirst = static function (array $rows): array {
    usort($rows, static fn (array $a, array $b): int => (int) $b['is_active'] <=> (int) $a['is_active']);

    return $rows;
};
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
      data-t-all-sites="<?= e(t('users.summary_all_sites')) ?>" data-t-all-accounts="<?= e(t('users.summary_all_accounts')) ?>" data-t-choose-accounts="<?= e(t('users.choose_accounts')) ?>" data-t-all-warehouses="<?= e(t('users.summary_all_warehouses')) ?>"
      data-t-pick-sites="<?= e(t('users.all_sites_button')) ?>" data-t-pick-accounts="<?= e(t('users.all_accounts_button')) ?>" data-t-pick-warehouses="<?= e(t('users.all_warehouses_button')) ?>"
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
            <div class="uf-rolepick">
                <select id="f-role" name="role" class="input" required aria-label="<?= e(t('fields.role')) ?>" aria-describedby="uf-role-hint"<?= $self ? ' disabled' : '' ?> data-uf-role>
                    <?php if ($chosenRole === ''): ?><option value="" selected disabled><?= e(t('users.pick_role')) ?></option><?php endif; ?>
                    <?php foreach ($roles as $role): $v = $role->value; ?>
                        <?php /* Rôles qu'on n'attribue plus : proposés seulement à qui les a déjà. */ if (in_array($v, ['manager', 'viewer'], true) && ($id === null || $v !== ($item['role'] ?? null))) { continue; } ?>
                        <option value="<?= e($v) ?>"<?= $chosenRole === $v ? ' selected' : '' ?> data-hint="<?= e($roleHints[$v] ?? '') ?>" data-global="<?= in_array($v, ['admin', 'audit'], true) ? '1' : '0' ?>"><?= e($roleLabels[$v] ?? $v) ?></option>
                    <?php endforeach; ?>
                </select>
                <span class="muted small" id="uf-role-hint" data-uf-role-hint><?= e($roleHints[$chosenRole] ?? '') ?></span>
            </div>
            <?php if ($self): ?><input type="hidden" name="role" value="<?= e($chosenRole) ?>"><p class="hint uf-self"><i data-lucide="info"></i><?= e(t('users.self_role')) ?></p><?php endif; ?>
            <?= $err('role') ?>
        </section>

        <?php if ($sites !== []): ?>
        <section class="card uf-step" data-uf-scope>
            <header class="uf-step__head"><span class="uf-step__n">4</span><div><h2><?= e(t('users.step_scope')) ?></h2><p><?= e(t('users.step_scope_hint')) ?></p></div></header>
            <div class="uf-global" data-uf-global hidden><i data-lucide="globe"></i><span><?= e(t('users.scope_global')) ?></span></div>
            <?php /* Listes déroulantes à cases. Rien de coché = tous : la première ligne le dit et le rétablit. */ ?>
            <div class="uf-picks" data-uf-scope-body>
                <div class="field">
                    <span class="uf-pick__label" id="uf-sites-label"><?= e(t('users.sites')) ?></span>
                    <details class="uf-pick" data-uf-pick="sites">
                        <summary class="input" aria-labelledby="uf-sites-label uf-sites-value"><span id="uf-sites-value" data-uf-pick-label><?= e(t('users.all_sites_button')) ?></span><i data-lucide="chevron-down"></i></summary>
                        <div class="uf-pick__menu" role="group" aria-labelledby="uf-sites-label">
                            <label class="uf-pick__all"><input type="checkbox" data-uf-all="sites[]"<?= $chosenSites === [] ? ' checked' : '' ?>><?= e(t('users.all_sites_button')) ?></label>
                            <?php foreach ($activeFirst($sites) as $s): ?>
                                <label<?= (int) $s['is_active'] === 1 ? '' : ' class="is-inactive"' ?>><input type="checkbox" name="sites[]" value="<?= e($s['id']) ?>" data-name="<?= e($s['name']) ?>"<?= in_array((int) $s['id'], $chosenSites, true) ? ' checked' : '' ?>><?= e($s['name']) ?><?php if ((int) $s['is_active'] !== 1): ?><small><?= e(t('user_state.inactive')) ?></small><?php endif; ?></label>
                            <?php endforeach; ?>
                        </div>
                    </details>
                    <?= $err('sites') ?>
                </div>
                <?php foreach ($scopeLists as $key => $l): if ($l['bySite'] === [] && $key !== 'accounts') { continue; } ?>
                <div class="field" data-uf-for="<?= e($key) ?>"<?= $l['shown'] ? '' : ' hidden' ?>>
                    <span class="uf-pick__label" id="uf-<?= e($key) ?>-label" title="<?= e($l['hint']) ?>"><?= e($l['label']) ?> <i data-lucide="info"></i></span>
                    <details class="uf-pick" data-uf-pick="<?= e($key) ?>">
                        <summary class="input" aria-labelledby="uf-<?= e($key) ?>-label uf-<?= e($key) ?>-value"><span id="uf-<?= e($key) ?>-value" data-uf-pick-label><?= e($l['all']) ?></span><i data-lucide="chevron-down"></i></summary>
                        <div class="uf-pick__menu" role="group" aria-labelledby="uf-<?= e($key) ?>-label">
                            <label class="uf-pick__all"><input type="checkbox" data-uf-all="<?= e($key) ?>[]"<?= $l['chosen'] === [] ? ' checked' : '' ?>><?= e($l['all']) ?></label>
                            <?php foreach ($activeFirst($sites) as $s): if (!isset($l['bySite'][(int) $s['id']])) { continue; } ?>
                                <div class="uf-pick__group" data-site="<?= e($s['id']) ?>">
                                    <span class="uf-pick__site"><?= e($s['name']) ?></span>
                                    <?php foreach ($activeFirst($l['bySite'][(int) $s['id']]) as $a): ?>
                                        <label<?= (int) $a['is_active'] === 1 ? '' : ' class="is-inactive"' ?>><input type="checkbox" name="<?= e($key) ?>[]" value="<?= e($a['id']) ?>" data-name="<?= e($a['name']) ?>"<?= in_array((int) $a['id'], $l['chosen'], true) ? ' checked' : '' ?>><?= e($a['name']) ?><?php if ((int) $a['is_active'] !== 1): ?><small><?= e(t('user_state.inactive')) ?></small><?php endif; ?></label>
                                    <?php endforeach; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </details>
                    <?= $err($key) ?>
                </div>
                <?php endforeach; ?>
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
                <?php foreach ($scopeLists as $key => $l): ?><dt data-uf-for="<?= e($key) ?>"<?= $l['shown'] ? '' : ' hidden' ?>><?= e($l['label']) ?></dt><dd data-uf-for="<?= e($key) ?>" data-uf-out="<?= e($key) ?>"<?= $l['shown'] ? '' : ' hidden' ?>>—</dd><?php endforeach; ?>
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
