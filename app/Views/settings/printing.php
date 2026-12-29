<?php
/**
 * Impression : format, message de bas de ticket et impression automatique, par caisse et par dépôt (js/printing.js : ticket d'essai).
 * @var array{account: list<array>, warehouse: list<array>} $groups  @var array $sample contenu du ticket d'essai  @var string $company
 */
$view->share('pageScripts', ['js/live-page.js', 'js/printing.js']);
$titles = ['account' => ['printing.accounts', 'printing.accounts_hint'], 'warehouse' => ['printing.warehouses', 'printing.warehouses_hint']];
$formats = ['a4' => t('js.print_a4'), '80' => t('js.print_80'), '58' => t('js.print_58')];
?>
<div data-live-page data-t-error="<?= e(t('js.error_generic')) ?>">
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="printer"></i></span>
        <div><h1><?= e($title) ?></h1><div class="page-title__meta"><span><?= e(t('printing.intro')) ?></span></div></div>
    </div>
</div>
<form method="post" action="<?= e(url('/settings/printing')) ?>" class="printing" data-live data-no-confirm autocomplete="off">
    <?= csrf_field() ?>
    <?php foreach ($groups as $kind => $rows): ?>
    <section class="card">
        <div class="card__title"><h2><?= e(t($titles[$kind][0])) ?></h2></div>
        <p class="muted"><?= e(t($titles[$kind][1])) ?></p>
        <?php if ($rows === []): ?><p class="empty"><?= e(t('printing.none')) ?></p><?php else: ?>
        <div class="table-wrap">
            <table class="table" data-no-dt>
                <thead><tr><th><?= e(t('fields.name')) ?></th><th><?= e(t('printing.format')) ?></th><th><?= e(t('printing.message')) ?></th><?php if ($kind === 'account'): ?><th><?= e(t('printing.auto')) ?></th><?php endif; ?><th></th></tr></thead>
                <tbody>
                <?php foreach ($rows as $row): $name = "items[$kind][{$row['id']}]"; ?>
                    <tr data-print-row data-site="<?= e($row['site_name']) ?>">
                        <td><strong><?= e($row['name']) ?></strong><br><small class="muted"><?= e($row['site_name']) ?></small></td>
                        <td><select name="<?= e($name) ?>[format]" class="input" data-print-format aria-label="<?= e(t('printing.format') . ' · ' . $row['name']) ?>"><?php foreach ($formats as $value => $label): ?><option value="<?= e($value) ?>"<?= (string) $value === $row['print_format'] ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></td>
                        <td><input name="<?= e($name) ?>[message]" class="input" maxlength="200" value="<?= e($row['print_message'] ?? '') ?>" placeholder="<?= e(t('printing.message_placeholder')) ?>" data-print-message aria-label="<?= e(t('printing.message') . ' · ' . $row['name']) ?>"></td>
                        <?php if ($kind === 'account'): ?><td><label class="printing__auto"><input type="checkbox" name="<?= e($name) ?>[auto]" value="1"<?= $row['print_auto'] ? ' checked' : '' ?>> <?= e(t('printing.auto_label')) ?></label></td><?php endif; ?>
                        <td class="num"><button type="button" class="btn btn--sm" data-print-test><i data-lucide="receipt"></i><?= e(t('printing.test')) ?></button></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
    <?php endforeach; ?>
    <div class="form-actions"><button type="submit" class="btn btn--primary"><i data-lucide="save"></i><?= e(t('common.save')) ?></button></div>
</form>
<div class="alert alert--info"><i data-lucide="info"></i><div><?= e(t('printing.setup')) ?></div></div>
<script type="application/json" id="print-sample"><?= json_for_html($sample + ['company' => $company]) ?></script>
</div>
