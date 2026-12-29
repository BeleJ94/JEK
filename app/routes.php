<?php

declare(strict_types=1);

use App\Controllers\ActivityController;
use App\Controllers\AuthController;
use App\Controllers\CustomerController;
use App\Controllers\DashboardController;
use App\Controllers\MovementController;
use App\Controllers\ProductController;
use App\Controllers\ReportController;
use App\Controllers\ReservationController;
use App\Controllers\SearchController;
use App\Controllers\SettingsController;
use App\Controllers\SupplierController;
use App\Controllers\UserController;
use App\Core\Router;

/*
 * Toutes les routes exigent une session, sauf mention 'auth' => false.
 * 'permission' : droit exigé (défini dans App\Domain\Role), vérifié avant le contrôleur.
 */
return static function (Router $r): void {
    $r->get('/login', [AuthController::class, 'showLogin'], ['auth' => false]);
    $r->post('/login', [AuthController::class, 'login'], ['auth' => false]);
    $r->post('/logout', [AuthController::class, 'logout']);
    $r->post('/locale', [AuthController::class, 'switchLocale'], ['auth' => false]);
    $r->post('/currency', [\App\Controllers\RateController::class, 'select'], ['permission' => 'amounts.view']);
    $r->post('/site', [AuthController::class, 'switchSite']);
    $r->get('/account/password', [\App\Controllers\PasswordController::class, 'edit']);
    $r->post('/account/password', [\App\Controllers\PasswordController::class, 'update']);

    $r->get('/', [DashboardController::class, 'index'], ['permission' => 'dashboard.view']);
    $r->get('/notifications', [DashboardController::class, 'notifications'], ['permission' => 'dashboard.view']);
    $r->get('/search', [SearchController::class, 'index'], ['permission' => 'dashboard.view']);

    // Articles et stock
    $view = ['permission' => 'stock.view'];
    $manage = ['permission' => 'products.manage'];
    $r->get('/products', [ProductController::class, 'index'], $view);
    $r->get('/products/data', [ProductController::class, 'data'], $view);
    $r->get('/products/demand', [ProductController::class, 'demand'], $view);
    $r->get('/products/{id}/summary', [ProductController::class, 'summary'], $view);
    $r->get('/products/create', [ProductController::class, 'create'], $manage);
    $r->post('/products', [ProductController::class, 'store'], $manage);
    $r->get('/products/{id}', [ProductController::class, 'show'], $view);
    $r->get('/products/{id}/edit', [ProductController::class, 'edit'], $manage);
    $r->post('/products/{id}', [ProductController::class, 'update'], $manage);
    $r->post('/products/{id}/status', [ProductController::class, 'status'], $manage);
    $r->post('/products/{id}/delete', [ProductController::class, 'destroy'], $manage);

    // Mouvements : l'ajustement d'inventaire exige en plus stock.adjust (vérifié par type dans le service).
    $r->get('/movements', [MovementController::class, 'index'], $view);
    $r->get('/movements/data', [MovementController::class, 'data'], $view);
    $r->get('/movements/create', [MovementController::class, 'create'], ['permission' => 'stock.move']);
    $r->post('/movements', [MovementController::class, 'store'], ['permission' => 'stock.move']);
    // Sorties hors vente : demandées par le dépôt (formulaire de mouvement), décidées par la Direction
    $r->get('/exits', [\App\Controllers\ExitRequestController::class, 'index'], $view);
    $r->post('/exits/{id}/approve', [\App\Controllers\ExitRequestController::class, 'approve'], ['permission' => 'exits.approve']);
    $r->post('/exits/{id}/refuse', [\App\Controllers\ExitRequestController::class, 'refuse'], ['permission' => 'exits.approve']);
    $r->post('/exits/{id}/cancel', [\App\Controllers\ExitRequestController::class, 'cancel'], ['permission' => 'stock.move']);
    // Transferts entre sites : créés par le formulaire de mouvement ; réception ou annulation sur la fiche du bon
    $r->get('/transfers', [\App\Controllers\TransferController::class, 'index'], $view);
    $r->get('/transfers/data', [\App\Controllers\TransferController::class, 'data'], $view);
    $r->get('/transfers/{id}', [\App\Controllers\TransferController::class, 'show'], $view);
    $r->post('/transfers/{id}/receive', [\App\Controllers\TransferController::class, 'receive'], ['permission' => 'stock.move']);
    $r->post('/transfers/{id}/cancel', [\App\Controllers\TransferController::class, 'cancel'], ['permission' => 'stock.move']);
    $purchases = ['permission' => 'purchases.view'];
    $r->get('/purchases', [\App\Controllers\PurchaseController::class, 'index'], $purchases);
    $r->get('/purchases/data', [\App\Controllers\PurchaseController::class, 'data'], $purchases);
    $r->get('/purchases/create', [\App\Controllers\PurchaseController::class, 'create'], ['permission' => 'purchases.manage']);
    $r->post('/purchases', [\App\Controllers\PurchaseController::class, 'store'], ['permission' => 'purchases.manage']);
    $r->get('/purchases/{id}', [\App\Controllers\PurchaseController::class, 'show'], $purchases);
    $r->post('/purchases/{id}/receive', [\App\Controllers\PurchaseController::class, 'receive'], ['permission' => 'stock.move']);
    $r->post('/purchases/{id}/pay', [\App\Controllers\PurchaseController::class, 'pay'], ['permission' => 'treasury.manage']);
    $r->post('/purchases/{id}/close', [\App\Controllers\PurchaseController::class, 'close'], ['permission' => 'purchases.manage']);

    // Bons de stock : créés avec les mouvements saisis ; justificatif déposé ensuite
    $r->get('/vouchers', [\App\Controllers\VoucherController::class, 'index'], $view);
    $r->get('/vouchers/data', [\App\Controllers\VoucherController::class, 'data'], $view);
    $r->get('/vouchers/{id}', [\App\Controllers\VoucherController::class, 'show'], $view);
    $r->get('/vouchers/{id}/signed', [\App\Controllers\VoucherController::class, 'signed'], $view);
    $r->get('/vouchers/{id}/lines', [\App\Controllers\VoucherController::class, 'lines'], $view);
    $r->post('/vouchers/{id}/sign', [\App\Controllers\VoucherController::class, 'sign'], ['permission' => 'stock.move']);

    $suppliers = ['permission' => 'suppliers.manage'];
    $r->get('/suppliers', [SupplierController::class, 'index'], $suppliers);
    $r->get('/suppliers/data', [SupplierController::class, 'data'], $suppliers);
    $r->get('/suppliers/create', [SupplierController::class, 'create'], $suppliers);
    $r->post('/suppliers', [SupplierController::class, 'store'], $suppliers);
    $r->get('/suppliers/{id}/edit', [SupplierController::class, 'edit'], $suppliers);
    $r->post('/suppliers/{id}', [SupplierController::class, 'update'], $suppliers);

    $customers = ['permission' => 'customers.manage'];
    $r->get('/customers', [CustomerController::class, 'index'], ['permission' => 'customers.view']);
    $r->get('/customers/data', [CustomerController::class, 'data'], ['permission' => 'customers.view']);
    $r->get('/customers/create', [CustomerController::class, 'create'], $customers);
    $r->post('/customers', [CustomerController::class, 'store'], $customers);
    $r->get('/customers/{id}/edit', [CustomerController::class, 'edit'], $customers);
    $r->get('/customers/{id}', [CustomerController::class, 'show'], ['permission' => 'customers.view']);
    $r->post('/customers/{id}', [CustomerController::class, 'update'], $customers);

    // Réservations des clients : la marchandise est retenue, puis livrée (sortie de stock) ou libérée (annulation).
    $reserve = ['permission' => 'reservations.manage'];
    $r->get('/reservations', [ReservationController::class, 'index'], ['permission' => 'reservations.view']);
    $r->get('/reservations/data', [ReservationController::class, 'data'], ['permission' => 'reservations.view']);
    $r->get('/reservations/lines', [ReservationController::class, 'lines'], ['permission' => 'reservations.view']);
    $r->get('/reservations/create', [ReservationController::class, 'create'], $reserve);
    $r->post('/reservations', [ReservationController::class, 'store'], $reserve);
    $r->get('/reservations/{id}', [ReservationController::class, 'show'], ['permission' => 'reservations.view']);
    $r->post('/reservations/{id}/pay', [ReservationController::class, 'pay'], ['permission' => 'payments.manage']);
    $r->post('/reservations/{id}/deliver', [ReservationController::class, 'deliver'], ['permission' => 'deliveries.manage']);
    $r->post('/reservations/{id}/credit', [ReservationController::class, 'credit'], ['permission' => 'credit.approve']);
    $r->post('/reservations/{id}/cancel', [ReservationController::class, 'cancel'], $reserve);
    $r->post('/reservations/{id}/invoice', [ReservationController::class, 'invoice'], ['permission' => 'invoices.manage']);
    $r->post('/reservations/{id}/return', [ReservationController::class, 'returnGoods'], ['permission' => 'deliveries.manage']);

    // Retours clients constatés par le dépôt : accord de l'avoir par le Financier ou la Direction
    $r->get('/returns', [\App\Controllers\ReturnRequestController::class, 'index'], ['permission' => 'returns.approve']);
    $r->post('/returns/{id}/approve', [\App\Controllers\ReturnRequestController::class, 'approve'], ['permission' => 'returns.approve']);
    $r->post('/returns/{id}/refuse', [\App\Controllers\ReturnRequestController::class, 'refuse'], ['permission' => 'returns.approve']);
    $r->post('/returns/{id}/cancel', [\App\Controllers\ReturnRequestController::class, 'cancel'], ['permission' => 'deliveries.manage']);

    // Factures clients : créées depuis une réservation, encaissées par ses paiements
    $r->get('/invoices', [\App\Controllers\InvoiceController::class, 'index'], ['permission' => 'invoices.view']);
    $r->get('/invoices/data', [\App\Controllers\InvoiceController::class, 'data'], ['permission' => 'invoices.view']);
    $r->get('/invoices/{id}', [\App\Controllers\InvoiceController::class, 'show'], ['permission' => 'invoices.view']);
    $r->post('/invoices/{id}', [\App\Controllers\InvoiceController::class, 'update'], ['permission' => 'invoices.manage']);
    $r->post('/invoices/{id}/collect', [\App\Controllers\InvoiceController::class, 'collect'], ['permission' => 'invoices.manage']);
    $r->post('/invoices/{id}/collect-pay', [\App\Controllers\InvoiceController::class, 'collectPay'], ['permission' => 'payments.manage']);

    // Livraisons : bons de livraison (créés en livrant une réservation) et bon signé par le client
    $r->get('/deliveries', [\App\Controllers\DeliveryController::class, 'index'], ['permission' => 'deliveries.view']);
    $r->get('/deliveries/data', [\App\Controllers\DeliveryController::class, 'data'], ['permission' => 'deliveries.view']);
    $r->get('/deliveries/pending', [\App\Controllers\DeliveryController::class, 'pending'], ['permission' => 'deliveries.view']);
    $r->get('/deliveries/{id}', [\App\Controllers\DeliveryController::class, 'show'], ['permission' => 'reservations.view']);
    $r->get('/deliveries/{id}/signed', [\App\Controllers\DeliveryController::class, 'signed'], ['permission' => 'reservations.view']);
    $r->post('/deliveries/{id}/sign', [\App\Controllers\DeliveryController::class, 'sign'], ['permission' => 'deliveries.manage']);

    // Rapports : good, bad, supply, movements, reservations (ReportController::REPORTS)
    $r->get('/reports/{report}', [ReportController::class, 'show'], ['permission' => 'reports.view']);
    $r->get('/reports/{report}/data', [ReportController::class, 'data'], ['permission' => 'reports.view']);

    // Paramètres : catégories et dépôts
    $settings = ['permission' => 'settings.manage'];
    $r->get('/settings', [SettingsController::class, 'index'], $settings);
    $r->get('/settings/sites', [SettingsController::class, 'sites'], $settings);
    $r->get('/settings/warehouses', [SettingsController::class, 'warehouses'], $settings);
    $r->get('/settings/categories', [SettingsController::class, 'categories'], $settings);
    $r->get('/settings/accounts', [SettingsController::class, 'accounts'], ['permission' => 'treasury.accounts']);
    $r->get('/settings/rates', [\App\Controllers\RateController::class, 'index'], ['permission' => 'rates.manage']);
    $r->post('/settings/rates', [\App\Controllers\RateController::class, 'save'], ['permission' => 'rates.manage']);
    $r->get('/settings/printing', [\App\Controllers\PrintController::class, 'index'], $settings);
    $r->post('/settings/printing', [\App\Controllers\PrintController::class, 'save'], $settings);
    $r->get('/settings/import', [\App\Controllers\ImportController::class, 'index'], ['permission' => 'data.import']);
    $r->get('/settings/import/template', [\App\Controllers\ImportController::class, 'download'], ['permission' => 'data.import']);
    $r->post('/settings/import', [\App\Controllers\ImportController::class, 'check'], ['permission' => 'data.import']);
    $r->post('/settings/import/run', [\App\Controllers\ImportController::class, 'run'], ['permission' => 'data.import']);
    $r->get('/settings/reset', [\App\Controllers\DataResetController::class, 'index'], ['permission' => 'data.reset']);
    $r->post('/settings/reset', [\App\Controllers\DataResetController::class, 'run'], ['permission' => 'data.reset']);
    $r->get('/settings/reset/backup/{name}', [\App\Controllers\DataResetController::class, 'backup'], ['permission' => 'data.reset']);
    $r->post('/settings/categories', [SettingsController::class, 'categorySave'], $settings);
    $r->post('/settings/categories/{id}', [SettingsController::class, 'categorySave'], $settings);
    $r->post('/settings/sites', [SettingsController::class, 'siteSave'], $settings);
    $r->post('/settings/sites/{id}', [SettingsController::class, 'siteSave'], $settings);
    $r->post('/settings/numbering', [SettingsController::class, 'numberingSave'], $settings);
    $r->post('/settings/warehouses', [SettingsController::class, 'warehouseSave'], $settings);
    $r->post('/settings/warehouses/{id}', [SettingsController::class, 'warehouseSave'], $settings);

    $r->get('/users', [UserController::class, 'index'], ['permission' => 'users.manage']);
    $r->get('/users/data', [UserController::class, 'data'], ['permission' => 'users.manage']);
    $r->get('/users/create', [UserController::class, 'create'], ['permission' => 'users.manage']);
    $r->post('/users', [UserController::class, 'store'], ['permission' => 'users.manage']);
    $r->get('/users/{id}/edit', [UserController::class, 'edit'], ['permission' => 'users.manage']);
    $r->post('/users/{id}', [UserController::class, 'update'], ['permission' => 'users.manage']);

    // Trésorerie : soldes, journal, recettes, dépenses, virements, clôtures de caisse, comptes, rapports.
    $tview = ['permission' => 'treasury.view'];
    $tmanage = ['permission' => 'treasury.manage'];
    $r->get('/treasury', [\App\Controllers\TreasuryController::class, 'index'], $tview);
    $r->get('/treasury/journal', [\App\Controllers\TreasuryController::class, 'journal'], $tview);
    $r->get('/treasury/position', [\App\Controllers\TreasuryController::class, 'position'], $tview);
    $r->get('/treasury/sites', [\App\Controllers\TreasuryController::class, 'sites'], $tview);
    $r->get('/treasury/planned', [\App\Controllers\TreasuryController::class, 'planned'], $tview);
    $r->post('/treasury/planned', [\App\Controllers\TreasuryController::class, 'plan'], $tmanage);
    $r->post('/treasury/planned/{id}/settle', [\App\Controllers\TreasuryController::class, 'settle'], $tmanage);
    $r->post('/treasury/planned/{id}/delete', [\App\Controllers\TreasuryController::class, 'unplan'], $tmanage);
    $r->get('/treasury/day', [\App\Controllers\TreasuryController::class, 'day'], $tview);
    $r->get('/treasury/data', [\App\Controllers\TreasuryController::class, 'data'], $tview);
    $r->get('/treasury/create', [\App\Controllers\TreasuryController::class, 'create'], $tmanage);
    $r->post('/treasury', [\App\Controllers\TreasuryController::class, 'store'], $tmanage);
    $r->get('/treasury/movements/{id}', [\App\Controllers\TreasuryController::class, 'show'], $tview);
    $r->get('/treasury/movements/{id}/proof', [\App\Controllers\TreasuryController::class, 'proof'], $tview);
    $r->post('/treasury/movements/{id}/proof', [\App\Controllers\TreasuryController::class, 'attachProof'], $tmanage);
    $r->get('/treasury/closings', [\App\Controllers\TreasuryController::class, 'closings'], $tview);
    $r->get('/treasury/closings/data', [\App\Controllers\TreasuryController::class, 'closingsData'], $tview);
    $r->get('/treasury/daybook', [\App\Controllers\TreasuryController::class, 'dayBook'], $tview);
    $r->post('/treasury/closings', [\App\Controllers\TreasuryController::class, 'close'], $tmanage);
    $r->get('/treasury/reports', [\App\Controllers\TreasuryController::class, 'reports'], $tview);
    $r->get('/treasury/accounts', [\App\Controllers\TreasuryController::class, 'accounts'], $tview);
    $r->get('/treasury/accounts/data', [\App\Controllers\TreasuryController::class, 'accountsData'], $tview);
    $r->get('/treasury/accounts/{id}', [\App\Controllers\TreasuryController::class, 'account'], $tview);
    $r->post('/treasury/accounts', [\App\Controllers\TreasuryController::class, 'storeAccount'], ['permission' => 'treasury.accounts']);
    $r->post('/treasury/accounts/{id}', [\App\Controllers\TreasuryController::class, 'updateAccount'], ['permission' => 'treasury.accounts']);

    // Audit des mouvements : contrôles, piste d'audit et fiche de contrôle (lecture seule).
    $audit = ['permission' => 'audit.view'];
    $r->get('/audit', [\App\Controllers\AuditController::class, 'index'], $audit);
    $r->get('/audit/summary', [\App\Controllers\AuditController::class, 'summary'], $audit);
    $r->get('/audit/data', [\App\Controllers\AuditController::class, 'data'], $audit);
    $r->get('/audit/movements/{id}', [\App\Controllers\AuditController::class, 'movement'], $audit);

    $r->get('/activity', [ActivityController::class, 'index'], ['permission' => 'activity.view']);
    $r->get('/activity/data', [ActivityController::class, 'data'], ['permission' => 'activity.view']);
    $r->get('/activity/summary', [ActivityController::class, 'summary'], ['permission' => 'activity.view']);
};
