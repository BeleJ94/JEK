<?php
/**
 * Mouvements de trésorerie (TreasuryController::journal), deux onglets :
 * - Liste : raccourcis (période, sens, sans justificatif), filtres, totaux, fiche du mouvement au clic (treasury.js) ;
 * - Synthèse : relevé par compte, entrées et sorties par nature, encaissements attendus (treasury/summary).
 *
 * @var list<array> $accounts  @var array $filters  @var bool $canManage  @var string $tab list | summary
 */
use App\Domain\Treasury;

$view->share('pageScripts', ['js/reports.js', 'js/treasury.js']);
$sel = static fn (mixed $current, mixed $value): string => $current !== null && (string) $current === (string) $value ? ' selected' : '';
$today = date('Y-m-d');
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="list"></i></span>
        <div>
            <h1><?= e(t('treasury.journal')) ?></h1>
            <div class="page-title__meta"><span><?= e(t('treasury.journal_intro')) ?></span></div>
        </div>
    </div>
    <div class="page-header__actions">
        <?php if ($canManage): ?>
            <?php if ($canTransfer): ?><a class="btn" href="<?= e(url('/treasury/create', ['type' => 'transfer', 'back' => '/treasury/journal'])) ?>"><i data-lucide="arrow-left-right"></i><?= e(t('treasury.new_transfer')) ?></a><?php endif; ?>
            <a class="btn cash-btn cash-btn--in" href="<?= e(url('/treasury/create', ['type' => 'in', 'back' => '/treasury/journal'])) ?>"><i data-lucide="arrow-down-to-line"></i><?= e(t('treasury.new_in')) ?></a>
            <a class="btn cash-btn cash-btn--out" href="<?= e(url('/treasury/create', ['type' => 'out', 'back' => '/treasury/journal'])) ?>"><i data-lucide="arrow-up-from-line"></i><?= e(t('treasury.new_out')) ?></a>
        <?php endif; ?>
    </div>
</div>

<div class="fx-tabs mv-tabs" data-tabs role="tablist">
    <button type="button" role="tab" aria-controls="tab-list" aria-selected="<?= $tab === 'list' ? 'true' : 'false' ?>"><i data-lucide="list" class="icon-inline"></i> <?= e(t('treasury.tab_list')) ?></button>
    <button type="button" role="tab" aria-controls="tab-summary" aria-selected="<?= $tab === 'summary' ? 'true' : 'false' ?>"><i data-lucide="pie-chart" class="icon-inline"></i> <?= e(t('treasury.tab_summary')) ?></button>
</div>

<div id="tab-list" class="treasury" data-treasury<?= $tab === 'list' ? '' : ' hidden' ?> data-movement-url="<?= e(url('/treasury/movements/{id}')) ?>" data-proof-url="<?= e(url('/treasury/movements/{id}/proof')) ?>"
     data-reservation-url="<?= e(url('/reservations/{id}')) ?>" data-can-manage="<?= $canManage ? '1' : '0' ?>" data-csrf="<?= e(csrf_token()) ?>">
    <section class="card">
        <div class="mv-quick">
            <div class="mv-seg" role="group" aria-label="<?= e(t('treasury.direction')) ?>" data-quick-direction>
                <?php foreach (['' => t('common.all'), 'in' => t('treasury.direction_in'), 'out' => t('treasury.direction_out')] as $v => $label): ?>
                    <button type="button" data-value="<?= e($v) ?>" aria-pressed="<?= (string) ($filters['direction'] ?? '') === (string) $v ? 'true' : 'false' ?>"><?= e($label) ?></button>
                <?php endforeach; ?>
            </div>
            <div class="mv-chips" role="group" aria-label="<?= e(t('treasury.period_label')) ?>" data-quick-period>
                <?php foreach (['today' => t('treasury.p_today'), 'week' => t('treasury.p_week'), 'month' => t('treasury.p_month'), 'last_month' => t('treasury.p_last_month'), 'all' => t('treasury.p_all')] as $v => $label): ?>
                    <button type="button" class="mv-chip" data-value="<?= e($v) ?>"><?= e($label) ?></button>
                <?php endforeach; ?>
                <button type="button" class="mv-chip mv-chip--warn" data-quick-proof aria-pressed="<?= ($filters['proof'] ?? '') === 'without' ? 'true' : 'false' ?>"><i data-lucide="paperclip"></i><?= e(t('treasury.proof_without')) ?></button>
            </div>
            <div class="mv-export"><?= $view->partial('partials/export_buttons', ['table' => 'treasury', 'exportTitle' => t('treasury.journal')]) ?></div>
        </div>
        <form class="filters" data-filters-for="treasury">
            <div class="field">
                <label for="tr-account"><?= e(t('treasury.account')) ?></label>
                <select id="tr-account" name="account_id" class="input" data-filter>
                    <option value=""><?= e(t('treasury.all_accounts')) ?></option>
                    <?php foreach ($accounts as $a): ?>
                        <option value="<?= e($a['id']) ?>"<?= $sel($filters['account_id'], $a['id']) ?>><?= e(account_label($a)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="tr-category"><?= e(t('treasury.category')) ?></label>
                <select id="tr-category" name="category" class="input" data-filter>
                    <option value=""><?= e(t('common.all')) ?></option>
                    <?php foreach (Treasury::allCategories() as $c): ?>
                        <option value="<?= e($c) ?>"<?= $sel($filters['category'], $c) ?>><?= e(t('treasury_category.' . $c)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="tr-from"><?= e(t('common.from')) ?></label>
                <input id="tr-from" type="date" name="from" class="input" value="<?= e($filters['from']) ?>" max="<?= e($today) ?>" data-filter>
            </div>
            <div class="field">
                <label for="tr-to"><?= e(t('common.to')) ?></label>
                <input id="tr-to" type="date" name="to" class="input" value="<?= e($filters['to']) ?>" max="<?= e($today) ?>" data-filter>
            </div>
            <button type="button" class="btn btn--sm filters__toggle" data-filters-toggle aria-expanded="false">
                <i data-lucide="sliders-horizontal"></i><?= e(t('common.more_filters')) ?><span class="filters__toggle-count" data-filters-more-count hidden></span>
            </button>
            <div class="filters__more" data-filters-more hidden>
                <div class="field">
                    <label for="tr-direction"><?= e(t('treasury.direction')) ?></label>
                    <select id="tr-direction" name="direction" class="input" data-filter>
                        <option value=""><?= e(t('common.all')) ?></option>
                        <option value="in"<?= $sel($filters['direction'], 'in') ?>><?= e(t('treasury.direction_in')) ?></option>
                        <option value="out"<?= $sel($filters['direction'], 'out') ?>><?= e(t('treasury.direction_out')) ?></option>
                    </select>
                </div>
                <div class="field">
                    <label for="tr-type"><?= e(t('fields.type')) ?></label>
                    <select id="tr-type" name="type" class="input" data-filter>
                        <option value=""><?= e(t('common.all')) ?></option>
                        <?php foreach (Treasury::TYPES as $type): ?>
                            <option value="<?= e($type) ?>"<?= $sel($filters['type'], $type) ?>><?= e(t('treasury_type.' . $type)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label for="tr-proof"><?= e(t('treasury.proof')) ?></label>
                    <select id="tr-proof" name="proof" class="input" data-filter>
                        <option value=""><?= e(t('common.all')) ?></option>
                        <option value="with"<?= $sel($filters['proof'], 'with') ?>><?= e(t('treasury.proof_with')) ?></option>
                        <option value="without"<?= $sel($filters['proof'], 'without') ?>><?= e(t('treasury.proof_without')) ?></option>
                    </select>
                </div>
            </div>
        </form>

        <div class="mv-totals" data-report-totals="treasury">
            <div><span><?= e(t('treasury.kpi_in')) ?></span><strong class="text-success" data-report-total="in">—</strong></div>
            <i data-lucide="minus" aria-hidden="true"></i>
            <div><span><?= e(t('treasury.kpi_out')) ?></span><strong class="text-danger" data-report-total="out">—</strong></div>
            <i data-lucide="equal" aria-hidden="true"></i>
            <div class="mv-totals__key"><span><?= e(t('treasury.kpi_net')) ?></span><strong data-report-total="net">—</strong></div>
            <div class="mv-totals__count"><strong data-report-total="count">—</strong> <span><?= e(t('treasury.kpi_count_short')) ?></span></div>
        </div>

        <div class="table-wrap"><table class="display" data-table="treasury" data-source="<?= e(url('/treasury/data')) ?>" data-row-link="<?= e(url('/treasury/movements/{id}')) ?>" data-row-modal></table></div>
    </section>
</div>

<div id="tab-summary" class="treasury"<?= $tab === 'summary' ? '' : ' hidden' ?>>
    <?= $view->partial('treasury/summary', compact('from', 'to', 'accountId', 'accounts', 'statement', 'categories', 'forecast', 'previous')) ?>
</div>
