<?php
/** Données de configuration et catalogue i18n passés au JS sans script inline (CSP stricte). */
$jekConfig = [
    'base' => \App\Core\Url::basePath(),
    'locale' => \App\Core\I18n::current()->locale(),
    'currency' => currency_symbol(),
    // Monnaie des valeurs du stock : facteur depuis le dollar, symbole, décimales, rappel du taux.
    'stockCurrency' => \App\Services\StockCurrency::current()?->view(),
    'app' => $appName,
    // En-tête des exports : nom de l'entreprise.
    'company' => $company ?? $appName,
    'accent' => null,
    // Droits utiles à l'affichage (colonnes « perm » des tableaux) ; le serveur reste seul juge des données envoyées.
    'can' => ['costs' => (bool) (($currentUser ?? null)?->can('costs.view')), 'amounts' => (bool) (($currentUser ?? null)?->can('amounts.view'))],
    'assets' => [
        // Logo de l'en-tête des exports PDF.
        'logo' => asset('img/logo.png'),
        'exceljs' => asset('vendor/exceljs.min.js'),
        'pdfmake' => asset('vendor/pdfmake.min.js'),
        'vfs' => asset('vendor/vfs_fonts.js'),
    ],
];
?>
<script type="application/json" id="jek-config"><?= json_for_html($jekConfig) ?></script>
<script type="application/json" id="jek-i18n"><?= json_for_html(\App\Core\I18n::current()->jsCatalogue()) ?></script>
<script src="<?= e(asset('vendor/jquery.min.js')) ?>"></script>
<script src="<?= e(asset('vendor/dataTables.min.js')) ?>"></script>
<script src="<?= e(asset('vendor/sweetalert2.all.min.js')) ?>"></script>
<script src="<?= e(asset('vendor/lucide.min.js')) ?>"></script>
<script src="<?= e(asset('js/jek-core.js')) ?>"></script>
<script src="<?= e(asset('js/jek-tables.js')) ?>"></script>
<script src="<?= e(asset('js/jek-export.js')) ?>"></script>
<script src="<?= e(asset('js/app.js')) ?>"></script>
<script src="<?= e(asset('js/jek-command.js')) ?>"></script>
<?php foreach ($pageScripts ?? [] as $script): ?>
<script src="<?= e(asset($script)) ?>"></script>
<?php endforeach; ?>
