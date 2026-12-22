<?php
/**
 * Administration → Import des référentiels. 1) modèle Excel, 2) dépôt et vérification à blanc, 3) import.
 *
 * @var list<string> $sheets  @var string|null $error
 * @var array{ok: bool, errors: list<string>, stats: array<string, array{created: int, updated: int, skipped: int}>, name: string}|null $check
 * @var array{ok: bool, committed: bool, errors: list<string>, stats: array, passwords: list<array{login: string, name: string, password: string}>, name: string}|null $done
 */
$statsTable = static function (array $stats): string {
    $html = '<table class="table im-stats"><thead><tr><th>' . e(t('import.sheet')) . '</th><th class="num">' . e(t('import.created')) . '</th><th class="num">'
        . e(t('import.updated')) . '</th><th class="num">' . e(t('import.skipped')) . '</th></tr></thead><tbody>';
    foreach ($stats as $sheet => $s) {
        if ($s['created'] + $s['updated'] + $s['skipped'] === 0) {
            continue;
        }
        $html .= '<tr><td>' . e($sheet) . '</td><td class="num">' . e($s['created']) . '</td><td class="num">' . e($s['updated']) . '</td><td class="num">' . e($s['skipped'] ?: '—') . '</td></tr>';
    }

    return $html . '</tbody></table>';
};
$view->share('pageScripts', ['js/import.js']);
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="file-up"></i></span>
        <div><h1><?= e($title) ?></h1><div class="page-title__meta"><span><?= e(t('import.intro')) ?></span></div></div>
    </div>
</div>

<?php if ($error !== null): ?>
    <div class="alert alert--error" role="alert"><i data-lucide="alert-triangle"></i><div><?= e($error) ?></div></div>
<?php endif; ?>

<?php if ($done !== null && $done['committed']): ?>
<section class="card dr-done im-done" role="status">
    <div class="dr-done__head"><i data-lucide="check-circle-2"></i><div><strong><?= e(t('import.done')) ?></strong>
        <p class="muted"><?= e($done['name']) ?></p></div></div>
    <?= $statsTable($done['stats']) ?>
    <?php if ($done['passwords'] !== []): ?>
        <h3 class="im-sub"><i data-lucide="key-round"></i><?= e(t('import.passwords')) ?></h3>
        <p class="muted small"><?= e(t('import.passwords_hint')) ?></p>
        <table class="table im-pass">
            <thead><tr><th><?= e(t('import.login')) ?></th><th><?= e(t('import.full_name')) ?></th><th><?= e(t('import.temp_password')) ?></th></tr></thead>
            <tbody>
            <?php foreach ($done['passwords'] as $p): ?>
                <tr><td><strong><?= e($p['login']) ?></strong></td><td><?= e($p['name']) ?></td><td><code class="im-code"><?= e($p['password']) ?></code></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>
<?php endif; ?>

<section class="card dr-step">
    <h2><span class="dr-num">1</span><?= e(t('import.step_template')) ?></h2>
    <p class="muted"><?= e(t('import.template_hint')) ?></p>
    <div class="im-order">
        <?php foreach ($sheets as $i => $s): ?><span class="im-chip"><b><?= e($i + 1) ?></b><?= e($s) ?></span><?php endforeach; ?>
    </div>
    <a class="btn btn--primary im-btn" href="<?= e(url('/settings/import/template')) ?>"><i data-lucide="download"></i><?= e(t('import.download_template')) ?></a>
</section>

<section class="card dr-step">
    <h2><span class="dr-num">2</span><?= e(t('import.step_check')) ?></h2>
    <form method="post" action="<?= e(url('/settings/import')) ?>" enctype="multipart/form-data" class="im-upload" data-no-confirm>
        <?= csrf_field() ?>
        <label class="rs-drop im-drop">
            <i data-lucide="file-spreadsheet"></i>
            <span data-im-name><?= e(t('import.choose_file')) ?></span>
            <input type="file" name="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required>
        </label>
        <button type="submit" class="btn btn--primary"><i data-lucide="search-check"></i><?= e(t('import.check')) ?></button>
    </form>
    <p class="muted small"><?= e(t('import.check_hint')) ?></p>

    <?php if ($check !== null): ?>
        <div class="im-result <?= $check['ok'] ? 'is-ok' : 'is-ko' ?>">
            <p class="im-result__title"><i data-lucide="<?= $check['ok'] ? 'check-circle-2' : 'x-circle' ?>"></i>
                <strong><?= e($check['ok'] ? t('import.check_ok') : t('import.check_ko', ['n' => (string) count($check['errors'])])) ?></strong>
                <span class="muted"><?= e($check['name']) ?></span></p>
            <?= $statsTable($check['stats']) ?>
            <?php if (!$check['ok']): ?>
                <ul class="im-errors">
                    <?php foreach (array_slice($check['errors'], 0, 200) as $m): ?><li><?= e($m) ?></li><?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</section>

<?php if ($check !== null && $check['ok']): ?>
<section class="card dr-step">
    <h2><span class="dr-num">3</span><?= e(t('import.step_run')) ?></h2>
    <p class="muted"><?= e(t('import.run_hint')) ?></p>
    <form method="post" action="<?= e(url('/settings/import/run')) ?>" data-no-confirm>
        <?= csrf_field() ?>
        <button type="submit" class="btn btn--primary"><i data-lucide="database-zap"></i><?= e(t('import.run')) ?></button>
    </form>
</section>
<?php endif; ?>
