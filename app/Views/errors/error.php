<?php /** @var int $status  @var string $message  @var string|null $debug  @var string $appName */ ?>
<div class="auth__card">
    <div class="auth__brand"><?= $view->partial('partials/logo', ['company' => $company ?? $appName]) ?></div>
    <h1><?= e((string) $status) ?></h1>
    <p><?= e($message) ?></p>
    <a class="btn btn--primary" href="<?= e(url('/')) ?>"><?= e(t('common.home')) ?></a>
    <?php if (!empty($debug)): ?>
        <pre class="debug-trace"><?= e($debug) ?></pre>
    <?php endif; ?>
</div>
