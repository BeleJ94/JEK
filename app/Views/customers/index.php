<?php /** Clients : liste filtrable et exportable. */ ?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="contact"></i></span>
        <div><h1><?= e(t('nav.customers')) ?></h1><div class="page-title__meta"><span><?= e(t('customers.intro')) ?></span></div></div>
    </div>
    <div class="page-header__actions">
        <?= $view->partial('partials/export_buttons', ['table' => 'customers', 'exportTitle' => t('nav.customers')]) ?>
        <a class="btn btn--primary" href="<?= e(url('/customers/create')) ?>"><i data-lucide="plus"></i><?= e(t('customers.new')) ?></a>
    </div>
</div>
<section class="card">
    <form class="filters" data-filters-for="customers">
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
        <table class="display" data-table="customers" data-source="<?= e(url('/customers/data')) ?>" data-row-link="<?= e(url('/customers/{id}')) ?>"></table>
    </div>
</section>
