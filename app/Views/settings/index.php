<?php
/**
 * Paramètres : dépôts et catégories d'articles, côte à côte. Chaque ligne se modifie sur place ; l'enregistrement passe
 * par la fenêtre de confirmation, puis la page se met à jour sans rechargement (js/live-page.js).
 *
 * @var list<array> $warehouses  @var list<array> $categories
 */
$view->share('pageScripts', ['js/live-page.js']);
$active = static fn (array $rows): int => count(array_filter($rows, static fn (array $r): bool => (int) $r['is_active'] === 1));
$value = array_sum(array_map(static fn (array $w): float => (float) $w['value'], $warehouses));
$classified = array_sum(array_map(static fn (array $c): int => (int) $c['products'], $categories));
?>
<div data-live-page data-t-error="<?= e(t('js.error_generic')) ?>">
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="sliders-horizontal"></i></span>
        <div><h1><?= e(t('nav.settings')) ?></h1><div class="page-title__meta"><span><?= e(t('settings.intro')) ?></span></div></div>
    </div>
</div>

<section class="card pf-summary st-summary">
    <div class="pf-block">
        <div class="pf-figs">
            <div class="pf-fig pf-fig--lead">
                <span class="pf-fig__label"><?= e(t('settings.kpi_warehouses')) ?></span>
                <span class="pf-fig__value"><?= e($active($warehouses)) ?> <small>/ <?= e(count($warehouses)) ?></small></span>
            </div>
            <div class="pf-fig">
                <span class="pf-fig__label"><?= e(t('dashboard.stock_value')) ?></span>
                <span class="pf-fig__value"><?= e(format_money($value)) ?></span>
            </div>
            <div class="pf-fig">
                <span class="pf-fig__label"><?= e(t('settings.kpi_categories')) ?></span>
                <span class="pf-fig__value"><?= e($active($categories)) ?> <small>/ <?= e(count($categories)) ?></small></span>
            </div>
            <div class="pf-fig">
                <span class="pf-fig__label"><?= e(t('settings.kpi_items')) ?></span>
                <span class="pf-fig__value"><?= e(format_number($classified)) ?></span>
            </div>
        </div>
    </div>
</section>

<div class="st-grid">
    <section class="card pf-card">
        <div class="card__title"><h2><i data-lucide="warehouse"></i><?= e(t('settings.warehouses')) ?> <span class="badge badge--muted"><?= e(count($warehouses)) ?></span></h2><span class="muted small"><?= e(t('settings.warehouses_hint')) ?></span></div>
        <div class="st-list st-list--wh">
            <div class="st-row st-row--head">
                <span><?= e(t('fields.code')) ?></span><span><?= e(t('fields.name')) ?></span><span><?= e(t('fields.city')) ?></span>
                <span class="num"><?= e(t('settings.products')) ?></span><span class="num"><?= e(t('dashboard.stock_value')) ?></span><span><?= e(t('fields.is_active')) ?></span><span></span>
            </div>
            <?php foreach ($warehouses as $w): ?>
                <form method="post" action="<?= e(url('/settings/warehouses/' . $w['id'])) ?>" class="st-row<?= (int) $w['is_active'] === 1 ? '' : ' is-off' ?>" data-live data-confirm-title="<?= e($w['name']) ?>">
                    <?= csrf_field() ?>
                    <input name="code" class="input st-code" value="<?= e($w['code']) ?>" maxlength="10" required aria-label="<?= e(t('fields.code')) ?>">
                    <input name="name" class="input" value="<?= e($w['name']) ?>" maxlength="80" required aria-label="<?= e(t('fields.name')) ?>">
                    <input name="city" class="input" value="<?= e($w['city']) ?>" maxlength="80" placeholder="—" aria-label="<?= e(t('fields.city')) ?>">
                    <a class="num" href="<?= e(url('/products', ['warehouse_id' => $w['id']])) ?>"><?= e(format_number($w['products'])) ?></a>
                    <span class="num nowrap"><strong><?= e(format_money($w['value'])) ?></strong><?php if ($value > 0): ?> <small class="muted"><?= e(format_number((float) $w['value'] / $value * 100)) ?> %</small><?php endif; ?></span>
                    <span><input type="hidden" name="is_active" value="0"><input type="checkbox" class="st-switch" name="is_active" value="1"<?= (int) $w['is_active'] === 1 ? ' checked' : '' ?> aria-label="<?= e(t('fields.is_active')) ?>"></span>
                    <button type="submit" class="st-save" title="<?= e(t('common.save')) ?>" aria-label="<?= e(t('common.save') . ' · ' . $w['name']) ?>"><i data-lucide="check"></i></button>
                </form>
            <?php endforeach; ?>
            <form method="post" action="<?= e(url('/settings/warehouses')) ?>" class="st-row st-row--new" data-live data-confirm-kind="create" data-confirm-title="<?= e(t('settings.warehouse_add')) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="is_active" value="1">
                <input name="code" class="input st-code" maxlength="10" required placeholder="<?= e(t('settings.code_placeholder')) ?>" aria-label="<?= e(t('fields.code')) ?>">
                <input name="name" class="input" maxlength="80" required placeholder="<?= e(t('settings.new_warehouse')) ?>" aria-label="<?= e(t('fields.name')) ?>">
                <input name="city" class="input" maxlength="80" placeholder="<?= e(t('fields.city')) ?>" aria-label="<?= e(t('fields.city')) ?>">
                <button type="submit" class="btn btn--primary btn--sm st-add"><i data-lucide="plus"></i><?= e(t('settings.add')) ?></button>
            </form>
        </div>
    </section>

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
        <p class="pf-note"><?= e(t('settings.categories_hint')) ?></p>
    </section>
</div>
</div>
