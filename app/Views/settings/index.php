<?php
/**
 * Paramètres, un répertoire par page ($tab : sites | warehouses | categories), chacun ouvert par son entrée du menu Administration. Un site regroupe un ou plusieurs dépôts. Chaque ligne se modifie sur place ; l'enregistrement passe
 * par la fenêtre de confirmation, puis la page se met à jour sans rechargement (js/live-page.js).
 *
 * @var list<array> $accounts comptes de trésorerie (onglet accounts)
 * @var string $tab  @var list<array> $sites  @var list<array> $warehouses  @var list<array> $categories
 * @var bool $sitePrefix numéros préfixés par le code du site  @var array{0: string, 1: string} $numberExample sans / avec préfixe
 */
$view->share('pageScripts', ['js/live-page.js']);
$active = static fn (array $rows): int => count(array_filter($rows, static fn (array $r): bool => (int) $r['is_active'] === 1));
$value = array_sum(array_map(static fn (array $w): float => (float) $w['value'], $warehouses));
$classified = array_sum(array_map(static fn (array $c): int => (int) $c['products'], $categories));
$icon = ['sites' => 'map-pin', 'warehouses' => 'warehouse', 'categories' => 'tags', 'accounts' => 'landmark'][$tab];
$intro = ['sites' => 'settings.sites_hint', 'warehouses' => 'settings.warehouses_hint', 'categories' => 'settings.categories_hint', 'accounts' => 'settings.accounts_hint'][$tab];
$accounts ??= [];
$kinds = ['cash' => t('treasury_kind.cash'), 'mobile' => t('treasury_kind.mobile'), 'bank' => t('treasury_kind.bank')];
?>
<div data-live-page data-t-error="<?= e(t('js.error_generic')) ?>">
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="<?= e($icon) ?>"></i></span>
        <div><h1><?= e($title) ?></h1><div class="page-title__meta"><span><?= e(t($intro)) ?></span></div></div>
    </div>
    <?php if (in_array($tab, ['sites', 'warehouses'], true)): ?><div class="page-header__actions"><?= $view->partial('partials/currency_switch', ['currentUser' => $currentUser, 'currentPath' => $currentPath]) ?></div><?php endif; ?>
</div>

<section class="card pf-summary st-summary">
    <div class="pf-block">
        <div class="pf-figs">
            <?php if ($tab === 'accounts'): ?>
            <div class="pf-fig pf-fig--lead">
                <span class="pf-fig__label"><?= e(t('settings.kpi_accounts')) ?></span>
                <span class="pf-fig__value"><?= e($active($accounts)) ?> <small>/ <?= e(count($accounts)) ?></small></span>
            </div>
            <?php foreach ($kinds as $k => $label): ?>
            <div class="pf-fig">
                <span class="pf-fig__label"><?= e($label) ?></span>
                <span class="pf-fig__value"><?= e(format_money(array_sum(array_map(static fn (array $a): float => $a['kind'] === $k ? (float) $a['balance_usd'] : 0.0, $accounts)))) ?></span>
            </div>
            <?php endforeach; ?>
            <div class="pf-fig">
                <span class="pf-fig__label"><?= e(t('settings.kpi_balance')) ?></span>
                <span class="pf-fig__value"><?= e(format_money(array_sum(array_map(static fn (array $a): float => (float) $a['balance_usd'], $accounts)))) ?></span>
            </div>
            <?php else: ?>
            <?php if ($tab === 'sites'): ?>
            <div class="pf-fig pf-fig--lead">
                <span class="pf-fig__label"><?= e(t('settings.kpi_sites')) ?></span>
                <span class="pf-fig__value"><?= e($active($sites)) ?> <small>/ <?= e(count($sites)) ?></small></span>
            </div>
            <?php endif; ?>
            <?php if ($tab !== 'categories'): ?>
            <div class="pf-fig<?= $tab === 'warehouses' ? ' pf-fig--lead' : '' ?>">
                <span class="pf-fig__label"><?= e(t('settings.kpi_warehouses')) ?></span>
                <span class="pf-fig__value"><?= e($active($warehouses)) ?> <small>/ <?= e(count($warehouses)) ?></small></span>
            </div>
            <div class="pf-fig">
                <span class="pf-fig__label"><?= e(t('dashboard.stock_value')) ?></span>
                <span class="pf-fig__value"><?= e(format_stock_value($value)) ?></span>
            </div>
            <?php else: ?>
            <div class="pf-fig pf-fig--lead">
                <span class="pf-fig__label"><?= e(t('settings.kpi_categories')) ?></span>
                <span class="pf-fig__value"><?= e($active($categories)) ?> <small>/ <?= e(count($categories)) ?></small></span>
            </div>
            <div class="pf-fig">
                <span class="pf-fig__label"><?= e(t('settings.kpi_items')) ?></span>
                <span class="pf-fig__value"><?= e(format_number($classified)) ?></span>
            </div>
            <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</section>

<?php if ($tab === 'sites'): ?>
<section class="card pf-card st-sites">
    <div class="card__title"><h2><i data-lucide="map-pin"></i><?= e(t('settings.sites')) ?> <span class="badge badge--muted"><?= e(count($sites)) ?></span></h2></div>
    <div class="st-list st-list--site">
        <div class="st-row st-row--head">
            <span><?= e(t('fields.code')) ?></span><span><?= e(t('fields.name')) ?></span><span><?= e(t('fields.city')) ?></span><span><?= e(t('fields.address')) ?></span>
            <span class="num"><?= e(t('settings.site_warehouses')) ?></span><span class="num"><?= e(t('settings.site_users')) ?></span><span class="num"><?= e(t('dashboard.stock_value')) ?></span><span><?= e(t('fields.is_active')) ?></span><span></span>
        </div>
        <?php foreach ($sites as $s): ?>
            <form method="post" action="<?= e(url('/settings/sites/' . $s['id'])) ?>" class="st-row<?= (int) $s['is_active'] === 1 ? '' : ' is-off' ?>" data-live data-confirm-title="<?= e($s['name']) ?>">
                <?= csrf_field() ?>
                <input name="code" class="input st-code" value="<?= e($s['code']) ?>" maxlength="10" required aria-label="<?= e(t('fields.code')) ?>">
                <input name="name" class="input" value="<?= e($s['name']) ?>" maxlength="80" required aria-label="<?= e(t('fields.name')) ?>">
                <input name="city" class="input" value="<?= e($s['city']) ?>" maxlength="80" placeholder="—" aria-label="<?= e(t('fields.city')) ?>">
                <input name="address" class="input" value="<?= e($s['address']) ?>" maxlength="255" placeholder="—" aria-label="<?= e(t('fields.address')) ?>">
                <span class="num"><?= e(format_number($s['warehouses'])) ?></span>
                <span class="num"><?= e(format_number($s['users'])) ?></span>
                <span class="num nowrap"><strong><?= e(format_stock_value($s['value'])) ?></strong></span>
                <span><input type="hidden" name="is_active" value="0"><input type="checkbox" class="st-switch" name="is_active" value="1"<?= (int) $s['is_active'] === 1 ? ' checked' : '' ?> aria-label="<?= e(t('fields.is_active')) ?>"></span>
                <button type="submit" class="st-save" title="<?= e(t('common.save')) ?>" aria-label="<?= e(t('common.save') . ' · ' . $s['name']) ?>"><i data-lucide="check"></i></button>
            </form>
        <?php endforeach; ?>
        <form method="post" action="<?= e(url('/settings/sites')) ?>" class="st-row st-row--new" data-live data-confirm-kind="create" data-confirm-title="<?= e(t('settings.site_add')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="is_active" value="1">
            <input name="code" class="input st-code" maxlength="10" required placeholder="<?= e(t('settings.site_code_placeholder')) ?>" aria-label="<?= e(t('fields.code')) ?>">
            <input name="name" class="input" maxlength="80" required placeholder="<?= e(t('settings.new_site')) ?>" aria-label="<?= e(t('fields.name')) ?>">
            <input name="city" class="input" maxlength="80" placeholder="<?= e(t('fields.city')) ?>" aria-label="<?= e(t('fields.city')) ?>">
            <input name="address" class="input" maxlength="255" placeholder="<?= e(t('fields.address')) ?>" aria-label="<?= e(t('fields.address')) ?>">
            <button type="submit" class="btn btn--primary btn--sm st-add"><i data-lucide="plus"></i><?= e(t('settings.add')) ?></button>
        </form>
    </div>
    <form method="post" action="<?= e(url('/settings/numbering')) ?>" class="st-numbering" data-live data-confirm-title="<?= e(t('settings.site_prefix')) ?>" data-confirm="<?= e(t('settings.site_prefix_confirm')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="site_prefix" value="0">
        <label class="check"><input type="checkbox" name="site_prefix" value="1"<?= $sitePrefix ? ' checked' : '' ?>> <strong><?= e(t('settings.site_prefix')) ?></strong></label>
        <span class="muted small"><?= e(t('settings.site_prefix_hint', ['plain' => $numberExample[0], 'prefixed' => $numberExample[1]])) ?></span>
        <button type="submit" class="btn btn--sm"><i data-lucide="check"></i><?= e(t('common.save')) ?></button>
    </form>
</section>
<?php endif; ?>

<div>
    <?php if ($tab === 'warehouses'): ?>
    <section class="card pf-card">
        <div class="card__title"><h2><i data-lucide="warehouse"></i><?= e(t('settings.warehouses')) ?> <span class="badge badge--muted"><?= e(count($warehouses)) ?></span></h2></div>
        <div class="st-list st-list--wh">
            <div class="st-row st-row--head">
                <span><?= e(t('fields.code')) ?></span><span><?= e(t('fields.name')) ?></span><span><?= e(t('fields.site_id')) ?></span><span><?= e(t('fields.city')) ?></span>
                <span class="num"><?= e(t('settings.products')) ?></span><span class="num"><?= e(t('dashboard.stock_value')) ?></span><span><?= e(t('fields.is_active')) ?></span><span></span>
            </div>
            <?php foreach ($warehouses as $w): ?>
                <form method="post" action="<?= e(url('/settings/warehouses/' . $w['id'])) ?>" class="st-row<?= (int) $w['is_active'] === 1 ? '' : ' is-off' ?>" data-live data-confirm-title="<?= e($w['name']) ?>">
                    <?= csrf_field() ?>
                    <input name="code" class="input st-code" value="<?= e($w['code']) ?>" maxlength="10" required aria-label="<?= e(t('fields.code')) ?>">
                    <input name="name" class="input" value="<?= e($w['name']) ?>" maxlength="80" required aria-label="<?= e(t('fields.name')) ?>">
                    <select name="site_id" class="input" required aria-label="<?= e(t('fields.site_id')) ?>">
                        <?php foreach ($sites as $s): ?>
                            <?php if ((int) $s['is_active'] === 1 || (string) $s['id'] === (string) $w['site_id']): ?>
                                <option value="<?= e($s['id']) ?>"<?= (string) $s['id'] === (string) $w['site_id'] ? ' selected' : '' ?>><?= e($s['name']) ?></option>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </select>
                    <input name="city" class="input" value="<?= e($w['city']) ?>" maxlength="80" placeholder="—" aria-label="<?= e(t('fields.city')) ?>">
                    <a class="num" href="<?= e(url('/products', ['warehouse_id' => $w['id']])) ?>"><?= e(format_number($w['products'])) ?></a>
                    <span class="num nowrap"><strong><?= e(format_stock_value($w['value'])) ?></strong><?php if ($value > 0): ?> <small class="muted"><?= e(format_number((float) $w['value'] / $value * 100)) ?> %</small><?php endif; ?></span>
                    <span><input type="hidden" name="is_active" value="0"><input type="checkbox" class="st-switch" name="is_active" value="1"<?= (int) $w['is_active'] === 1 ? ' checked' : '' ?> aria-label="<?= e(t('fields.is_active')) ?>"></span>
                    <button type="submit" class="st-save" title="<?= e(t('common.save')) ?>" aria-label="<?= e(t('common.save') . ' · ' . $w['name']) ?>"><i data-lucide="check"></i></button>
                </form>
            <?php endforeach; ?>
            <form method="post" action="<?= e(url('/settings/warehouses')) ?>" class="st-row st-row--new" data-live data-confirm-kind="create" data-confirm-title="<?= e(t('settings.warehouse_add')) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="is_active" value="1">
                <input name="code" class="input st-code" maxlength="10" required placeholder="<?= e(t('settings.code_placeholder')) ?>" aria-label="<?= e(t('fields.code')) ?>">
                <input name="name" class="input" maxlength="80" required placeholder="<?= e(t('settings.new_warehouse')) ?>" aria-label="<?= e(t('fields.name')) ?>">
                <select name="site_id" class="input" required aria-label="<?= e(t('fields.site_id')) ?>">
                        <?php foreach ($sites as $s): ?>
                            <?php if ((int) $s['is_active'] === 1 || (string) $s['id'] === (string) ($sites[0]['id'] ?? '')): ?>
                                <option value="<?= e($s['id']) ?>"<?= (string) $s['id'] === (string) ($sites[0]['id'] ?? '') ? ' selected' : '' ?>><?= e($s['name']) ?></option>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </select>
                <input name="city" class="input" maxlength="80" placeholder="<?= e(t('fields.city')) ?>" aria-label="<?= e(t('fields.city')) ?>">
                <button type="submit" class="btn btn--primary btn--sm st-add"><i data-lucide="plus"></i><?= e(t('settings.add')) ?></button>
            </form>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($tab === 'categories'): ?>
    <section class="card pf-card">
        <div class="card__title"><h2><i data-lucide="tags"></i><?= e(t('settings.categories')) ?> <span class="badge badge--muted"><?= e(count($categories)) ?></span></h2></div>
        <div class="st-list st-list--cat">
            <?php if ($categories === []): ?>
                <p class="empty"><?= e(t('settings.categories_empty')) ?></p>
            <?php else: ?>
            <div class="st-row st-row--head">
                <span><?= e(t('fields.name')) ?></span><span class="num"><?= e(t('settings.products')) ?></span><span><?= e(t('fields.is_active')) ?></span><span></span>
            </div>
            <?php endif; ?>
            <?php foreach ($categories as $c): ?>
                <form method="post" action="<?= e(url('/settings/categories/' . $c['id'])) ?>" class="st-row<?= (int) $c['is_active'] === 1 ? '' : ' is-off' ?>" data-live data-confirm-title="<?= e($c['name']) ?>">
                    <?= csrf_field() ?>
                    <input name="name" class="input" value="<?= e($c['name']) ?>" maxlength="80" required aria-label="<?= e(t('fields.name')) ?>">
                    <a class="num" href="<?= e(url('/products', ['category_id' => $c['id']])) ?>"><?= e(format_number($c['products'])) ?></a>
                    <span><input type="hidden" name="is_active" value="0"><input type="checkbox" class="st-switch" name="is_active" value="1"<?= (int) $c['is_active'] === 1 ? ' checked' : '' ?> aria-label="<?= e(t('fields.is_active')) ?>"></span>
                    <button type="submit" class="st-save" title="<?= e(t('common.save')) ?>" aria-label="<?= e(t('common.save') . ' · ' . $c['name']) ?>"><i data-lucide="check"></i></button>
                </form>
            <?php endforeach; ?>
            <form method="post" action="<?= e(url('/settings/categories')) ?>" class="st-row st-row--new" data-live data-confirm-kind="create" data-confirm-title="<?= e(t('settings.category_add')) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="is_active" value="1">
                <input name="name" class="input" maxlength="80" required placeholder="<?= e(t('settings.new_category')) ?>" aria-label="<?= e(t('fields.name')) ?>">
                <button type="submit" class="btn btn--primary btn--sm st-add"><i data-lucide="plus"></i><?= e(t('settings.add')) ?></button>
            </form>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($tab === 'accounts'): ?>
    <section class="card pf-card">
        <div class="card__title"><h2><i data-lucide="landmark"></i><?= e(t('nav.settings_accounts')) ?> <span class="badge badge--muted"><?= e(count($accounts)) ?></span></h2>
            <a class="small" href="<?= e(url('/treasury/accounts')) ?>"><?= e(t('settings.accounts_treasury')) ?></a></div>
        <div class="st-list st-list--acc">
            <div class="st-row st-row--head">
                <span><?= e(t('fields.code')) ?></span><span><?= e(t('fields.name')) ?></span><span><?= e(t('treasury.kind')) ?></span><span><?= e(t('fields.currency')) ?></span><span><?= e(t('fields.site_id')) ?></span><span><?= e(t('treasury.account_number')) ?></span>
                <span class="num"><?= e(t('treasury.balance')) ?></span><span><?= e(t('fields.is_active')) ?></span><span></span>
            </div>
            <?php foreach ($accounts as $a): ?>
                <form method="post" action="<?= e(url('/treasury/accounts/' . $a['id'])) ?>" class="st-row<?= (int) $a['is_active'] === 1 ? '' : ' is-off' ?>" data-live data-confirm-title="<?= e($a['name']) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="_back" value="settings">
                    <input name="code" class="input st-code" value="<?= e($a['code']) ?>" maxlength="10" required aria-label="<?= e(t('fields.code')) ?>">
                    <input name="name" class="input" value="<?= e($a['name']) ?>" maxlength="80" required aria-label="<?= e(t('fields.name')) ?>">
                    <span class="st-text"><?= e($kinds[$a['kind']] ?? $a['kind']) ?></span>
                    <span class="st-text"><?= e($a['currency']) ?></span>
                    <span class="st-text"><?= e($a['site_name']) ?></span>
                    <input name="number" class="input" value="<?= e($a['number']) ?>" maxlength="60" placeholder="—" aria-label="<?= e(t('treasury.account_number')) ?>">
                    <a class="num nowrap" href="<?= e(url('/treasury/accounts/' . $a['id'])) ?>"><strong><?= e(format_currency($a['balance'], $a['currency'])) ?></strong></a>
                    <span><input type="hidden" name="is_active" value="0"><input type="checkbox" class="st-switch" name="is_active" value="1"<?= (int) $a['is_active'] === 1 ? ' checked' : '' ?> aria-label="<?= e(t('fields.is_active')) ?>"></span>
                    <button type="submit" class="st-save" title="<?= e(t('common.save')) ?>" aria-label="<?= e(t('common.save') . ' · ' . $a['name']) ?>"><i data-lucide="check"></i></button>
                </form>
            <?php endforeach; ?>
            <form method="post" action="<?= e(url('/treasury/accounts')) ?>" class="st-row st-row--new" data-live data-confirm-kind="create" data-confirm-title="<?= e(t('treasury.add_account')) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="_back" value="settings">
                <input type="hidden" name="is_active" value="1">
                <input name="code" class="input st-code" maxlength="10" required placeholder="<?= e(t('settings.account_code_placeholder')) ?>" aria-label="<?= e(t('fields.code')) ?>">
                <input name="name" class="input" maxlength="80" required placeholder="<?= e(t('settings.new_account')) ?>" aria-label="<?= e(t('fields.name')) ?>">
                <select name="kind" class="input" required aria-label="<?= e(t('treasury.kind')) ?>">
                    <?php foreach ($kinds as $k => $label): ?><option value="<?= e($k) ?>"><?= e($label) ?></option><?php endforeach; ?>
                </select>
                <select name="currency" class="input" required aria-label="<?= e(t('fields.currency')) ?>" title="<?= e(t('treasury.currency_hint')) ?>">
                    <?php foreach (['USD', ...$rates->codes()] as $code): ?><option value="<?= e($code) ?>"><?= e($code) ?></option><?php endforeach; ?>
                </select>
                <select name="site_id" class="input" required aria-label="<?= e(t('fields.site_id')) ?>">
                    <?php foreach ($sites as $s): ?><?php if ((int) $s['is_active'] === 1): ?><option value="<?= e($s['id']) ?>"><?= e($s['name']) ?></option><?php endif; ?><?php endforeach; ?>
                </select>
                <input name="number" class="input" maxlength="60" placeholder="<?= e(t('treasury.account_number')) ?>" aria-label="<?= e(t('treasury.account_number')) ?>">
                <input name="opening_balance" type="number" min="0" step="0.01" class="input num" placeholder="<?= e(t('treasury.opening_balance')) ?>" title="<?= e(t('treasury.opening_balance')) ?>" aria-label="<?= e(t('treasury.opening_balance')) ?>">
                <button type="submit" class="btn btn--primary btn--sm st-add"><i data-lucide="plus"></i><?= e(t('settings.add')) ?></button>
            </form>
        </div>
        <p class="pf-note"><?= e(t('settings.accounts_note')) ?></p>
        <?= $view->partial('partials/currency_setup', ['rates' => $rates]) ?>
    </section>
    <?php endif; ?>
</div>
</div>
