<?php
/** @var \App\Security\CurrentUser $currentUser  @var string $content  @var string $currentPath  @var string $appName  @var string $company */
/*
 * Menu horizontal, hiérarchisé par métier. Une entrée est soit un lien direct, soit un groupe déroulant :
 *   lien   : [chemin, icône Lucide, libellé, permission, pastille]
 *   groupe : ['group', icône, libellé, [liens]]
 * Pastille : clés de notification (NotificationService) dont le total s'affiche sur le lien ; un groupe additionne
 * celles de ses liens. Un lien sans permission accordée n'est pas rendu ; un groupe réduit à un lien devient ce lien.
 * Chaque lien d'un groupe est décrit par nav_hint.<chemin, « / » remplacés par « _ »>.
 */
$menu = [
    ['/', 'layout-dashboard', 'nav.dashboard', 'dashboard.view', null],
    ['/products', 'package', 'nav.products', 'stock.view', 'stock_out stock_low'],
    ['group', 'arrow-left-right', 'nav.movements', [
        ['/movements', 'list', 'nav.movements_journal', 'stock.view', null],
        ['/vouchers', 'file-stack', 'nav.vouchers', 'stock.view', null],
        ['/exits', 'clipboard-check', 'nav.exits', 'stock.view', 'exits_pending'],
        ['/transfers', 'truck', 'nav.transfers', 'stock.view', 'transfers_to_receive'],
    ]],
    ['/reservations', 'bookmark-check', 'nav.reservations', 'reservations.view', null],
    ['/invoices', 'receipt-text', 'nav.invoices', 'invoices.view', 'invoices_to_collect'],
    ['/deliveries', 'truck', 'nav.deliveries', 'deliveries.view', 'to_deliver'],
    ['/returns', 'undo-2', 'nav.returns', 'returns.approve', 'returns_pending'],
    ['group', 'chart-column', 'nav.section_reports', [
        ['/reports/good', 'package-check', 'report_title.good', 'stock_reports.view', null],
        ['/reports/bad', 'package-x', 'report_title.bad', 'stock_reports.view', null],
        ['/reports/reservations', 'bookmark-check', 'report_title.reservations', 'reports.view', null],
        ['/reports/supply', 'truck', 'report_title.supply', 'reports.view', null],
        ['/reports/movements', 'arrow-left-right', 'report_title.movements', 'stock_reports.view', null],
    ]],
    ['group', 'wallet', 'nav.treasury', [
        ['/treasury', 'layout-dashboard', 'nav.treasury_overview', 'treasury.view', null],
        ['/treasury/accounts', 'landmark', 'nav.treasury_accounts', 'treasury.view', null],
        ['/treasury/journal', 'list', 'nav.treasury_journal', 'treasury.view', null],
        ['/treasury/sites', 'scale', 'nav.treasury_sites', 'treasury.view', null],
    ]],
    ['/audit', 'shield-check', 'nav.audit', 'audit.view', null],
    ['group', 'users-round', 'nav.section_partners', [
        ['/customers', 'contact', 'nav.customers', 'customers.view', null],
        ['/purchases', 'clipboard-list', 'nav.purchases', 'purchases.view', 'purchases_late'],
        ['/suppliers', 'truck', 'nav.suppliers', 'suppliers.manage', null],
    ]],
    ['group', 'settings', 'nav.section_admin', [
        ['/settings/sites', 'map-pin', 'nav.settings_sites', 'settings.manage', null],
        ['/settings/warehouses', 'warehouse', 'nav.settings_warehouses', 'settings.manage', null],
        ['/settings/categories', 'tags', 'nav.settings_categories', 'settings.manage', null],
        ['/settings/accounts', 'landmark', 'nav.settings_accounts', 'treasury.accounts', null],
        ['/settings/rates', 'arrow-left-right', 'nav.settings_rates', 'rates.manage', null],
        ['/settings/printing', 'printer', 'nav.settings_printing', 'settings.manage', null],
        ['/users', 'users', 'nav.users', 'users.manage', 'users_locked'],
        ['/activity', 'history', 'nav.activity', 'activity.view', 'login_failed'],
        ['/settings/import', 'file-up', 'nav.settings_import', 'data.import', null],
        ['/settings/reset', 'rotate-ccw', 'nav.settings_reset', 'data.reset', null],
    ]],
];
// Sans accès au stock (Financier), l'accueil est le tableau de bord de la trésorerie : pas d'entrée « Tableau de bord » vide.
if (!$currentUser->can('stock.view') && $currentUser->can('treasury.view')) {
    $menu = array_values(array_filter($menu, static fn (array $e): bool => $e[0] !== '/'));
}
$badge = static fn (?string $keys): string => $keys ? '<span class="nav__badge" data-nav-badge="' . e($keys) . '" hidden></span>' : '';
$isCurrent = static fn (array $l): bool => nav_current($currentPath, $l[0]) !== '';
/*
 * Fil d'Ariane, déduit du menu : Accueil › groupe › rubrique › [parents] › page en cours.
 * La rubrique est celle dont le chemin préfixe l'adresse (la plus précise) ; les pages rangées ailleurs dans l'adresse
 * sont rattachées à leur rubrique par $crumbHomes. Une vue ajoute des parents (l'article d'un mouvement…) avec
 * $view->share('crumbs', [[libellé, adresse], …]).
 */
$crumbHomes = ['/treasury/closings' => '/treasury/accounts'];
$crumbPath = $currentPath;
foreach ($crumbHomes as $prefix => $home) {
    if ($currentPath === $prefix || str_starts_with($currentPath, $prefix . '/')) {
        $crumbPath = $home . '/';
    }
}
$section = null; // [lien du menu, libellé du groupe ou null]
foreach ($menu as $entry) {
    foreach ($entry[0] === 'group' ? $entry[3] : [$entry] as $link) {
        $match = $link[0] !== '/' && ($crumbPath === $link[0] || str_starts_with($crumbPath, $link[0] . '/'));
        if ($match && ($section === null || strlen($link[0]) > strlen($section[0][0])) && $currentUser->can($link[3])) {
            $section = [$link, $entry[0] === 'group' ? $entry[2] : null];
        }
    }
}
$breadcrumbs = []; // [libellé, adresse ou null]
if ($currentPath !== '/') {
    $breadcrumbs[] = [t('nav.home'), $currentUser->can('dashboard.view') ? url('/') : null];
    if ($section !== null) {
        if ($section[1] !== null) {
            $breadcrumbs[] = [t($section[1]), null];
        }
        $onSection = $currentPath === $section[0][0];
        $breadcrumbs[] = [t($section[0][2]), $onSection ? null : url($section[0][0])];
    }
    foreach ((array) ($view->shared('crumbs') ?? []) as $crumb) {
        $breadcrumbs[] = [(string) $crumb[0], $crumb[1] ?? null];
    }
    if (($section === null || $currentPath !== $section[0][0]) && trim((string) ($title ?? '')) !== '') {
        $breadcrumbs[] = [(string) $title, null];
    }
}
/** Lien direct de la barre. */
$navLink = static function (array $l) use ($currentPath, $badge): string {
    return '<li class="hnav__item"><a class="hnav__link" href="' . e(url($l[0])) . '"' . nav_current($currentPath, $l[0]) . '><i data-lucide="' . e($l[1]) . '"></i>'
        . '<span class="nav__text">' . e(t($l[2])) . '</span>' . $badge($l[4]) . '</a></li>';
};
/** Groupe déroulant : son bouton, puis ses liens avec une ligne de description. */
$navGroup = static function (array $g, array $links) use ($currentPath, $badge, $isCurrent): string {
    $id = 'hnav-' . preg_replace('/\W+/', '-', $g[2]);
    $active = array_filter($links, $isCurrent) !== [];
    $keys = trim(implode(' ', array_filter(array_column($links, 4))));
    $html = '<li class="hnav__item hnav__group" data-hnav><button type="button" class="hnav__link' . ($active ? ' is-active' : '') . '" aria-haspopup="true" aria-expanded="false" aria-controls="' . e($id) . '">'
        . '<i data-lucide="' . e($g[1]) . '"></i><span>' . e(t($g[2])) . '</span>' . $badge($keys !== '' ? $keys : null) . '<i data-lucide="chevron-down" class="hnav__caret"></i></button>'
        . '<ul class="hnav__menu" id="' . e($id) . '">';
    foreach ($links as $l) {
        $html .= '<li><a href="' . e(url($l[0])) . '"' . nav_current($currentPath, $l[0]) . '><span class="hnav__icon"><i data-lucide="' . e($l[1]) . '"></i></span>'
            . '<span class="hnav__label"><strong class="nav__text">' . e(t($l[2])) . '</strong><small>' . e(t('nav_hint.' . str_replace('/', '_', trim($l[0], '/')))) . '</small></span>' . $badge($l[4]) . '</a></li>';
    }

    return $html . '</ul></li>';
};
?>
<!doctype html>
<html lang="<?= e(\App\Core\I18n::current()->locale()) ?>">
<head>
    <?= $view->partial('partials/head', ['title' => $title ?? null]) ?>
</head>
<body>
<a class="skip-link" href="#main"><?= e(t('nav.skip')) ?></a>
<div class="layout layout--top">
    <header class="hbar">
        <div class="hbar__top topbar">
            <button type="button" class="btn btn--ghost topbar__menu" data-toggle-sidebar aria-controls="sidebar" aria-expanded="false" aria-label="<?= e(t('nav.menu')) ?>">
                <i data-lucide="menu"></i>
            </button>
            <a class="hbar__brand" href="<?= e(url('/')) ?>">
                <?= $view->partial('partials/logo', ['company' => $company, 'compact' => true]) ?>
            </a>
            <?php if ($currentUser->can('dashboard.view')): ?>
            <?php /* Recherche rapide : pages du menu et éléments des modules (Ctrl + K) — js/jek-command.js */ ?>
            <button type="button" class="topbar__search" data-cmdk-open data-url="<?= e(url('/search')) ?>" aria-label="<?= e(t('search.open')) ?>">
                <i data-lucide="search"></i><span><?= e(t('search.placeholder')) ?></span><kbd>Ctrl K</kbd>
            </button>
            <div class="notif" data-notifications data-url="<?= e(url('/notifications')) ?>" data-user="<?= e($currentUser->id) ?>" data-scope="<?= e($company) ?>">
                <button type="button" class="btn btn--ghost notif__btn" data-notif-toggle aria-haspopup="true" aria-expanded="false" aria-label="<?= e(t('notify.title')) ?>">
                    <i data-lucide="bell"></i><span class="notif__badge" data-notif-badge hidden></span>
                </button>
                <div class="notif__panel" data-notif-panel hidden>
                    <div class="notif__head">
                        <div><strong><?= e(t('notify.title')) ?></strong><small class="muted" data-notif-scope></small></div>
                        <button type="button" class="link-btn small" data-notif-seen><?= e(t('notify.mark_seen')) ?></button>
                    </div>
                    <div class="notif__body" data-notif-list><p class="notif__empty"><?= e(t('js.dt.loading')) ?></p></div>
                </div>
            </div>
            <?php endif; ?>
            <?php if (isset($siteScope) && count($siteChoices = $siteScope->choices()) > 1): ?>
            <?php /* Sélecteur de site : restreint les listes, le stock et les rapports au site choisi (App\Security\SiteScope). */ ?>
            <form method="post" action="<?= e(url('/site')) ?>" class="topsite" data-no-confirm>
                <?= csrf_field() ?>
                <input type="hidden" name="back" value="<?= e($currentPath) ?>">
                <i data-lucide="map-pin" aria-hidden="true"></i>
                <select name="site_id" class="topsite__select" data-autosubmit aria-label="<?= e(t('sites.switch')) ?>" title="<?= e(t('sites.switch')) ?>">
                    <option value=""><?= e($siteScope->unrestricted() ? t('sites.all') : t('sites.all_mine')) ?></option>
                    <?php foreach ($siteChoices as $s): ?>
                        <option value="<?= e($s['id']) ?>"<?= $siteScope->selectedSiteId() === $s['id'] ? ' selected' : '' ?>><?= e($s['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <noscript><button type="submit" class="btn btn--sm"><?= e(t('common.save')) ?></button></noscript>
            </form>
            <?php endif; ?>
            <?= $view->partial('partials/lang_switch', ['currentPath' => $currentPath]) ?>
            <div class="topbar__user">
                <span class="avatar" aria-hidden="true"><?= e($currentUser->initials()) ?></span>
                <span class="name"><?= e($currentUser->name()) ?><br><small class="muted"><?= e(t($currentUser->role->labelKey())) ?></small></span>
                <a href="<?= e(url('/account/password')) ?>" class="btn btn--ghost" title="<?= e(t('password.title')) ?>" aria-label="<?= e(t('password.title')) ?>"><i data-lucide="key-round"></i></a>
                <form method="post" action="<?= e(url('/logout')) ?>">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn--ghost" title="<?= e(t('auth.logout')) ?>" aria-label="<?= e(t('auth.logout')) ?>"><i data-lucide="log-out"></i></button>
                </form>
            </div>
        </div>
    </header>
    <?php /* Barre de menus : reste visible en haut de l'écran pendant le défilement. */ ?>
    <nav class="hnav" id="sidebar" aria-label="<?= e(t('nav.main')) ?>">
        <ul class="hnav__list">
            <?php foreach ($menu as $entry): ?>
                <?php if ($entry[0] === 'group'): ?>
                    <?php $links = array_values(array_filter($entry[3], static fn (array $l) => $currentUser->can($l[3]))); ?>
                    <?php if (count($links) === 1): ?><?= $navLink($links[0]) ?><?php elseif ($links !== []): ?><?= $navGroup($entry, $links) ?><?php endif; ?>
                <?php elseif ($currentUser->can($entry[3])): ?>
                    <?= $navLink($entry) ?>
                <?php endif; ?>
            <?php endforeach; ?>
            <?php /* Entrées qui ne tiennent pas sur la ligne : regroupées ici par js/app.js (écran étroit). */ ?>
            <li class="hnav__item hnav__group hnav__more" data-hnav data-hnav-more hidden><button type="button" class="hnav__link" aria-haspopup="true" aria-expanded="false" aria-controls="hnav-more">
                <i data-lucide="more-horizontal"></i><span><?= e(t('nav.more')) ?></span><i data-lucide="chevron-down" class="hnav__caret"></i></button>
                <ul class="hnav__menu hnav__menu--end" id="hnav-more"></ul></li>
        </ul>
    </nav>
    <div class="main">
        <main id="main" class="content">
            <?php if (count($breadcrumbs) > 1): ?>
                <nav class="crumbs" aria-label="<?= e(t('nav.breadcrumb')) ?>">
                    <ol>
                        <?php foreach ($breadcrumbs as $i => [$crumbLabel, $crumbUrl]): ?>
                            <?php $last = $i === count($breadcrumbs) - 1; ?>
                            <li<?= $last ? ' aria-current="page"' : '' ?>>
                                <?php if ($i === 0): ?><i data-lucide="house"></i><?php endif; ?>
                                <?php if ($crumbUrl !== null && !$last): ?><a href="<?= e($crumbUrl) ?>"><?= e($crumbLabel) ?></a><?php else: ?><span><?= e($crumbLabel) ?></span><?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                </nav>
            <?php endif; ?>
            <?= $view->partial('partials/flash', ['flashSuccess' => $flashSuccess ?? null, 'flashError' => $flashError ?? null]) ?>
            <?= $content ?>
        </main>
    </div>
</div>
<?= $view->partial('partials/scripts', ['pageScripts' => $pageScripts ?? []]) ?>
</body>
</html>
