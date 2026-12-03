<?php
/**
 * Logo de l'entreprise (public/assets/img : logo.png = symbole + nom, logo-mark.png = symbole seul).
 * @var string $company  @var string|null $class  @var bool|null $compact symbole seul sur petit écran
 */
$class ??= '';
$compact ??= false;
?>
<picture>
    <?php if ($compact): ?><source media="(max-width: 520px)" srcset="<?= e(asset('img/logo-mark.png')) ?>"><?php endif; ?>
    <img class="brand-logo <?= e($class) ?>" src="<?= e(asset('img/logo.png')) ?>" alt="<?= e($company) ?>">
</picture>
