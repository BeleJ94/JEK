<?php
/**
 * Administration → Réinitialisation des données. 1) cocher les blocs (le JS coche ceux qu'ils entraînent),
 * 2) relire le récapitulatif, 3) confirmer par le mot de passe et le mot de confirmation. Le serveur recalcule tout.
 *
 * @var array<string, int> $counts  @var list<string> $selected  @var array<string, string|list<string>> $errors
 * @var array{blocks: list<string>, deleted: array<string, int>, backup: ?string}|null $result
 */
use App\Services\DataResetService as R;

$view->share('pageScripts', ['js/data-reset.js']);
$icons = ['stock' => 'boxes', 'sales' => 'shopping-cart', 'purchases' => 'clipboard-list', 'transfers' => 'arrow-left-right', 'treasury' => 'wallet',
    'activity' => 'history', 'products' => 'package', 'categories' => 'tags', 'customers' => 'contact', 'suppliers' => 'truck', 'accounts' => 'landmark', 'sites' => 'map-pin', 'users' => 'users'];
$err = static fn (string $f): string => isset($errors[$f]) ? '<span class="error">' . e(implode(' ', (array) $errors[$f])) . '</span>' : '';
$card = static function (string $b) use ($counts, $selected, $icons): string {
    return '<label class="dr-card" data-dr-card="' . e($b) . '">'
        . '<input type="checkbox" name="blocks[]" value="' . e($b) . '"' . (in_array($b, $selected, true) ? ' checked' : '') . ' data-dr-block>'
        . '<span class="dr-card__icon"><i data-lucide="' . e($icons[$b]) . '"></i></span>'
        . '<span class="dr-card__text"><strong>' . e(R::label($b)) . '</strong><small>' . e(R::hint($b)) . '</small>'
        . '<em class="dr-card__auto" hidden>' . e(t('reset.auto')) . '</em></span>'
        . '<span class="dr-card__count">' . e(number_format($counts[$b], 0, ',', ' ')) . '</span></label>';
};
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="rotate-ccw"></i></span>
        <div><h1><?= e($title) ?></h1><div class="page-title__meta"><span><?= e(t('reset.intro')) ?></span></div></div>
    </div>
</div>

<?php if ($result !== null): ?>
<section class="card dr-done" role="status">
    <div class="dr-done__head"><i data-lucide="check-circle-2"></i><div><strong><?= e(t('reset.done')) ?></strong>
        <p class="muted"><?= e(t('reset.done_hint')) ?></p></div></div>
    <ul class="dr-done__list">
        <?php foreach ($result['deleted'] as $b => $n): ?>
            <li><span><?= e(R::label($b)) ?></span><strong><?= e(t('reset.deleted_n', ['n' => number_format($n, 0, ',', ' ')])) ?></strong></li>
        <?php endforeach; ?>
    </ul>
    <?php if ($result['backup'] !== null): ?>
        <a class="btn btn--ghost" href="<?= e(url('/settings/reset/backup/' . basename($result['backup'], '.sql.gz'))) ?>"><i data-lucide="download"></i><?= e(t('reset.download_backup')) ?></a>
    <?php endif; ?>
</section>
<?php endif; ?>

<div class="alert alert--warning dr-warn"><i data-lucide="alert-triangle"></i><div><?= e(t('reset.warning')) ?></div></div>

<form method="post" action="<?= e(url('/settings/reset')) ?>" class="dr" data-dr data-no-confirm
      data-t-word="<?= e(t('reset.confirm_word')) ?>" data-requires="<?= e(json_encode(R::REQUIRES)) ?>">
    <?= csrf_field() ?>
    <?= $err('backup') ?>
    <section class="card dr-step">
        <h2><span class="dr-num">1</span><?= e(t('reset.step_choose')) ?></h2>
        <?= $err('blocks') ?>
        <div class="dr-actions">
            <button type="button" class="btn btn--ghost btn--sm" data-dr-all="transactions"><?= e(t('reset.all_transactions')) ?></button>
            <button type="button" class="btn btn--ghost btn--sm" data-dr-all="everything"><?= e(t('reset.all_everything')) ?></button>
            <button type="button" class="btn btn--ghost btn--sm" data-dr-all="none"><?= e(t('reset.none')) ?></button>
        </div>
        <h3 class="dr-group"><?= e(t('reset.group_transactions')) ?></h3>
        <div class="dr-grid" data-dr-group="transactions"><?php foreach (R::TRANSACTIONS as $b) { echo $card($b); } ?></div>
        <h3 class="dr-group"><?= e(t('reset.group_references')) ?></h3>
        <div class="dr-grid" data-dr-group="references"><?php foreach (R::REFERENCES as $b) { echo $card($b); } ?></div>
        <p class="muted small dr-kept"><i data-lucide="shield-check"></i><?= e(t('reset.kept')) ?></p>
    </section>

    <section class="card dr-step">
        <h2><span class="dr-num">2</span><?= e(t('reset.step_summary')) ?></h2>
        <p class="muted" data-dr-empty><?= e(t('reset.summary_empty')) ?></p>
        <ul class="dr-summary" data-dr-summary></ul>
        <p class="muted small dr-note" data-dr-note hidden><?= e(t('reset.auto_note')) ?></p>
    </section>

    <section class="card dr-step">
        <h2><span class="dr-num">3</span><?= e(t('reset.step_confirm')) ?></h2>
        <div class="dr-confirm">
            <div class="field">
                <label for="dr-password"><?= e(t('reset.password')) ?></label>
                <input id="dr-password" class="input" type="password" name="password" autocomplete="current-password" required>
                <?= $err('password') ?>
            </div>
            <div class="field">
                <label for="dr-confirm"><?= e(t('reset.type_word', ['word' => t('reset.confirm_word')])) ?></label>
                <input id="dr-confirm" class="input" type="text" name="confirm" autocomplete="off" spellcheck="false" placeholder="<?= e(t('reset.confirm_word')) ?>" required data-dr-word>
                <?= $err('confirm') ?>
            </div>
            <button type="submit" class="btn btn--danger dr-go" disabled data-dr-go><i data-lucide="trash-2"></i><?= e(t('reset.submit')) ?></button>
        </div>
        <p class="muted small"><i data-lucide="database-backup"></i> <?= e(t('reset.backup_note')) ?></p>
    </section>
</form>
