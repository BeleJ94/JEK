<?php
/**
 * Audit des mouvements de stock (AuditController). Une seule barre de filtres pilote toute la page :
 * synthèse (indice de conformité, contrôles, auteurs, chronologie) chargée par /audit/summary, et piste d'audit
 * paginée par /audit/data. Interactions dans js/audit.js.
 *
 * @var array $filters  @var list<array> $warehouses  @var list<array> $authors
 */
use App\Domain\Audit;
use App\Domain\Movement;

$view->share('pageScripts', ['vendor/chart.umd.min.js', 'js/audit.js']);
$sel = static fn (mixed $current, mixed $value): string => $current !== null && (string) $current === (string) $value ? ' selected' : '';
$today = date('Y-m-d');
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="shield-check"></i></span>
        <div>
            <h1><?= e(t('audit.title')) ?></h1>
            <div class="page-title__meta"><span><?= e(t('audit.intro')) ?></span></div>
        </div>
    </div>
    <div class="page-header__actions">
        <span class="audit-readonly"><i data-lucide="lock"></i><?= e(t('audit.read_only')) ?></span>
        <button type="button" class="btn" data-audit-report="excel"><i data-lucide="file-spreadsheet"></i><?= e(t('audit.report_excel')) ?></button>
        <button type="button" class="btn btn--primary" data-audit-report="pdf"><i data-lucide="file-text"></i><?= e(t('audit.report_pdf')) ?></button>
    </div>
</div>

<div class="audit" data-audit data-summary-url="<?= e(url('/audit/summary')) ?>" data-movement-url="<?= e(url('/audit/movements/{id}')) ?>"
     data-voucher-url="<?= e(url('/vouchers/{id}')) ?>" data-product-url="<?= e(url('/products/{id}')) ?>">

    <!-- Filtres : période, dépôt, auteur, type, contrôle ; ils s'appliquent à toute la page -->
    <section class="card audit-filters">
        <form class="filters" data-filters-for="audit">
            <div class="field">
                <span class="field__label"><?= e(t('audit.period')) ?></span>
                <div class="seg-toggle" role="group" aria-label="<?= e(t('audit.period')) ?>">
                    <?php foreach (Audit::PERIODS as $days): ?>
                        <button type="button" data-audit-days="<?= e($days) ?>" aria-pressed="<?= $days === Audit::DEFAULT_PERIOD ? 'true' : 'false' ?>"><?= e(t('demand.days_short', ['days' => $days])) ?></button>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="field">
                <label for="audit-from"><?= e(t('common.from')) ?></label>
                <input id="audit-from" type="date" name="from" class="input" value="<?= e($filters['from']) ?>" max="<?= e($today) ?>" data-filter>
            </div>
            <div class="field">
                <label for="audit-to"><?= e(t('common.to')) ?></label>
                <input id="audit-to" type="date" name="to" class="input" value="<?= e($filters['to']) ?>" max="<?= e($today) ?>" data-filter>
            </div>
            <?php if (count($warehouses) > 1): ?>
            <div class="field">
                <label for="audit-warehouse"><?= e(t('fields.warehouse_id')) ?></label>
                <select id="audit-warehouse" name="warehouse_id" class="input" data-filter>
                    <option value=""><?= e(t('filters.all_warehouses')) ?></option>
                    <?php foreach ($warehouses as $warehouse): ?>
                        <option value="<?= e($warehouse['id']) ?>"<?= $sel($filters['warehouse_id'], $warehouse['id']) ?>><?= e($warehouse['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <div class="field">
                <label for="audit-user"><?= e(t('audit.author')) ?></label>
                <select id="audit-user" name="user_id" class="input" data-filter>
                    <option value=""><?= e(t('common.all')) ?></option>
                    <?php foreach ($authors as $author): ?>
                        <option value="<?= e($author['id']) ?>"<?= $sel($filters['user_id'], $author['id']) ?>><?= e($author['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="audit-type"><?= e(t('fields.type')) ?></label>
                <select id="audit-type" name="type" class="input" data-filter>
                    <option value=""><?= e(t('common.all')) ?></option>
                    <?php foreach (Movement::TYPES as $type): ?>
                        <option value="<?= e($type) ?>"<?= $sel($filters['type'], $type) ?>><?= e(t('movement_type.' . $type)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="audit-check"><?= e(t('audit.check')) ?></label>
                <select id="audit-check" name="check" class="input" data-filter>
                    <option value=""><?= e(t('audit.all_movements')) ?></option>
                    <option value="any"<?= $sel($filters['check'], 'any') ?>><?= e(t('audit.flagged_only')) ?></option>
                    <option value="clean"<?= $sel($filters['check'], 'clean') ?>><?= e(t('audit.clean_only')) ?></option>
                    <?php foreach (Audit::keys() as $key): ?>
                        <option value="<?= e($key) ?>"<?= $sel($filters['check'], $key) ?>><?= e(t('audit_check.' . $key)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </form>
    </section>

    <!-- Synthèse : indice de conformité et chiffres clés -->
    <section class="audit-hero" aria-live="polite">
        <div class="card audit-score" data-audit-score>
            <div class="audit-score__ring" data-audit-ring style="--p:0"><strong data-audit-compliance>—</strong><span><?= e(t('audit.compliance')) ?></span></div>
            <div class="audit-score__text">
                <span class="badge" data-audit-grade>…</span>
                <p data-audit-verdict class="muted"><?= e(t('js.dt.loading')) ?></p>
                <p class="audit-score__rule small muted"><?= e(t('audit.compliance_rule')) ?></p>
            </div>
        </div>
        <div class="kpis kpis--compact audit-kpis" data-audit-kpis></div>
    </section>

    <!-- Contrôles automatiques -->
    <section class="card">
        <div class="card__title">
            <h2><i data-lucide="list-checks"></i><?= e(t('audit.controls')) ?></h2>
            <span class="muted small"><?= e(t('audit.controls_hint')) ?></span>
        </div>
        <div class="audit-checks" data-audit-checks></div>
    </section>

    <div class="audit-split">
        <section class="card">
            <div class="card__title">
                <h2><i data-lucide="chart-column"></i><?= e(t('audit.timeline')) ?></h2>
                <span class="muted small" data-audit-timeline-hint><?= e(t('audit.timeline_hint')) ?></span>
            </div>
            <div class="chart-box audit-timeline"><canvas data-audit-timeline aria-label="<?= e(t('audit.timeline')) ?>" role="img"></canvas></div>
        </section>
        <section class="card">
            <div class="card__title">
                <h2><i data-lucide="users"></i><?= e(t('audit.by_author')) ?></h2>
                <span class="muted small"><?= e(t('audit.by_author_hint')) ?></span>
            </div>
            <div class="audit-authors" data-audit-authors></div>
        </section>
    </div>

    <!-- Piste d'audit -->
    <section class="card" data-audit-trail>
        <div class="card__title">
            <h2><i data-lucide="scan-search"></i><?= e(t('audit.trail')) ?></h2>
            <div class="page-header__actions"><?= $view->partial('partials/export_buttons', ['table' => 'audit', 'exportTitle' => t('audit.trail')]) ?></div>
        </div>
        <div class="chips audit-chips" data-audit-chips role="group" aria-label="<?= e(t('audit.check')) ?>"></div>
        <div class="table-wrap">
            <table class="display" data-table="audit" data-source="<?= e(url('/audit/data')) ?>" data-row-link="<?= e(url('/products/{product_id}')) ?>" data-row-modal></table>
        </div>
    </section>
</div>
