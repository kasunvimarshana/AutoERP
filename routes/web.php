<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

use Illuminate\Support\Facades\Route;
use Modules\Invoice\Constants\InvoicePermission;
use Modules\Invoice\Http\Controllers\InvoiceController;
use Modules\Purchase\Http\Controllers\PurchaseOrderController;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/login', function () {
    return view('welcome');
})->name('login');

$__printMiddleware = [
    'auth:'.(string) config('module-auth.protected_route_guard', 'auth-api'),
    (string) config('core.current_user.middleware_alias', 'current.user'),
    (string) config('core.current_tenant.middleware_alias', 'current.tenant'),
    (string) config('core.current_organization_unit.middleware_alias', 'current.organization-unit').':required',
    'tenant.feature:invoice',
    (string) config('user.tenant.permission_middleware_alias', 'tenant.permission').':'.InvoicePermission::VIEW,
];

Route::middleware($__printMiddleware)->group(function () {
    Route::get('/invoice/print/{invoice}', [InvoiceController::class, 'printView'])->name('invoice.print');
    Route::get('/invoice/pdf/{invoice}', [InvoiceController::class, 'pdf'])->name('invoice.pdf');
    Route::get('/invoices/{invoice}/print', [InvoiceController::class, 'printView'])->name('invoices.print');
    Route::get('/invoices/{invoice}/pdf', [InvoiceController::class, 'pdf'])->name('invoices.pdf');
});

Route::get('/signed/invoices/{invoice}/print/{tenant}', [InvoiceController::class, 'publicPrint'])
    ->name('invoices.public.print')
    ->middleware('signed');

Route::get('/signed/invoices/{invoice}/pdf/{tenant}', [InvoiceController::class, 'publicPdf'])
    ->name('invoices.public.pdf')
    ->middleware('signed');
Route::get('/shared/invoices/{invoice}/pdf/{tenant}', [InvoiceController::class, 'publicSharedPdf'])
    ->name('invoices.public.shared-pdf')
    ->middleware('signed');

Route::get('/shared/purchase-orders/{order}/pdf/{tenant}', [PurchaseOrderController::class, 'publicSharedPdf'])
    ->name('purchase-orders.public.shared-pdf')
    ->middleware('signed');

Route::get('/{any}', function () {
    return view('welcome');
})->where('any', '^(?!api).*$');
