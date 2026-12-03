<?php /** Fournisseurs : liste filtrable et exportable. */ ?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="truck"></i></span>
        <div><h1><?= e(t('nav.suppliers')) ?></h1><div class="page-title__meta"><span><?= e(t('suppliers.intro')) ?></span></div></div>
    </div>
    <div class="page-header__actions">
        <?= $view->partial('partials/export_buttons', ['table' => 'suppliers', 'exportTitle' => t('nav.suppliers')]) ?>
        <a class="btn btn--primary" href="<?= e(url('/suppliers/create')) ?>"><i data-lucide="plus"></i><?= e(t('suppliers.new')) ?></a>
    </div>
</div>
<section class="card">
    <form class="filters" data-filters-for="suppliers">
        <div class="field">
            <label for="filter-state"><?= e(t('fields.state')) ?></label>
            <select id="filter-state" name="state" class="input" data-filter>
                <option value=""><?= e(t('common.all')) ?></option>
                <option value="active"><?= e(t('user_state.active')) ?></option>
                <option value="inactive"><?= e(t('user_state.inactive')) ?></option>
            </select>
        </div>
    </form>
    <div class="table-wrap">
        <table class="display" data-table="suppliers" data-source="<?= e(url('/suppliers/data')) ?>" data-row-link="<?= e(url('/suppliers/{id}/edit')) ?>"></table>
    </div>
</section>
