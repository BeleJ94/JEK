<?php
/**
 * Administration → Import des référentiels, en AJAX (js/import.js) :
 *  1) déposer le fichier (glisser-déposer) : envoi avec progression, lecture et vérification à blanc ;
 *  2) aperçu : par feuille, chaque ligne avec son état (à créer, à mettre à jour, ignorée, en erreur) ;
 *  3) valider : import réel en une transaction, résultat et mots de passe provisoires.
 * Sans JavaScript, les formulaires fonctionnent en pages classiques ($check, $done, $error).
 *
 * @var list<string> $sheets  @var string|null $error  @var array|null $check  @var array|null $done
 */
$view->share('pageScripts', ['js/import.js']);
$text = [
    'create' => t('import.st_create'), 'update' => t('import.st_update'), 'skip' => t('import.st_skip'), 'error' => t('import.st_error'),
    'rows' => t('import.rows'), 'all' => t('common.all'), 'errors_only' => t('import.filter_errors'), 'line' => t('import.line'),
    'status' => t('import.status'), 'ready' => t('import.ready', ['n' => ':n']), 'blocked' => t('import.check_ko', ['n' => ':n']),
    'sending' => t('import.step_send'), 'reading' => t('import.step_read'), 'checking' => t('import.step_verify'), 'saving' => t('import.step_save'),
    'confirm_title' => t('import.confirm_title'), 'confirm_text' => t('import.confirm_text'), 'confirm_ok' => t('import.run'), 'cancel' => t('common.cancel'),
    'done' => t('import.done'), 'failed' => t('js.error_generic'), 'copy' => t('import.copy'), 'copied' => t('import.copied'), 'print' => t('import.print'),
    'passwords' => t('import.passwords'), 'passwords_hint' => t('import.passwords_hint'), 'login' => t('import.login'), 'name' => t('import.full_name'),
    'password' => t('import.temp_password'), 'created' => t('import.created'), 'updated' => t('import.updated'), 'skipped' => t('import.skipped'),
    'value_read' => t('import.value_read'), 'how_fix' => t('import.how_fix'), 'all_errors' => t('import.all_errors'), 'col' => t('import.column'), 'empty' => t('import.empty_value'),
    'sheet' => t('import.sheet'), 'search' => t('import.search'), 'nothing' => t('import.nothing'), 'too_big' => t('import.error_file'), 'xlsx_only' => t('import.error_file'),
];
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="file-up"></i></span>
        <div><h1><?= e($title) ?></h1><div class="page-title__meta"><span><?= e(t('import.intro')) ?></span></div></div>
    </div>
    <div class="page-header__actions">
        <a class="btn" href="<?= e(url('/settings/import/template')) ?>"><i data-lucide="download"></i><?= e(t('import.download_template')) ?></a>
    </div>
</div>

<div class="im" data-im data-check-url="<?= e(url('/settings/import')) ?>" data-run-url="<?= e(url('/settings/import/run')) ?>">
    <script type="application/json" id="import-text"><?= json_encode($text, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?></script>

    <ol class="im-steps" data-im-steps>
        <li class="is-active" data-step="1"><span>1</span><?= e(t('import.step_check')) ?></li>
        <li data-step="2"><span>2</span><?= e(t('import.step_preview')) ?></li>
        <li data-step="3"><span>3</span><?= e(t('import.step_run')) ?></li>
    </ol>

    <?php if ($error !== null): ?>
        <div class="alert alert--error" role="alert"><i data-lucide="alert-triangle"></i><div><?= e($error) ?></div></div>
    <?php endif; ?>
    <div class="alert alert--error" role="alert" data-im-error hidden><i data-lucide="alert-triangle"></i><div data-im-error-text></div></div>

    <section class="card im-upload-card" data-im-upload>
        <form method="post" action="<?= e(url('/settings/import')) ?>" enctype="multipart/form-data" data-im-form data-no-confirm>
            <?= csrf_field() ?>
            <label class="im-dropzone" data-im-drop>
                <input type="file" name="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required data-im-file>
                <span class="im-dropzone__icon"><i data-lucide="file-spreadsheet"></i></span>
                <strong><?= e(t('import.drop_title')) ?></strong>
                <span class="muted"><?= e(t('import.drop_hint')) ?></span>
                <span class="im-dropzone__name" data-im-name hidden></span>
            </label>
            <noscript><button type="submit" class="btn btn--primary"><?= e(t('import.check')) ?></button></noscript>
        </form>
        <div class="im-order">
            <span class="muted small"><?= e(t('import.order')) ?></span>
            <?php foreach ($sheets as $i => $s): ?><span class="im-chip"><b><?= e($i + 1) ?></b><?= e($s) ?></span><?php endforeach; ?>
        </div>
        <p class="muted small im-note"><i data-lucide="shield-check"></i><?= e(t('import.check_hint')) ?></p>
    </section>

    <section class="im-preview" data-im-preview hidden>
        <div class="im-verdict" data-im-verdict></div>
        <div class="im-sheets" data-im-sheets></div>
        <section class="card im-table-card">
            <div class="im-toolbar">
                <h2 data-im-sheet-title></h2>
                <div class="im-filters" data-im-filters></div>
                <input type="search" class="input im-search" placeholder="<?= e(t('import.search')) ?>" data-im-search>
            </div>
            <div class="table-wrap im-table-wrap"><table class="table im-table" data-im-table></table></div>
        </section>
        <div class="im-bar">
            <div class="im-bar__info" data-im-bar-info></div>
            <button type="button" class="btn" data-im-reset><i data-lucide="refresh-ccw"></i><?= e(t('import.change_file')) ?></button>
            <form method="post" action="<?= e(url('/settings/import/run')) ?>" data-im-run-form data-no-confirm>
                <?= csrf_field() ?>
                <button type="submit" class="btn btn--primary" data-im-run disabled><i data-lucide="database-zap"></i><?= e(t('import.run')) ?></button>
            </form>
        </div>
    </section>

    <section class="card im-done" data-im-done hidden></section>

    <div class="im-loader" data-im-loader hidden role="status" aria-live="polite">
        <div class="im-loader__box">
            <div class="im-loader__ring"><i data-lucide="file-spreadsheet"></i></div>
            <strong data-im-loader-title></strong>
            <div class="im-loader__bar"><span data-im-loader-bar></span></div>
            <ul class="im-loader__steps" data-im-loader-steps></ul>
        </div>
    </div>

    <?php if ($check !== null || $done !== null): // Repli sans JavaScript ?>
        <section class="card dr-step">
            <?php $r = $done ?? $check; ?>
            <p><strong><?= e($done !== null && $done['committed'] ? t('import.done') : ($r['ok'] ? t('import.check_ok') : t('import.check_ko', ['n' => (string) count($r['errors'])]))) ?></strong></p>
            <ul class="im-errors"><?php foreach (array_slice($r['errors'], 0, 200) as $m): ?><li><?= e($m) ?></li><?php endforeach; ?></ul>
            <?php if ($done !== null): foreach ($done['passwords'] as $p): ?><p><code class="im-code"><?= e($p['login'] . ' : ' . $p['password']) ?></code></p><?php endforeach; endif; ?>
            <?php if ($check !== null && $check['ok']): ?>
                <form method="post" action="<?= e(url('/settings/import/run')) ?>" data-no-confirm><?= csrf_field() ?><button class="btn btn--primary"><?= e(t('import.run')) ?></button></form>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</div>
