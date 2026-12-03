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

    $r->get('/', [DashboardController::class, 'index'], ['permission' => 'dashboard.view']);
    $r->get('/notifications', [DashboardController::class, 'notifications'], ['permission' => 'dashboard.view']);
    $r->get('/search', [SearchController::class, 'index'], ['permission' => 'dashboard.view']);

    // Articles et stock
    $view = ['permission' => 'stock.view'];
    $manage = ['permission' => 'products.manage'];
    $r->get('/products', [ProductController::class, 'index'], $view);
    $r->get('/products/data', [ProductController::class, 'data'], $view);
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
    // Bons de stock : créés avec les mouvements saisis ; justificatif déposé ensuite
    $r->get('/vouchers', [\App\Controllers\VoucherController::class, 'index'], $view);
    $r->get('/vouchers/data', [\App\Controllers\VoucherController::class, 'data'], $view);
    $r->get('/vouchers/{id}', [\App\Controllers\VoucherController::class, 'show'], $view);
    $r->get('/vouchers/{id}/signed', [\App\Controllers\VoucherController::class, 'signed'], $view);
    $r->post('/vouchers/{id}/sign', [\App\Controllers\VoucherController::class, 'sign'], ['permission' => 'stock.move']);

    $suppliers = ['permission' => 'suppliers.manage'];
    $r->get('/suppliers', [SupplierController::class, 'index'], $suppliers);
    $r->get('/suppliers/data', [SupplierController::class, 'data'], $suppliers);
    $r->get('/suppliers/create', [SupplierController::class, 'create'], $suppliers);
    $r->post('/suppliers', [SupplierController::class, 'store'], $suppliers);
    $r->get('/suppliers/{id}/edit', [SupplierController::class, 'edit'], $suppliers);
    $r->post('/suppliers/{id}', [SupplierController::class, 'update'], $suppliers);

    $customers = ['permission' => 'customers.manage'];
    $r->get('/customers', [CustomerController::class, 'index'], $customers);
    $r->get('/customers/data', [CustomerController::class, 'data'], $customers);
    $r->get('/customers/create', [CustomerController::class, 'create'], $customers);
    $r->post('/customers', [CustomerController::class, 'store'], $customers);
    $r->get('/customers/{id}/edit', [CustomerController::class, 'edit'], $customers);
    $r->get('/customers/{id}', [CustomerController::class, 'show'], $customers);
    $r->post('/customers/{id}', [CustomerController::class, 'update'], $customers);

    // Réservations des clients : la marchandise est retenue, puis livrée (sortie de stock) ou libérée (annulation).
    $reserve = ['permission' => 'reservations.manage'];
    $r->get('/reservations', [ReservationController::class, 'index'], ['permission' => 'reservations.view']);
    $r->get('/reservations/data', [ReservationController::class, 'data'], ['permission' => 'reservations.view']);
    $r->get('/reservations/lines', [ReservationController::class, 'lines'], ['permission' => 'reservations.view']);
    $r->get('/reservations/create', [ReservationController::class, 'create'], $reserve);
    $r->post('/reservations', [ReservationController::class, 'store'], $reserve);
    $r->get('/reservations/{id}', [ReservationController::class, 'show'], ['permission' => 'reservations.view']);
    $r->post('/reservations/{id}/pay', [ReservationController::class, 'pay'], $reserve);
    $r->post('/reservations/{id}/deliver', [ReservationController::class, 'deliver'], $reserve);
    $r->post('/reservations/{id}/cancel', [ReservationController::class, 'cancel'], $reserve);
    $r->post('/reservations/{id}/invoice', [ReservationController::class, 'invoice'], $reserve);
    $r->post('/reservations/{id}/return', [ReservationController::class, 'returnGoods'], $reserve);

    // Factures clients : créées depuis une réservation, encaissées par ses paiements
    $r->get('/invoices', [\App\Controllers\InvoiceController::class, 'index'], ['permission' => 'reservations.view']);
    $r->get('/invoices/data', [\App\Controllers\InvoiceController::class, 'data'], ['permission' => 'reservations.view']);
    $r->get('/invoices/{id}', [\App\Controllers\InvoiceController::class, 'show'], ['permission' => 'reservations.view']);
    $r->post('/invoices/{id}', [\App\Controllers\InvoiceController::class, 'update'], $reserve);

    // Livraisons : bons de livraison (créés en livrant une réservation) et bon signé par le client
    $r->get('/deliveries', [\App\Controllers\DeliveryController::class, 'index'], ['permission' => 'reservations.view']);
    $r->get('/deliveries/data', [\App\Controllers\DeliveryController::class, 'data'], ['permission' => 'reservations.view']);
    $r->get('/deliveries/{id}', [\App\Controllers\DeliveryController::class, 'show'], ['permission' => 'reservations.view']);
    $r->get('/deliveries/{id}/signed', [\App\Controllers\DeliveryController::class, 'signed'], ['permission' => 'reservations.view']);
    $r->post('/deliveries/{id}/sign', [\App\Controllers\DeliveryController::class, 'sign'], $reserve);

    // Rapports : good, bad, supply, movements, reservations (ReportController::REPORTS)
    $r->get('/reports/{report}', [ReportController::class, 'show'], ['permission' => 'reports.view']);
    $r->get('/reports/{report}/data', [ReportController::class, 'data'], ['permission' => 'reports.view']);

    // Paramètres : catégories et dépôts
    $settings = ['permission' => 'settings.manage'];
    $r->get('/settings', [SettingsController::class, 'index'], $settings);
    $r->post('/settings/categories', [SettingsController::class, 'categorySave'], $settings);
    $r->post('/settings/categories/{id}', [SettingsController::class, 'categorySave'], $settings);
    $r->post('/settings/warehouses', [SettingsController::class, 'warehouseSave'], $settings);
    $r->post('/settings/warehouses/{id}', [SettingsController::class, 'warehouseSave'], $settings);

    $r->get('/users', [UserController::class, 'index'], ['permission' => 'users.manage']);
    $r->get('/users/data', [UserController::class, 'data'], ['permission' => 'users.manage']);
    $r->get('/users/create', [UserController::class, 'create'], ['permission' => 'users.manage']);
    $r->post('/users', [UserController::class, 'store'], ['permission' => 'users.manage']);
    $r->get('/users/{id}/edit', [UserController::class, 'edit'], ['permission' => 'users.manage']);
    $r->post('/users/{id}', [UserController::class, 'update'], ['permission' => 'users.manage']);

    $r->get('/activity', [ActivityController::class, 'index'], ['permission' => 'activity.view']);
    $r->get('/activity/data', [ActivityController::class, 'data'], ['permission' => 'activity.view']);
    $r->get('/activity/summary', [ActivityController::class, 'summary'], ['permission' => 'activity.view']);
};
